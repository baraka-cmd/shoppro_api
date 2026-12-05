<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin\AdminLog;
use App\Models\Catalog\Brand;
use App\Models\Catalog\Category;
use App\Models\Catalog\Product;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class AdminCatalogController extends Controller
{
    public function categories(Request $request)
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'parent_id' => ['nullable', 'integer', 'exists:categories,id'],
            'is_active' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $categories = Category::query()
            ->withCount(['products', 'subcategories', 'children'])
            ->when($filters['search'] ?? null, fn ($query, string $search) => $query->where('name', 'like', "%{$search}%"))
            ->when(array_key_exists('parent_id', $filters), fn ($query) => $query->where('parent_id', $filters['parent_id']))
            ->when(array_key_exists('is_active', $filters), fn ($query) => $query->where('is_active', $filters['is_active']))
            ->orderBy('position')
            ->orderBy('name')
            ->paginate($filters['per_page'] ?? 50, ['*'], 'page', $filters['page'] ?? 1);

        return response()->json([
            'success' => true,
            'data' => $categories->items(),
            'pagination' => $this->pagination($categories),
        ]);
    }

    public function brands(Request $request)
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'is_active' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $brands = Brand::query()
            ->withCount('products')
            ->when($filters['search'] ?? null, fn ($query, string $search) => $query->where('name', 'like', "%{$search}%"))
            ->when(array_key_exists('is_active', $filters), fn ($query) => $query->where('is_active', $filters['is_active']))
            ->orderBy('name')
            ->paginate($filters['per_page'] ?? 50, ['*'], 'page', $filters['page'] ?? 1);

        return response()->json([
            'success' => true,
            'data' => $brands->items(),
            'pagination' => $this->pagination($brands),
        ]);
    }

    public function storeCategory(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:5000'],
            'parent_id' => ['nullable', 'integer', 'exists:categories,id'],
            'image' => ['nullable', 'string', 'max:2048'],
            'icon' => ['nullable', 'string', 'max:100'],
            'is_active' => ['sometimes', 'boolean'],
            'is_featured' => ['sometimes', 'boolean'],
            'position' => ['sometimes', 'integer', 'min:0'],
        ]);
        if (!empty($data['parent_id']) && !Category::whereKey($data['parent_id'])->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['parent_id' => 'La catégorie parente doit être active.']);
        }

        $category = DB::transaction(function () use ($data, $request) {
            $category = Category::create([
                ...$data,
                'slug' => $this->uniqueSlug(Category::class, $data['name']),
                'is_active' => $data['is_active'] ?? true,
                'is_featured' => $data['is_featured'] ?? false,
                'position' => $data['position'] ?? 0,
            ]);
            $this->audit($request, $category, 'create_category', [], $category->only(['name', 'slug', 'parent_id', 'is_active']));
            return $category;
        });

        return response()->json(['success' => true, 'data' => $category], 201);
    }

    public function updateCategory(Request $request, int $id)
    {
        $category = Category::query()->findOrFail($id);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'parent_id' => ['sometimes', 'nullable', 'integer', 'exists:categories,id'],
            'image' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'icon' => ['sometimes', 'nullable', 'string', 'max:100'],
            'is_active' => ['sometimes', 'boolean'],
            'is_featured' => ['sometimes', 'boolean'],
            'position' => ['sometimes', 'integer', 'min:0'],
        ]);
        if (array_key_exists('parent_id', $data) && $data['parent_id'] !== null) {
            if (!Category::query()->whereKey($data['parent_id'])->where('is_active', true)->exists()) {
                throw ValidationException::withMessages(['parent_id' => 'La catégorie parente doit être active.']);
            }
            $this->assertValidParent($category, (int) $data['parent_id']);
        }

        $category = DB::transaction(function () use ($category, $data, $request) {
            $lockedCategory = Category::query()->lockForUpdate()->findOrFail($category->id);
            $oldData = $lockedCategory->only(array_keys($data));
            if (array_key_exists('name', $data)) {
                $data['slug'] = $this->uniqueSlug(Category::class, $data['name'], $lockedCategory->id);
            }
            $lockedCategory->update($data);
            $this->audit($request, $lockedCategory, 'update_category', $oldData, $lockedCategory->only(array_keys($data)));
            return $lockedCategory->fresh();
        });

        return response()->json(['success' => true, 'data' => $category]);
    }

    public function destroyCategory(Request $request, int $id)
    {
        $category = Category::query()->findOrFail($id);
        $hasProducts = Product::withTrashed()->where('category_id', $id)->exists();
        $hasChildren = Category::withTrashed()->where('parent_id', $id)->exists();
        $hasSubcategories = $category->subcategories()->withTrashed()->exists();
        if ($hasProducts || $hasChildren || $hasSubcategories) {
            throw new ConflictHttpException('Cette catégorie est utilisée. Désactivez-la au lieu de la supprimer.');
        }

        DB::transaction(function () use ($request, $category) {
            $oldData = $category->only(['name', 'slug', 'parent_id', 'is_active']);
            $category->delete();
            $this->audit($request, $category, 'archive_category', $oldData, ['deleted_at' => $category->deleted_at?->toIso8601String()]);
        });

        return response()->json(['success' => true, 'message' => 'Catégorie archivée.']);
    }

    public function storeBrand(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150', Rule::unique('brands', 'name')],
            'description' => ['nullable', 'string', 'max:5000'],
            'logo' => ['nullable', 'string', 'max:2048'],
            'banner' => ['nullable', 'string', 'max:2048'],
            'website' => ['nullable', 'url', 'max:255'],
            'email' => ['nullable', 'email', 'max:150'],
            'phone' => ['nullable', 'string', 'max:30'],
            'country' => ['nullable', 'string', 'max:100'],
            'is_active' => ['sometimes', 'boolean'],
            'is_featured' => ['sometimes', 'boolean'],
        ]);

        $brand = DB::transaction(function () use ($data, $request) {
            $brand = Brand::create([
                ...$data,
                'slug' => $this->uniqueSlug(Brand::class, $data['name']),
                'is_active' => $data['is_active'] ?? true,
                'is_featured' => $data['is_featured'] ?? false,
            ]);
            $this->audit($request, $brand, 'create_brand', [], $brand->only(['name', 'slug', 'is_active']));
            return $brand;
        });

        return response()->json(['success' => true, 'data' => $brand], 201);
    }

    public function updateBrand(Request $request, int $id)
    {
        $brand = Brand::query()->findOrFail($id);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:150', Rule::unique('brands', 'name')->ignore($brand->id)],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'logo' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'banner' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'website' => ['sometimes', 'nullable', 'url', 'max:255'],
            'email' => ['sometimes', 'nullable', 'email', 'max:150'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'country' => ['sometimes', 'nullable', 'string', 'max:100'],
            'is_active' => ['sometimes', 'boolean'],
            'is_featured' => ['sometimes', 'boolean'],
        ]);

        $brand = DB::transaction(function () use ($brand, $data, $request) {
            $lockedBrand = Brand::query()->lockForUpdate()->findOrFail($brand->id);
            $oldData = $lockedBrand->only(array_keys($data));
            if (array_key_exists('name', $data)) {
                $data['slug'] = $this->uniqueSlug(Brand::class, $data['name'], $lockedBrand->id);
            }
            $lockedBrand->update($data);
            $this->audit($request, $lockedBrand, 'update_brand', $oldData, $lockedBrand->only(array_keys($data)));
            return $lockedBrand->fresh();
        });

        return response()->json(['success' => true, 'data' => $brand]);
    }

    public function destroyBrand(Request $request, int $id)
    {
        $brand = Brand::query()->findOrFail($id);
        if (Product::withTrashed()->where('brand_id', $id)->exists()) {
            throw new ConflictHttpException('Cette marque est utilisée. Désactivez-la au lieu de la supprimer.');
        }

        DB::transaction(function () use ($request, $brand) {
            $oldData = $brand->only(['name', 'slug', 'is_active']);
            $brand->delete();
            $this->audit($request, $brand, 'archive_brand', $oldData, ['deleted_at' => $brand->deleted_at?->toIso8601String()]);
        });

        return response()->json(['success' => true, 'message' => 'Marque archivée.']);
    }

    private function assertValidParent(Category $category, int $parentId): void
    {
        $visited = [];
        $cursorId = $parentId;
        while ($cursorId !== null) {
            if ($cursorId === $category->id || isset($visited[$cursorId])) {
                throw ValidationException::withMessages(['parent_id' => 'La hiérarchie des catégories ne peut pas contenir de cycle.']);
            }
            $visited[$cursorId] = true;
            $cursorId = Category::query()->whereKey($cursorId)->value('parent_id');
        }
    }

    private function uniqueSlug(string $model, string $name, ?int $ignoreId = null): string
    {
        $base = Str::slug($name) ?: 'catalogue';
        $slug = $base;
        $suffix = 1;
        while ($model::withTrashed()
            ->where('slug', $slug)
            ->when($ignoreId !== null, fn ($query) => $query->where('id', '!=', $ignoreId))
            ->exists()) {
            $slug = "{$base}-{$suffix}";
            $suffix++;
        }
        return $slug;
    }

    private function audit(Request $request, Category|Brand $target, string $action, array $oldData, array $newData): void
    {
        AdminLog::create([
            'user_id' => $request->user()->id,
            'action' => $action,
            'module' => $target instanceof Category ? 'categories' : 'brands',
            'description' => "Action catalogue {$action} sur {$target->name}.",
            'target_type' => $target::class,
            'target_id' => (string) $target->id,
            'old_data' => $oldData,
            'new_data' => $newData,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'url' => $request->fullUrl(),
            'method' => $request->method(),
            'is_successful' => true,
        ]);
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
