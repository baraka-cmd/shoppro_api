<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\Product\ProductResource;
use App\Models\Admin\AdminLog;
use App\Models\Catalog\Brand;
use App\Models\Catalog\Category;
use App\Models\Catalog\Product;
use App\Models\Catalog\Subcategory;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminProductController extends Controller
{
    private const SORTABLE = ['created_at', 'name', 'price', 'stock', 'is_active'];

    public function index(Request $request)
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'brand_id' => ['nullable', 'integer', 'exists:brands,id'],
            'seller_id' => ['nullable', 'integer', 'exists:users,id'],
            'owner_type' => ['nullable', Rule::in(['platform', 'seller'])],
            'status' => ['nullable', Rule::in(['active', 'inactive', 'low_stock', 'out_of_stock', 'on_sale', 'featured', 'deleted'])],
            'is_on_sale' => ['nullable', 'boolean'],
            'in_stock' => ['nullable', 'boolean'],
            'visibility' => ['nullable', Rule::in(['visible', 'hidden'])],
            'sort_by' => ['nullable', Rule::in(self::SORTABLE)],
            'sort_direction' => ['nullable', Rule::in(['asc', 'desc'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $query = Product::query()
            ->with(['category', 'brand', 'images', 'sellerProfile'])
            ->when(($filters['status'] ?? null) === 'deleted', fn (Builder $query) => $query->onlyTrashed())
            ->when(($filters['status'] ?? null) !== 'deleted', function (Builder $query) use ($filters) {
                if (($filters['status'] ?? null) === 'active') {
                    $query->where('is_active', true);
                } elseif (($filters['status'] ?? null) === 'inactive') {
                    $query->where('is_active', false);
                } elseif (($filters['status'] ?? null) === 'low_stock') {
                    $query->where('stock', '>', 0)->whereColumn('stock', '<=', 'min_stock');
                } elseif (($filters['status'] ?? null) === 'out_of_stock') {
                    $query->where('stock', '<=', 0);
                } elseif (($filters['status'] ?? null) === 'on_sale') {
                    $query->where('is_on_sale', true)->whereNotNull('discount_price');
                } elseif (($filters['status'] ?? null) === 'featured') {
                    $query->where('is_featured', true);
                }
            })
            ->when(array_key_exists('is_on_sale', $filters), function (Builder $query) use ($filters) {
                $query->where('is_on_sale', $filters['is_on_sale']);
                if ($filters['is_on_sale']) {
                    $query->whereNotNull('discount_price');
                }
            })
            ->when(array_key_exists('in_stock', $filters), function (Builder $query) use ($filters) {
                $filters['in_stock']
                    ? $query->where('stock', '>', 0)
                    : $query->where('stock', '<=', 0);
            })
            ->when($filters['search'] ?? null, function (Builder $query, string $search) {
                $query->where(function (Builder $query) use ($search) {
                    $query->where('name', 'like', "%{$search}%")
                        ->orWhere('sku', 'like', "%{$search}%")
                        ->orWhere('barcode', 'like', "%{$search}%");
                });
            })
            ->when($filters['category_id'] ?? null, fn (Builder $query, int $id) => $query->where('category_id', $id))
            ->when($filters['brand_id'] ?? null, fn (Builder $query, int $id) => $query->where('brand_id', $id))
            ->when($filters['seller_id'] ?? null, fn (Builder $query, int $id) => $query->where('seller_id', $id))
            ->when(($filters['owner_type'] ?? null) === 'platform', fn (Builder $query) => $query->whereNull('seller_id'))
            ->when(($filters['owner_type'] ?? null) === 'seller', fn (Builder $query) => $query->whereNotNull('seller_id'));

        if (($filters['visibility'] ?? null) !== null) {
            $visibleIds = Product::query()->visibleInMarketplace()->select('products.id');
            if ($filters['visibility'] === 'hidden') {
                $query->whereNotIn('products.id', $visibleIds);
            } else {
                $query->whereIn('products.id', $visibleIds);
            }
        }

        $sortBy = $filters['sort_by'] ?? 'created_at';
        $direction = $filters['sort_direction'] ?? 'desc';
        $products = $query->orderBy($sortBy, $direction)->orderBy('id')->paginate(
            $filters['per_page'] ?? 20,
            ['*'],
            'page',
            $filters['page'] ?? 1
        );

        return response()->json([
            'success' => true,
            'data' => collect($products->items())
                ->map(fn (Product $product) => ProductResource::make($product)->resolve($request)),
            'pagination' => [
                'total' => $products->total(),
                'count' => $products->count(),
                'per_page' => $products->perPage(),
                'current_page' => $products->currentPage(),
                'last_page' => $products->lastPage(),
                'has_more' => $products->hasMorePages(),
            ],
        ]);
    }

    public function stats()
    {
        $products = Product::query();

        return response()->json([
            'success' => true,
            'data' => [
                'total' => (clone $products)->count(),
                'active' => (clone $products)->where('is_active', true)->count(),
                'inactive' => (clone $products)->where('is_active', false)->count(),
                'on_sale' => (clone $products)->where('is_on_sale', true)->whereNotNull('discount_price')->count(),
                'low_stock' => (clone $products)->where('stock', '>', 0)->whereColumn('stock', '<=', 'min_stock')->count(),
                'out_of_stock' => (clone $products)->where('stock', '<=', 0)->count(),
                'seller_owned' => (clone $products)->whereNotNull('seller_id')->count(),
                'platform_owned' => (clone $products)->whereNull('seller_id')->count(),
            ],
        ]);
    }

    public function owners(Request $request)
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $owners = User::query()
            ->whereHas('roles', fn (Builder $roles) => $roles->where('name', 'seller'))
            ->whereHas('sellerProfile')
            ->with('sellerProfile')
            ->when($filters['search'] ?? null, function (Builder $query, string $search) {
                $query->where(function (Builder $query) use ($search) {
                    $query->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhereHas('sellerProfile', fn (Builder $profile) => $profile->where('shop_name', 'like', "%{$search}%"));
                });
            })
            ->orderBy('name')
            ->paginate($filters['per_page'] ?? 50, ['id', 'name', 'email'], 'page', $filters['page'] ?? 1);

        return response()->json([
            'success' => true,
            'data' => $owners->getCollection()->map(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'store_name' => $user->sellerProfile?->shop_name,
                'store_status' => $user->sellerProfile?->store_status,
            ])->values(),
            'pagination' => [
                'total' => $owners->total(),
                'count' => $owners->count(),
                'per_page' => $owners->perPage(),
                'current_page' => $owners->currentPage(),
                'last_page' => $owners->lastPage(),
                'has_more' => $owners->hasMorePages(),
            ],
        ]);
    }

    public function show(Request $request, int $id)
    {
        $product = Product::query()
            ->with(['category', 'brand', 'images', 'sellerProfile', 'variants', 'attributes', 'specifications'])
            ->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => ProductResource::make($product)->resolve($request),
        ]);
    }

    public function history(int $id)
    {
        Product::query()->withTrashed()->findOrFail($id);
        $history = AdminLog::query()
            ->where('target_type', Product::class)
            ->where('target_id', (string) $id)
            ->latest()
            ->limit(100)
            ->get(['id', 'user_id', 'action', 'old_data', 'new_data', 'description', 'created_at']);

        return response()->json(['success' => true, 'data' => $history]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'short_description' => ['nullable', 'string', 'max:500'],
            'description' => ['nullable', 'string', 'max:20000'],
            'price' => ['required', 'numeric', 'gt:0'],
            'discount_price' => ['nullable', 'numeric', 'gt:0'],
            'sku' => ['required', 'string', 'max:100', 'unique:products,sku'],
            'barcode' => ['nullable', 'string', 'max:100', 'unique:products,barcode'],
            'category_id' => ['required', 'integer', 'exists:categories,id'],
            'subcategory_id' => ['nullable', 'integer', 'exists:subcategories,id'],
            'brand_id' => ['nullable', 'integer', 'exists:brands,id'],
            'seller_id' => ['present', 'nullable', 'integer', 'exists:users,id'],
            'min_stock' => ['sometimes', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
            'is_featured' => ['sometimes', 'boolean'],
            'is_new' => ['sometimes', 'boolean'],
            'is_bestseller' => ['sometimes', 'boolean'],
            'is_on_sale' => ['sometimes', 'boolean'],
            'available_from' => ['nullable', 'date'],
            'available_until' => ['nullable', 'date'],
            'stock' => ['prohibited'],
        ]);

        $this->validateOwnershipAndCatalog($data);
        $this->validateDiscount(
            $data['price'],
            $data['discount_price'] ?? null,
            $data['is_on_sale'] ?? false
        );

        $product = DB::transaction(function () use ($data, $request) {
            $product = Product::create([
                ...$data,
                'slug' => $this->uniqueSlug($data['name']),
                'stock' => 0,
                'is_active' => $data['is_active'] ?? false,
                'is_new' => $data['is_new'] ?? true,
            ]);

            $this->audit($request, $product, 'create_product', [], $product->only([
                'name', 'sku', 'seller_id', 'category_id', 'brand_id', 'price', 'is_active',
            ]));

            return $product->load(['category', 'brand', 'images', 'sellerProfile']);
        });

        return response()->json([
            'success' => true,
            'message' => 'Produit créé. Le stock se gère depuis l’inventaire.',
            'data' => ProductResource::make($product)->resolve($request),
        ], 201);
    }

    public function update(Request $request, int $id)
    {
        $product = Product::query()->findOrFail($id);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'short_description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'description' => ['sometimes', 'required', 'string', 'max:20000'],
            'price' => ['sometimes', 'required', 'numeric', 'gt:0'],
            'discount_price' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
            'sku' => ['sometimes', 'required', 'string', 'max:100', Rule::unique('products', 'sku')->ignore($product->id)],
            'barcode' => ['sometimes', 'nullable', 'string', 'max:100', Rule::unique('products', 'barcode')->ignore($product->id)],
            'category_id' => ['sometimes', 'required', 'integer', 'exists:categories,id'],
            'subcategory_id' => ['sometimes', 'nullable', 'integer', 'exists:subcategories,id'],
            'brand_id' => ['sometimes', 'nullable', 'integer', 'exists:brands,id'],
            'min_stock' => ['sometimes', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
            'is_featured' => ['sometimes', 'boolean'],
            'is_new' => ['sometimes', 'boolean'],
            'is_bestseller' => ['sometimes', 'boolean'],
            'is_on_sale' => ['sometimes', 'boolean'],
            'available_from' => ['sometimes', 'nullable', 'date'],
            'available_until' => ['sometimes', 'nullable', 'date'],
            'seller_id' => ['prohibited'],
            'stock' => ['prohibited'],
        ]);

        $effective = array_merge($product->only(['price', 'discount_price', 'is_on_sale']), $data);
        $this->validateOwnershipAndCatalog($data, $product);
        $this->validateDiscount(
            $effective['price'],
            $effective['discount_price'] ?? null,
            $effective['is_on_sale'] ?? false
        );

        $product = DB::transaction(function () use ($product, $data, $request) {
            $lockedProduct = Product::query()->lockForUpdate()->findOrFail($product->id);
            $oldData = $lockedProduct->only(array_keys($data));
            $lockedProduct->update($data);
            $this->audit($request, $lockedProduct, 'update_product', $oldData, $lockedProduct->only(array_keys($data)));

            return $lockedProduct->fresh()->load(['category', 'brand', 'images', 'sellerProfile']);
        });

        return response()->json([
            'success' => true,
            'message' => 'Produit mis à jour.',
            'data' => ProductResource::make($product)->resolve($request),
        ]);
    }

    public function destroy(Request $request, int $id)
    {
        $product = Product::query()->findOrFail($id);
        DB::transaction(function () use ($request, $product) {
            $oldData = $product->only(['name', 'sku', 'seller_id', 'is_active']);
            $product->delete();
            $this->audit($request, $product, 'archive_product', $oldData, ['deleted_at' => $product->deleted_at?->toIso8601String()]);
        });

        return response()->json(['success' => true, 'message' => 'Produit archivé.']);
    }

    public function restore(Request $request, int $id)
    {
        $product = Product::withTrashed()->findOrFail($id);
        if (!$product->trashed()) {
            return response()->json(['success' => false, 'message' => 'Le produit n’est pas archivé.'], 409);
        }

        DB::transaction(function () use ($request, $product) {
            $product->restore();
            $this->audit($request, $product, 'restore_product', ['deleted_at' => true], ['deleted_at' => null]);
        });

        return response()->json([
            'success' => true,
            'message' => 'Produit restauré.',
            'data' => ProductResource::make($product->fresh()->load(['category', 'brand', 'images', 'sellerProfile']))->resolve($request),
        ]);
    }

    private function validateOwnershipAndCatalog(array $data, ?Product $product = null): void
    {
        if (array_key_exists('seller_id', $data) && $data['seller_id'] !== null) {
            $isSeller = User::query()
                ->whereKey($data['seller_id'])
                ->whereHas('roles', fn (Builder $roles) => $roles->where('name', 'seller'))
                ->exists();
            if (!$isSeller) {
                throw ValidationException::withMessages(['seller_id' => 'Le propriétaire sélectionné n’est pas un vendeur.']);
            }
        }

        $categoryId = $data['category_id'] ?? $product?->category_id;
        $categoryChanged = $product === null
            || (array_key_exists('category_id', $data) && (int) $data['category_id'] !== (int) $product->category_id);
        if ($categoryChanged
            && $categoryId !== null
            && !Category::query()->whereKey($categoryId)->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['category_id' => 'La catégorie doit être active pour les nouvelles publications.']);
        }

        $subcategoryId = $data['subcategory_id'] ?? $product?->subcategory_id;
        if (($product === null || array_key_exists('subcategory_id', $data) || $categoryChanged)
            && $subcategoryId !== null
            && $categoryId !== null
            && !Subcategory::query()->whereKey($subcategoryId)->where('category_id', $categoryId)->exists()) {
            throw ValidationException::withMessages(['subcategory_id' => 'La sous-catégorie ne correspond pas à la catégorie sélectionnée.']);
        }

        $brandId = $data['brand_id'] ?? $product?->brand_id;
        $brandChanged = $product === null || (
            array_key_exists('brand_id', $data)
            && ($data['brand_id'] === null
                ? $product->brand_id !== null
                : (int) $data['brand_id'] !== (int) $product->brand_id)
        );
        if ($brandChanged
            && $brandId !== null
            && !Brand::query()->whereKey($brandId)->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['brand_id' => 'La marque sélectionnée est inactive.']);
        }
    }

    private function validateDiscount(
        float|int|string $price,
        float|int|string|null $discountPrice,
        bool $isOnSale
    ): void
    {
        if ($discountPrice !== null && (float) $discountPrice >= (float) $price) {
            throw ValidationException::withMessages(['discount_price' => 'Le prix promotionnel doit être inférieur au prix normal.']);
        }
        if ($isOnSale && $discountPrice === null) {
            throw ValidationException::withMessages(['discount_price' => 'Un prix réduit est requis pour activer la promotion.']);
        }
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name);
        $slug = $base;
        $suffix = 1;
        while (Product::withTrashed()->where('slug', $slug)->exists()) {
            $slug = "{$base}-{$suffix}";
            $suffix++;
        }
        return $slug;
    }

    private function audit(Request $request, Product $product, string $action, array $oldData, array $newData): void
    {
        AdminLog::create([
            'user_id' => $request->user()->id,
            'action' => $action,
            'module' => 'products',
            'description' => "Action catalogue {$action} sur le produit {$product->name}.",
            'target_type' => Product::class,
            'target_id' => (string) $product->id,
            'old_data' => $oldData,
            'new_data' => $newData,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'url' => $request->fullUrl(),
            'method' => $request->method(),
            'is_successful' => true,
        ]);
    }
}
