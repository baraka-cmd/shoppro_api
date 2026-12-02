<?php

namespace App\Http\Controllers\Api\Store;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\Product\ProductResource;
use App\Http\Resources\Api\Seller\PublicSellerResource;
use App\Models\Catalog\Product;
use App\Models\Seller\SellerProfile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class StoreController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:150'],
            'country' => ['nullable', 'string', 'max:100'],
            'featured' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $query = $this->publicStores()
            ->withCount([
                'products as marketplace_products_count' => fn (Builder $products) =>
                    $products->visibleInMarketplace(),
            ]);

        if (!empty($filters['q'])) {
            $search = trim($filters['q']);
            $query->where(function (Builder $query) use ($search) {
                $query->where('shop_name', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }

        if (!empty($filters['country'])) {
            $query->where('country', $filters['country']);
        }

        if (array_key_exists('featured', $filters)) {
            $query->where('is_featured', $filters['featured']);
        }

        $stores = $query
            ->orderByDesc('is_featured')
            ->orderByDesc('average_rating')
            ->orderBy('shop_name')
            ->paginate($filters['per_page'] ?? 15);

        return response()->json([
            'success' => true,
            'data' => PublicSellerResource::collection($stores->items())->resolve($request),
            'pagination' => [
                'total' => $stores->total(),
                'per_page' => $stores->perPage(),
                'current_page' => $stores->currentPage(),
                'last_page' => $stores->lastPage(),
                'has_more' => $stores->hasMorePages(),
            ],
        ]);
    }

    public function show(string $slug, Request $request)
    {
        $store = $this->publicStores()
            ->withCount([
                'products as marketplace_products_count' => fn (Builder $products) =>
                    $products->visibleInMarketplace(),
            ])
            ->where('shop_slug', $slug)
            ->firstOrFail();

        return response()->json([
            'success' => true,
            'data' => PublicSellerResource::make($store)->resolve($request),
        ]);
    }

    public function products(string $slug, Request $request)
    {
        $filters = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $store = $this->publicStores()
            ->where('shop_slug', $slug)
            ->firstOrFail();

        $products = Product::query()
            ->with(['category', 'brand', 'images', 'sellerProfile'])
            ->visibleInMarketplace()
            ->where('seller_id', $store->user_id)
            ->orderByDesc('created_at')
            ->paginate($filters['per_page'] ?? 15);

        return response()->json([
            'success' => true,
            'data' => ProductResource::collection($products->items())->resolve($request),
            'pagination' => [
                'total' => $products->total(),
                'per_page' => $products->perPage(),
                'current_page' => $products->currentPage(),
                'last_page' => $products->lastPage(),
                'has_more' => $products->hasMorePages(),
            ],
        ]);
    }

    private function publicStores(): Builder
    {
        return SellerProfile::query()
            ->active()
            ->verified()
            ->whereHas('user', function (Builder $userQuery) {
                $userQuery
                    ->where('is_active', true)
                    ->whereHas('roles', function (Builder $roleQuery) {
                        $roleQuery->where('name', 'seller');
                    });
            });
    }
}
