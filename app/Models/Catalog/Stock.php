<?php

namespace App\Models\Catalog;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class Stock extends Model
{
    use SoftDeletes;

    /**
     * Table associée au modèle
     * 
     * @var string
     */
    protected $table = 'stocks';

    /**
     * Attributs assignables en masse
     * 
     * @var array<int, string>
     */
    protected $fillable = [
        'product_id',
        'seller_id',
        'warehouse_id',
        'product_variant_id',
        'quantity',
        'reserved_quantity',
        'available_quantity',
        'min_quantity',
        'max_quantity',
        'location',
        'shelf',
        'bin',
        'unit_cost',
        'total_value',
        'last_counted_at',
        'expiry_date',
        'is_active',
    ];

    /**
     * Attributs à caster
     * 
     * @var array<string, string>
     */
    protected $casts = [
        'quantity' => 'integer',
        'reserved_quantity' => 'integer',
        'available_quantity' => 'integer',
        'min_quantity' => 'integer',
        'max_quantity' => 'integer',
        'unit_cost' => 'float',
        'total_value' => 'float',
        'last_counted_at' => 'date',
        'expiry_date' => 'date',
        'is_active' => 'boolean',
    ];

    /**
     * Dates à traiter comme des dates Carbon
     * 
     * @var array<string>
     */
    protected $dates = [
        'created_at',
        'updated_at',
        'deleted_at',
        'last_counted_at',
        'expiry_date',
    ];

    /**
     * Relation : Le stock appartient à un produit
     * 
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * Relation : Le stock appartient à un entrepôt
     * 
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    /**
     * Relation : Le stock concerne une variante (optionnel)
     * 
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function variant()
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    /**
     * Accesseur : Le stock est-il faible ?
     * 
     * @return bool
     */
    public function getIsLowStockAttribute(): bool
    {
        return $this->available_quantity <= $this->min_quantity;
    }

    /**
     * Accesseur : Le stock est-il épuisé ?
     * 
     * @return bool
     */
    public function getIsOutOfStockAttribute(): bool
    {
        return $this->available_quantity <= 0;
    }

    /**
     * Accesseur : Le stock est-il proche de l'expiration ?
     * 
     * @return bool
     */
    public function getIsExpiringSoonAttribute(): bool
    {
        if (!$this->expiry_date) {
            return false;
        }
        return now()->diffInDays($this->expiry_date, false) <= 30;
    }

    /**
     * Accesseur : Emplacement complet
     * 
     * @return string
     */
    public function getFullLocationAttribute(): string
    {
        $parts = [
            $this->location,
            $this->shelf ? "Étagère: {$this->shelf}" : null,
            $this->bin ? "Bac: {$this->bin}" : null,
        ];

        return implode(' - ', array_filter($parts)) ?: 'Non défini';
    }

    /**
     * Scope : Stocks actifs
     * 
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /**
     * Scope : Stocks faibles
     * 
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeLowStock($query)
    {
        return $query->whereColumn('available_quantity', '<=', 'min_quantity');
    }

    /**
     * Scope : Stocks épuisés
     * 
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeOutOfStock($query)
    {
        return $query->where('available_quantity', '<=', 0);
    }

    public static function syncCatalogQuantities(int $productId, ?int $variantId = null): void
    {
        $product = Product::query()->lockForUpdate()->find($productId);
        if (!$product) {
            return;
        }

        $available = static::query()
            ->where('product_id', $productId)
            ->where('is_active', true)
            ->sum('available_quantity');
        $product->update(['stock' => max(0, (int) $available)]);

        if ($variantId !== null) {
            $variant = ProductVariant::query()
                ->where('product_id', $productId)
                ->lockForUpdate()
                ->find($variantId);
            if ($variant) {
                $variantAvailable = static::query()
                    ->where('product_id', $productId)
                    ->where('product_variant_id', $variantId)
                    ->where('is_active', true)
                    ->sum('available_quantity');
                $variant->update(['stock' => max(0, (int) $variantAvailable)]);
            }
        }
    }

    public static function consumeAvailableForSale(
        int $productId,
        ?int $variantId,
        int $quantity,
        ?int $userId,
        string $reference
    ): bool {
        $stocks = static::query()
            ->where('product_id', $productId)
            ->where('is_active', true)
            ->when(
                $variantId !== null,
                fn ($query) => $query->where('product_variant_id', $variantId),
                fn ($query) => $query->whereNull('product_variant_id')
            )
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($stocks->isEmpty()) {
            $hasTrackedInventory = static::query()
                ->where('product_id', $productId)
                ->where('is_active', true)
                ->exists();
            if ($hasTrackedInventory) {
                throw ValidationException::withMessages([
                    'items' => ['Aucun stock détaillé n’est configuré pour cet article dans les entrepôts actifs.'],
                ]);
            }

            return false;
        }

        if ((int) $stocks->sum('available_quantity') < $quantity) {
            throw ValidationException::withMessages([
                'items' => ['Le stock disponible dans les entrepôts est insuffisant.'],
            ]);
        }

        $remaining = $quantity;
        foreach ($stocks as $stock) {
            $deduction = min($remaining, (int) $stock->available_quantity);
            if ($deduction === 0) {
                continue;
            }

            $before = (int) $stock->quantity;
            $after = $before - $deduction;
            $stock->update([
                'quantity' => $after,
                'available_quantity' => (int) $stock->available_quantity - $deduction,
                'total_value' => $stock->unit_cost === null ? null : $stock->unit_cost * $after,
            ]);
            StockMovement::create([
                'product_id' => $productId,
                'product_variant_id' => $variantId,
                'warehouse_id' => $stock->warehouse_id,
                'user_id' => $userId,
                'type' => 'sale',
                'quantity' => -$deduction,
                'quantity_before' => $before,
                'quantity_after' => $after,
                'unit_price' => $stock->unit_cost,
                'total_price' => $stock->unit_cost === null ? null : $stock->unit_cost * $deduction,
                'reference' => $reference,
                'note' => 'Vente issue d’une commande client.',
            ]);

            $remaining -= $deduction;
            if ($remaining === 0) {
                break;
            }
        }

        static::syncCatalogQuantities($productId, $variantId);

        return true;
    }

    public static function orderLineReference(int $orderId, int $productId, ?int $variantId): string
    {
        return sprintf('o%d:p%d:v%d', $orderId, $productId, $variantId ?? 0);
    }

    public static function restockCancelledSale(
        int $productId,
        ?int $variantId,
        int $quantity,
        ?int $userId,
        string $reference
    ): bool {
        Product::query()->lockForUpdate()->find($productId);
        $stocks = static::query()
            ->where('product_id', $productId)
            ->where('is_active', true)
            ->when(
                $variantId !== null,
                fn ($query) => $query->where('product_variant_id', $variantId),
                fn ($query) => $query->whereNull('product_variant_id')
            )
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('warehouse_id');

        if ($stocks->isEmpty()) {
            return false;
        }

        $alreadyReturned = (int) StockMovement::query()
            ->where('product_id', $productId)
            ->where('reference', $reference)
            ->where('type', 'return')
            ->when(
                $variantId !== null,
                fn ($query) => $query->where('product_variant_id', $variantId),
                fn ($query) => $query->whereNull('product_variant_id')
            )
            ->sum('quantity');
        if ($alreadyReturned >= $quantity) {
            return true;
        }

        $remaining = $quantity - max(0, $alreadyReturned);
        $sales = StockMovement::query()
            ->where('product_id', $productId)
            ->where('reference', $reference)
            ->where('type', 'sale')
            ->when(
                $variantId !== null,
                fn ($query) => $query->where('product_variant_id', $variantId),
                fn ($query) => $query->whereNull('product_variant_id')
            )
            ->orderBy('id')
            ->get();

        foreach ($sales as $sale) {
            $stock = $stocks->get($sale->warehouse_id);
            if (!$stock) {
                continue;
            }

            $returnedQuery = StockMovement::query()
                ->where('product_id', $productId)
                ->where('warehouse_id', $sale->warehouse_id)
                ->where('reference', $reference)
                ->where('type', 'return')
                ->when(
                    $variantId !== null,
                    fn ($query) => $query->where('product_variant_id', $variantId),
                    fn ($query) => $query->whereNull('product_variant_id')
                );
            $returnedInWarehouse = (int) $returnedQuery->sum('quantity');
            $remainingFromSale = abs((int) $sale->quantity) - $returnedInWarehouse;
            $restockQuantity = min($remaining, max(0, $remainingFromSale));
            if ($restockQuantity === 0) {
                continue;
            }

            static::recordCancelledSaleReturn(
                $stock,
                $productId,
                $variantId,
                $restockQuantity,
                $userId,
                $reference,
                'Réintégration après annulation dans l’entrepôt de sortie.',
            );
            $remaining -= $restockQuantity;
            if ($remaining === 0) {
                break;
            }
        }

        if ($remaining > 0) {
            static::recordCancelledSaleReturn(
                $stocks->first(),
                $productId,
                $variantId,
                $remaining,
                $userId,
                $reference,
                'Réintégration après annulation dans un entrepôt actif.',
            );
        }

        static::syncCatalogQuantities($productId, $variantId);

        return true;
    }

    private static function recordCancelledSaleReturn(
        Stock $stock,
        int $productId,
        ?int $variantId,
        int $quantity,
        ?int $userId,
        string $reference,
        string $note
    ): void {
        $before = (int) $stock->quantity;
        $after = $before + $quantity;
        $stock->update([
            'quantity' => $after,
            'available_quantity' => (int) $stock->available_quantity + $quantity,
            'total_value' => $stock->unit_cost === null ? null : $stock->unit_cost * $after,
        ]);
        StockMovement::create([
            'product_id' => $productId,
            'product_variant_id' => $variantId,
            'warehouse_id' => $stock->warehouse_id,
            'user_id' => $userId,
            'type' => 'return',
            'quantity' => $quantity,
            'quantity_before' => $before,
            'quantity_after' => $after,
            'unit_price' => $stock->unit_cost,
            'total_price' => $stock->unit_cost === null ? null : $stock->unit_cost * $quantity,
            'reference' => $reference,
            'note' => $note,
        ]);
    }

    /**
     * Méthode : Réserver du stock
     * 
     * @param int $quantity
     * @return bool
     */
    public function reserve(int $quantity): bool
    {
        if ($quantity <= 0) {
            return false;
        }

        return DB::transaction(function () use ($quantity) {
            $stock = static::query()->lockForUpdate()->find($this->getKey());
            if (!$stock || $stock->available_quantity < $quantity) {
                return false;
            }

            $stock->update([
                'reserved_quantity' => $stock->reserved_quantity + $quantity,
                'available_quantity' => $stock->available_quantity - $quantity,
            ]);
            $this->refresh();

            return true;
        });
    }

    /**
     * Méthode : Libérer du stock réservé
     * 
     * @param int $quantity
     * @return bool
     */
    public function release(int $quantity): bool
    {
        if ($quantity <= 0) {
            return false;
        }

        return DB::transaction(function () use ($quantity) {
            $stock = static::query()->lockForUpdate()->find($this->getKey());
            if (!$stock || $stock->reserved_quantity < $quantity) {
                return false;
            }

            $stock->update([
                'reserved_quantity' => $stock->reserved_quantity - $quantity,
                'available_quantity' => $stock->available_quantity + $quantity,
            ]);
            $this->refresh();

            return true;
        });
    }

    /**
     * Méthode : Ajuster le stock
     * 
     * @param int $newQuantity
     * @param string $reason
     * @return void
     */
    public function adjust(int $newQuantity, string $reason = 'manual_adjustment'): void
    {
        if ($newQuantity < 0) {
            throw new InvalidArgumentException('La quantité ne peut pas être négative.');
        }

        DB::transaction(function () use ($newQuantity, $reason) {
            $stock = static::query()->lockForUpdate()->findOrFail($this->getKey());
            if ($newQuantity < $stock->reserved_quantity) {
                throw new InvalidArgumentException('La quantité ne peut pas être inférieure au stock réservé.');
            }

            $oldQuantity = $stock->quantity;
            $difference = $newQuantity - $oldQuantity;
            $stock->update([
                'quantity' => $newQuantity,
                'available_quantity' => $newQuantity - $stock->reserved_quantity,
                'total_value' => $stock->unit_cost === null ? null : $stock->unit_cost * $newQuantity,
                'last_counted_at' => now(),
            ]);

            if ($difference !== 0) {
                StockMovement::create([
                    'product_id' => $stock->product_id,
                    'product_variant_id' => $stock->product_variant_id,
                    'warehouse_id' => $stock->warehouse_id,
                    'type' => 'adjustment',
                    'quantity' => $difference,
                    'quantity_before' => $oldQuantity,
                    'quantity_after' => $newQuantity,
                    'note' => $reason,
                ]);
            }
            $this->refresh();
        });
    }
}