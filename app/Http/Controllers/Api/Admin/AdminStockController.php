<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Catalog\Product;
use App\Models\Catalog\ProductVariant;
use App\Models\Catalog\Stock;
use App\Models\Catalog\StockMovement;
use App\Models\Catalog\Warehouse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class AdminStockController extends Controller
{
    private const MOVEMENT_TYPES = ['in', 'out', 'adjustment', 'transfer', 'return', 'sale', 'purchase'];

    public function index(Request $request)
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'product_id' => ['nullable', 'integer', 'exists:products,id'],
            'warehouse_id' => ['nullable', 'integer', 'exists:warehouses,id'],
            'seller_id' => ['nullable', 'integer', 'exists:users,id'],
            'owner_type' => ['nullable', Rule::in(['platform', 'seller'])],
            'status' => ['nullable', Rule::in(['all', 'in_stock', 'low_stock', 'out_of_stock'])],
            'is_active' => ['nullable', 'boolean'],
            'sort_by' => ['nullable', Rule::in(['updated_at', 'quantity', 'available_quantity', 'min_quantity'])],
            'sort_direction' => ['nullable', Rule::in(['asc', 'desc'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = $this->stockQuery($filters);
        $stocks = $query
            ->orderBy($filters['sort_by'] ?? 'updated_at', $filters['sort_direction'] ?? 'desc')
            ->orderBy('stocks.id')
            ->paginate($filters['per_page'] ?? 20, ['stocks.*'], 'page', $filters['page'] ?? 1);

        return response()->json([
            'success' => true,
            'data' => $stocks->getCollection()->map(fn (Stock $stock) => $this->stockData($stock))->values(),
            'pagination' => $this->pagination($stocks),
        ]);
    }

    public function show(int $id)
    {
        $stock = Stock::query()
            ->with(['product.sellerProfile', 'warehouse', 'variant'])
            ->findOrFail($id);
        $recentMovements = StockMovement::query()
            ->where('product_id', $stock->product_id)
            ->where('warehouse_id', $stock->warehouse_id)
            ->when(
                $stock->product_variant_id !== null,
                fn (Builder $query) => $query->where('product_variant_id', $stock->product_variant_id),
                fn (Builder $query) => $query->whereNull('product_variant_id')
            )
            ->latest()
            ->limit(20)
            ->get()
            ->map(fn (StockMovement $movement) => $this->movementData($movement));

        return response()->json([
            'success' => true,
            'data' => $this->stockData($stock),
            'recent_movements' => $recentMovements,
        ]);
    }

    public function lowStock(Request $request)
    {
        $request->merge(['status' => 'low_stock']);
        return $this->index($request);
    }

    public function outOfStock(Request $request)
    {
        $request->merge(['status' => 'out_of_stock']);
        return $this->index($request);
    }

    public function warehouses()
    {
        return response()->json([
            'success' => true,
            'data' => Warehouse::query()
                ->where('is_active', true)
                ->orderByDesc('is_default')
                ->orderBy('name')
                ->get(['id', 'name', 'code', 'is_default']),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'product_variant_id' => ['nullable', 'integer', 'exists:product_variants,id'],
            'quantity' => ['required', 'integer', 'min:0', 'max:999999'],
            'min_quantity' => ['sometimes', 'integer', 'min:0', 'max:999999'],
            'max_quantity' => ['nullable', 'integer', 'min:0', 'max:999999'],
            'unit_cost' => ['nullable', 'numeric', 'min:0'],
            'location' => ['nullable', 'string', 'max:100'],
            'shelf' => ['nullable', 'string', 'max:50'],
            'bin' => ['nullable', 'string', 'max:50'],
            'note' => ['required', 'string', 'max:500'],
        ]);
        if (isset($data['max_quantity']) && $data['max_quantity'] !== null && $data['quantity'] > $data['max_quantity']) {
            throw ValidationException::withMessages(['quantity' => 'La quantité ne peut pas dépasser le maximum défini.']);
        }

        $stock = DB::transaction(function () use ($data, $request) {
            $product = Product::query()->lockForUpdate()->findOrFail($data['product_id']);
            $warehouse = Warehouse::query()->whereKey($data['warehouse_id'])->where('is_active', true)->firstOrFail();

            if (isset($data['product_variant_id'])
                && !ProductVariant::query()
                    ->whereKey($data['product_variant_id'])
                    ->where('product_id', $product->id)
                    ->exists()) {
                throw ValidationException::withMessages(['product_variant_id' => 'La variante ne correspond pas au produit sélectionné.']);
            }

            $existingQuery = Stock::withTrashed()
                ->where('product_id', $product->id)
                ->where('warehouse_id', $warehouse->id)
                ->when(
                    $data['product_variant_id'] ?? null,
                    fn (Builder $query, int $variantId) => $query->where('product_variant_id', $variantId),
                    fn (Builder $query) => $query->whereNull('product_variant_id')
                );
            $existing = $existingQuery->lockForUpdate()->first();
            if ($existing) {
                throw new ConflictHttpException(
                    $existing->trashed()
                        ? 'Un stock archivé existe déjà pour ce produit et cet entrepôt.'
                        : 'Un stock existe déjà pour ce produit et cet entrepôt.'
                );
            }

            $quantity = (int) $data['quantity'];
            $unitCost = isset($data['unit_cost']) ? (float) $data['unit_cost'] : null;
            $stock = Stock::create([
                'product_id' => $product->id,
                'seller_id' => $product->seller_id,
                'warehouse_id' => $warehouse->id,
                'product_variant_id' => $data['product_variant_id'] ?? null,
                'quantity' => $quantity,
                'reserved_quantity' => 0,
                'available_quantity' => $quantity,
                'min_quantity' => $data['min_quantity'] ?? 5,
                'max_quantity' => $data['max_quantity'] ?? null,
                'unit_cost' => $unitCost,
                'total_value' => $unitCost === null ? null : $unitCost * $quantity,
                'location' => $data['location'] ?? null,
                'shelf' => $data['shelf'] ?? null,
                'bin' => $data['bin'] ?? null,
                'last_counted_at' => now(),
                'is_active' => true,
            ]);

            StockMovement::create([
                'product_id' => $product->id,
                'product_variant_id' => $stock->product_variant_id,
                'warehouse_id' => $warehouse->id,
                'user_id' => $request->user()->id,
                'type' => 'in',
                'quantity' => $quantity,
                'quantity_before' => 0,
                'quantity_after' => $quantity,
                'unit_price' => $unitCost,
                'total_price' => $unitCost === null ? null : $unitCost * $quantity,
                'note' => $data['note'],
            ]);

            $this->syncProductStock($product->id, $stock->product_variant_id);

            return $stock->load(['product.sellerProfile', 'warehouse', 'variant']);
        });

        return response()->json([
            'success' => true,
            'message' => 'Stock initialisé.',
            'data' => $this->stockData($stock),
        ], 201);
    }

    public function movements(Request $request)
    {
        $filters = $request->validate([
            'product_id' => ['nullable', 'integer', 'exists:products,id'],
            'warehouse_id' => ['nullable', 'integer', 'exists:warehouses,id'],
            'seller_id' => ['nullable', 'integer', 'exists:users,id'],
            'type' => ['nullable', Rule::in(self::MOVEMENT_TYPES)],
            'search' => ['nullable', 'string', 'max:120'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $movements = StockMovement::query()
            ->with(['product.sellerProfile', 'warehouse', 'user'])
            ->when($filters['product_id'] ?? null, fn (Builder $query, int $id) => $query->where('product_id', $id))
            ->when($filters['warehouse_id'] ?? null, fn (Builder $query, int $id) => $query->where('warehouse_id', $id))
            ->when($filters['seller_id'] ?? null, fn (Builder $query, int $id) => $query->whereHas('product', fn (Builder $product) => $product->where('seller_id', $id)))
            ->when($filters['type'] ?? null, fn (Builder $query, string $type) => $query->where('type', $type))
            ->when($filters['search'] ?? null, function (Builder $query, string $search) {
                $query->whereHas('product', fn (Builder $product) => $product
                    ->where('name', 'like', "%{$search}%")
                    ->orWhere('sku', 'like', "%{$search}%"));
            })
            ->latest()
            ->paginate($filters['per_page'] ?? 30, ['*'], 'page', $filters['page'] ?? 1);

        return response()->json([
            'success' => true,
            'data' => $movements->getCollection()->map(fn (StockMovement $movement) => $this->movementData($movement))->values(),
            'pagination' => $this->pagination($movements),
        ]);
    }

    public function reserve(Request $request, int $id)
    {
        return $this->changeReservation($request, $id, true);
    }

    public function release(Request $request, int $id)
    {
        return $this->changeReservation($request, $id, false);
    }

    public function adjust(Request $request, int $id)
    {
        $data = $request->validate([
            'new_quantity' => ['required', 'integer', 'min:0', 'max:999999'],
            'note' => ['required', 'string', 'max:500'],
        ]);

        $stock = DB::transaction(function () use ($request, $id, $data) {
            $stockReference = Stock::query()->findOrFail($id);
            Product::query()->lockForUpdate()->findOrFail($stockReference->product_id);
            $stock = Stock::query()->lockForUpdate()->findOrFail($id);
            $newQuantity = (int) $data['new_quantity'];
            if ($newQuantity < $stock->reserved_quantity) {
                throw ValidationException::withMessages(['new_quantity' => 'La quantité ne peut pas être inférieure au stock déjà réservé.']);
            }
            if ($newQuantity === $stock->quantity) {
                throw new ConflictHttpException('La quantité est identique. Aucun ajustement n’a été effectué.');
            }
            if ($stock->max_quantity !== null && $newQuantity > $stock->max_quantity) {
                throw ValidationException::withMessages(['new_quantity' => 'La quantité dépasse le maximum configuré.']);
            }

            $before = $stock->quantity;
            $difference = $newQuantity - $before;
            $stock->update([
                'quantity' => $newQuantity,
                'available_quantity' => $newQuantity - $stock->reserved_quantity,
                'total_value' => $stock->unit_cost === null ? null : $stock->unit_cost * $newQuantity,
                'last_counted_at' => now(),
            ]);
            StockMovement::create([
                'product_id' => $stock->product_id,
                'product_variant_id' => $stock->product_variant_id,
                'warehouse_id' => $stock->warehouse_id,
                'user_id' => $request->user()->id,
                'type' => 'adjustment',
                'quantity' => $difference,
                'quantity_before' => $before,
                'quantity_after' => $newQuantity,
                'unit_price' => $stock->unit_cost,
                'total_price' => $stock->unit_cost === null ? null : $stock->unit_cost * abs($difference),
                'note' => $data['note'],
            ]);
            $this->syncProductStock($stock->product_id, $stock->product_variant_id);

            return $stock->fresh()->load(['product.sellerProfile', 'warehouse', 'variant']);
        });

        return response()->json([
            'success' => true,
            'message' => 'Stock ajusté et inventaire synchronisé.',
            'data' => $this->stockData($stock),
        ]);
    }

    public function stats()
    {
        $stocks = Stock::query();

        return response()->json([
            'success' => true,
            'data' => [
                'total_stocks' => (clone $stocks)->count(),
                'total_quantity' => (int) (clone $stocks)->sum('quantity'),
                'total_reserved' => (int) (clone $stocks)->sum('reserved_quantity'),
                'total_available' => (int) (clone $stocks)->sum('available_quantity'),
                'low_stocks' => (clone $stocks)->where('available_quantity', '>', 0)->whereColumn('available_quantity', '<=', 'min_quantity')->count(),
                'out_of_stocks' => (clone $stocks)->where('available_quantity', '<=', 0)->count(),
            ],
        ]);
    }

    private function changeReservation(Request $request, int $id, bool $reserve)
    {
        $data = $request->validate([
            'quantity' => ['required', 'integer', 'min:1', 'max:999999'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $stock = DB::transaction(function () use ($request, $id, $data, $reserve) {
            $stockReference = Stock::query()->findOrFail($id);
            Product::query()->lockForUpdate()->findOrFail($stockReference->product_id);
            $stock = Stock::query()->lockForUpdate()->findOrFail($id);
            $quantity = (int) $data['quantity'];
            if ($reserve && $stock->available_quantity < $quantity) {
                throw ValidationException::withMessages(['quantity' => 'Stock disponible insuffisant.']);
            }
            if (!$reserve && $stock->reserved_quantity < $quantity) {
                throw ValidationException::withMessages(['quantity' => 'La quantité réservée est insuffisante.']);
            }

            $stock->update([
                'reserved_quantity' => $stock->reserved_quantity + ($reserve ? $quantity : -$quantity),
                'available_quantity' => $stock->available_quantity + ($reserve ? -$quantity : $quantity),
            ]);
            StockMovement::create([
                'product_id' => $stock->product_id,
                'product_variant_id' => $stock->product_variant_id,
                'warehouse_id' => $stock->warehouse_id,
                'user_id' => $request->user()->id,
                'type' => 'adjustment',
                'quantity' => 0,
                'quantity_before' => $stock->quantity,
                'quantity_after' => $stock->quantity,
                'note' => sprintf(
                    '%s de %d unité(s). %s',
                    $reserve ? 'Réservation' : 'Libération',
                    $quantity,
                    $data['note'] ?? 'Action administrative'
                ),
            ]);
            $this->syncProductStock($stock->product_id, $stock->product_variant_id);

            return $stock->fresh()->load(['product.sellerProfile', 'warehouse', 'variant']);
        });

        return response()->json([
            'success' => true,
            'message' => $reserve ? 'Stock réservé.' : 'Stock libéré.',
            'data' => $this->stockData($stock),
        ]);
    }

    private function stockQuery(array $filters): Builder
    {
        return Stock::query()
            ->with(['product.sellerProfile', 'warehouse', 'variant'])
            ->when($filters['product_id'] ?? null, fn (Builder $query, int $id) => $query->where('stocks.product_id', $id))
            ->when($filters['warehouse_id'] ?? null, fn (Builder $query, int $id) => $query->where('stocks.warehouse_id', $id))
            ->when(array_key_exists('is_active', $filters), fn (Builder $query) => $query->where('stocks.is_active', $filters['is_active']))
            ->when($filters['status'] ?? null, function (Builder $query, string $status) {
                if ($status === 'in_stock') {
                    $query->where('available_quantity', '>', 0);
                } elseif ($status === 'low_stock') {
                    $query->where('available_quantity', '>', 0)->whereColumn('available_quantity', '<=', 'min_quantity');
                } elseif ($status === 'out_of_stock') {
                    $query->where('available_quantity', '<=', 0);
                }
            })
            ->when($filters['seller_id'] ?? null, function (Builder $query, int $sellerId) {
                $query->where(function (Builder $query) use ($sellerId) {
                    $query->where('stocks.seller_id', $sellerId)
                        ->orWhereHas('product', fn (Builder $product) => $product->where('seller_id', $sellerId));
                });
            })
            ->when(($filters['owner_type'] ?? null) === 'platform', function (Builder $query) {
                $query->whereNull('stocks.seller_id')
                    ->whereHas('product', fn (Builder $product) => $product->whereNull('seller_id'));
            })
            ->when(($filters['owner_type'] ?? null) === 'seller', function (Builder $query) {
                $query->where(function (Builder $query) {
                    $query->whereNotNull('stocks.seller_id')
                        ->orWhereHas('product', fn (Builder $product) => $product->whereNotNull('seller_id'));
                });
            })
            ->when($filters['search'] ?? null, function (Builder $query, string $search) {
                $query->whereHas('product', fn (Builder $product) => $product
                    ->where('name', 'like', "%{$search}%")
                    ->orWhere('sku', 'like', "%{$search}%"));
            });
    }

    private function syncProductStock(int $productId, ?int $variantId = null): void
    {
        Stock::syncCatalogQuantities($productId, $variantId);
    }

    private function stockData(Stock $stock): array
    {
        return [
            'id' => $stock->id,
            'product_id' => $stock->product_id,
            'product_name' => $stock->product?->name ?? 'Produit',
            'product_sku' => $stock->product?->sku,
            'product_image' => $stock->product?->main_image,
            'seller_id' => $stock->seller_id ?? $stock->product?->seller_id,
            'owner_name' => $stock->product?->sellerProfile?->shop_name,
            'warehouse_id' => $stock->warehouse_id,
            'warehouse_name' => $stock->warehouse?->name ?? 'Entrepôt',
            'product_variant_id' => $stock->product_variant_id,
            'variant_name' => $stock->variant?->name,
            'quantity' => (int) $stock->quantity,
            'reserved_quantity' => (int) $stock->reserved_quantity,
            'available_quantity' => (int) $stock->available_quantity,
            'min_quantity' => (int) $stock->min_quantity,
            'max_quantity' => $stock->max_quantity === null ? null : (int) $stock->max_quantity,
            'location' => $stock->location,
            'shelf' => $stock->shelf,
            'bin' => $stock->bin,
            'unit_cost' => $stock->unit_cost === null ? null : (float) $stock->unit_cost,
            'total_value' => $stock->total_value === null ? null : (float) $stock->total_value,
            'last_counted_at' => $stock->last_counted_at?->toDateString(),
            'expiry_date' => $stock->expiry_date?->toDateString(),
            'is_active' => (bool) $stock->is_active,
            'is_low_stock' => (bool) $stock->is_low_stock,
            'is_out_of_stock' => (bool) $stock->is_out_of_stock,
            'created_at' => $stock->created_at?->toIso8601String(),
            'updated_at' => $stock->updated_at?->toIso8601String(),
        ];
    }

    private function movementData(StockMovement $movement): array
    {
        return [
            'id' => $movement->id,
            'product_id' => $movement->product_id,
            'product_name' => $movement->product?->name ?? 'Produit',
            'seller_id' => $movement->product?->seller_id,
            'owner_name' => $movement->product?->sellerProfile?->shop_name,
            'warehouse_id' => $movement->warehouse_id,
            'warehouse_name' => $movement->warehouse?->name ?? 'Entrepôt',
            'user_id' => $movement->user_id,
            'user_name' => $movement->user?->name ?? 'Système',
            'type' => $movement->type,
            'quantity' => (int) $movement->quantity,
            'quantity_before' => (int) $movement->quantity_before,
            'quantity_after' => (int) $movement->quantity_after,
            'unit_price' => $movement->unit_price === null ? null : (float) $movement->unit_price,
            'total_price' => $movement->total_price === null ? null : (float) $movement->total_price,
            'reference' => $movement->reference,
            'note' => $movement->note,
            'created_at' => $movement->created_at?->toIso8601String(),
        ];
    }

    private function pagination($paginator): array
    {
        return [
            'total' => $paginator->total(),
            'count' => $paginator->count(),
            'per_page' => $paginator->perPage(),
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'has_more' => $paginator->hasMorePages(),
        ];
    }
}
