<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin\AdminLog;
use App\Models\Support\FaqCategory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AdminFaqCategoryController extends Controller
{
    public function index()
    {
        return response()->json([
            'success' => true,
            'data' => FaqCategory::query()
                ->withCount(['faqs', 'faqs as published_faqs_count' => fn ($faqs) => $faqs->where('is_active', true)])
                ->ordered()
                ->get(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validateCategory($request);
        $category = FaqCategory::create([
            'name' => trim($data['name']),
            'slug' => Str::slug($data['slug'] ?? $data['name']),
            'icon' => $data['icon'] ?? null,
            'description' => $data['description'] ?? null,
            'sort_order' => $data['sort_order'] ?? 0,
            'is_active' => false,
        ]);
        $this->logChange($request, 'create_faq_category', $category, null, [
            'name' => $category->name,
            'slug' => $category->slug,
        ]);

        return response()->json(['success' => true, 'data' => $category], 201);
    }

    public function update(Request $request, int $id)
    {
        $category = FaqCategory::query()->findOrFail($id);
        $data = $this->validateCategory($request, $category);
        $old = $category->only(['name', 'slug', 'description', 'sort_order', 'is_active']);
        $category->update([
            'name' => trim($data['name']),
            'slug' => Str::slug($data['slug'] ?? $data['name']),
            'icon' => $data['icon'] ?? null,
            'description' => $data['description'] ?? null,
            'sort_order' => $data['sort_order'] ?? $category->sort_order,
        ]);
        $this->logChange($request, 'update_faq_category', $category, $old, [
            'name' => $category->name,
            'slug' => $category->slug,
            'description' => $category->description,
            'sort_order' => $category->sort_order,
            'is_active' => $category->is_active,
        ]);

        return response()->json(['success' => true, 'data' => $category->fresh()]);
    }

    public function reorder(Request $request)
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.id' => ['required', 'integer', 'distinct', 'exists:faq_categories,id'],
            'items.*.sort_order' => ['required', 'integer', 'min:0', 'max:100000'],
        ]);

        DB::transaction(function () use ($data, $request) {
            $ids = array_column($data['items'], 'id');
            $oldItems = FaqCategory::query()
                ->whereIn('id', $ids)
                ->orderBy('sort_order')
                ->get(['id', 'sort_order'])
                ->toArray();
            foreach ($data['items'] as $item) {
                FaqCategory::query()
                    ->whereKey($item['id'])
                    ->update(['sort_order' => $item['sort_order']]);
            }

            AdminLog::create([
                'user_id' => $request->user()->id,
                'action' => 'reorder_faq_categories',
                'module' => 'faq',
                'description' => 'Réorganisation des catégories FAQ.',
                'old_data' => ['items' => $oldItems],
                'new_data' => ['items' => $data['items']],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'url' => $request->fullUrl(),
                'method' => $request->method(),
                'is_successful' => true,
            ]);
        });

        return response()->json(['success' => true, 'message' => 'Ordre des catégories enregistré.']);
    }

    public function publish(Request $request, int $id)
    {
        $category = FaqCategory::query()->findOrFail($id);
        $old = ['is_active' => (bool) $category->is_active];
        DB::transaction(function () use ($category, $request, $old) {
            $category->update(['is_active' => true]);
            $this->logChange($request, 'publish_faq_category', $category, $old, [
                'is_active' => true,
            ]);
        });

        return response()->json(['success' => true, 'data' => $category->fresh()]);
    }

    public function unpublish(Request $request, int $id)
    {
        $category = FaqCategory::query()->findOrFail($id);
        $old = ['is_active' => (bool) $category->is_active];
        DB::transaction(function () use ($category, $request, $old) {
            $category->update(['is_active' => false]);
            $this->logChange($request, 'unpublish_faq_category', $category, $old, [
                'is_active' => false,
            ]);
        });

        return response()->json(['success' => true, 'data' => $category->fresh()]);
    }

    public function destroy(Request $request, int $id)
    {
        $category = FaqCategory::query()->findOrFail($id);
        if ($category->is_active || $category->faqs()->where('is_active', true)->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'Dépubliez la catégorie et ses FAQ avant de l’archiver.',
                'code' => 'FAQ_CATEGORY_HAS_PUBLISHED_FAQS',
            ], 409);
        }

        $this->logChange($request, 'archive_faq_category', $category, [
            'is_active' => (bool) $category->is_active,
        ], null);
        $category->update(['is_active' => false]);
        $category->delete();

        return response()->json(['success' => true, 'message' => 'Catégorie archivée.']);
    }

    private function validateCategory(Request $request, ?FaqCategory $category = null): array
    {
        $slug = Rule::unique('faq_categories', 'slug');
        if ($category) {
            $slug->ignore($category->id);
        }

        return $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:150'],
            'slug' => ['nullable', 'string', 'max:180', $slug],
            'icon' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:1000'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:100000'],
        ]);
    }

    private function logChange(
        Request $request,
        string $action,
        FaqCategory $category,
        ?array $old,
        ?array $new
    ): void {
        AdminLog::create([
            'user_id' => $request->user()->id,
            'action' => $action,
            'module' => 'faq',
            'description' => 'Modification d’une catégorie FAQ.',
            'target_type' => FaqCategory::class,
            'target_id' => (string) $category->id,
            'old_data' => $old,
            'new_data' => $new,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'url' => $request->fullUrl(),
            'method' => $request->method(),
            'is_successful' => true,
        ]);
    }
}
