<?php

namespace App\Http\Controllers\Api\Support;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\Support\FaqResource;
use App\Models\Support\Faq;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FaqController extends Controller
{
    /**
     * Afficher la liste des FAQs.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function index(Request $request): JsonResponse
    {
        try {
            $data = $request->validate([
                'category_id' => ['nullable', 'integer', 'exists:faq_categories,id'],
                'category' => ['nullable', 'string', 'max:180'],
                'popular' => ['nullable', 'boolean'],
                'search' => ['nullable', 'string', 'max:100'],
            ]);
            $query = Faq::active()
                ->with('faqCategory')
                ->whereHas('faqCategory', fn ($category) => $category->where('is_active', true))
                ->whereIn('audience', $this->visibleAudiences($request))
                ->ordered();

            // Filtre par catégorie
            if (!empty($data['category_id'])) {
                $query->where('faq_category_id', $data['category_id']);
            }

            // Filtre par slug de catégorie
            if (!empty($data['category'])) {
                $query->whereHas('category', function ($q) use ($request) {
                    $q->where('slug', $request->query('category'));
                });
            }

            // Filtre : uniquement les populaires
            if ($request->boolean('popular')) {
                $query->popular();
            }

            // Recherche
            if (!empty($data['search'])) {
                $search = $data['search'];
                $query->where(function ($q) use ($search) {
                    $q->where('question', 'LIKE', "%{$search}%")
                      ->orWhere('answer', 'LIKE', "%{$search}%");
                });
            }

            $faqs = $query->get();

            return response()->json([
                'success' => true,
                'message' => 'FAQs récupérées avec succès',
                'data' => FaqResource::collection($faqs),
                'total' => $faqs->count(),
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la récupération des FAQs',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Afficher une FAQ spécifique.
     *
     * @param int $id
     * @return JsonResponse
     */
    public function show(Request $request, int $id): JsonResponse
    {
        try {
            $faq = Faq::active()
                ->with('faqCategory')
                ->whereHas('faqCategory', fn ($category) => $category->where('is_active', true))
                ->whereIn('audience', $this->visibleAudiences($request))
                ->findOrFail($id);

            // Incrémenter le compteur de vues
            $faq->incrementViews();

            return response()->json([
                'success' => true,
                'message' => 'FAQ récupérée avec succès',
                'data' => new FaqResource($faq),
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'FAQ introuvable',
                'error' => $e->getMessage(),
            ], 404);
        }
    }

    /**
     * Marquer une FAQ comme utile.
     *
     * @param int $id
     * @return JsonResponse
     */
    public function markHelpful(Request $request, int $id): JsonResponse
    {
        try {
            $faq = Faq::active()
                ->whereHas('faqCategory', fn ($category) => $category->where('is_active', true))
                ->whereIn('audience', $this->visibleAudiences($request))
                ->findOrFail($id);
            $faq->incrementHelpful();

            return response()->json([
                'success' => true,
                'message' => 'Merci pour votre retour !',
                'data' => [
                    'helpful_count' => $faq->helpful_count,
                ],
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'FAQ introuvable',
                'error' => $e->getMessage(),
            ], 404);
        }

    }

    private function visibleAudiences(Request $request): array
    {
        $audiences = ['all'];
        $user = $request->user();
        if ($user?->hasRole('client')) {
            $audiences[] = 'client';
        }
        if ($user?->hasRole('seller')) {
            $audiences[] = 'seller';
        }
        if ($user?->hasRole('delivery_driver')) {
            $audiences[] = 'delivery_driver';
        }

        return $audiences;
    }
}