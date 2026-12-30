<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ReviewResource;
use App\Models\Product\Product;
use App\Models\Product\Review;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ReviewController extends Controller
{
    /**
     * Получить список отзывов для товара (только одобренные)
     * Для вариаций возвращаем отзывы родительского товара
     */
    public function index(Request $request, int $productId): AnonymousResourceCollection|JsonResponse
    {
        $product = Product::findOrFail($productId);

        // Если это вариация, используем ID родительского товара
        $targetProductId = $product->isVariant() && $product->parent_product_id
            ? $product->parent_product_id
            : $productId;

        $reviews = Review::forProduct($targetProductId)
            ->approved()
            ->orderBy('created_at', 'desc')
            ->get();

        if ($request->input('view') === 'storefront') {
            $parent = $product->isVariant() ? $product->parentProduct : $product;
            abort_unless($parent && (string) $parent->state === 'active' && (string) $product->state === 'active', 404);
            $locationId = $request->input('shipping_location_id') ?? $request->input('region_id');
            if ($locationId) {
                $region = \App\Models\Shipping\ShippingLocation::whereKey($locationId)->where('is_active', true)->firstOrFail();
                $rules = app(\App\Services\Product\ProductRegionRuleService::class);
                $rules->preloadRulesForLocation($region);
                abort_unless($rules->isVisibleInRegion($parent, $region, $product->isVariant() ? $product : null), 404);
            }
            $rows = ReviewResource::collection($reviews)->resolve();
            $selectedCount = 0;
            // The product's normal review list includes the already moderated
            // published texts. Rating-only aggregate entries are never fabricated.
            if (Product::catalogItems()->soldSeparately()->whereKey($product->id)->exists()) {
                $selection = app(\App\Services\Catalog\Transfer\OzonSelectedReviewRead::class)->forOffer($product);
                $selectedCount = (clone $selection)->count();
                $external = $selection->where('has_text', true)->get(['id', 'rating', 'comment', 'source_published_at']);
                foreach ($external as $record) {
                    $rows[] = [
                        'id' => -$record->id,
                        'rating' => $record->rating,
                        'comment' => $record->comment,
                        'created_at' => $record->source_published_at,
                    ];
                }
            }
            usort($rows, fn ($a, $b) => (strtotime($b['created_at']) <=> strtotime($a['created_at'])) ?: ($b['id'] <=> $a['id']));
            try {
                $summary = app(\App\Services\Catalog\Transfer\UnifiedRatingSummary::class)
                    ->forOffers([$product->id], [$product->id => $selectedCount])[$product->id] ?? null;
            } catch (\Illuminate\Database\QueryException $error) {
                report($error);
                $summary = null;
            }
            return response()->json(['data' => $rows, 'review_summary' => $summary,
                'published_count' => count($reviews) + $selectedCount])->header('Cache-Control', 'private, no-store');
        }

        // Возвращаем в формате { data: [...] } для консистентности с другими API
        return response()->json([
            'data' => ReviewResource::collection($reviews)->resolve(),
        ]);
    }

    /**
     * Создать отзыв для товара (публичный, без авторизации)
     * Для вариаций отзыв привязывается к родительскому товару
     */
    public function store(Request $request, int $productId): JsonResponse
    {
        $product = Product::findOrFail($productId);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'nullable|email|max:255',
            'rating' => 'required|integer|min:1|max:5',
            'comment' => 'required|string|min:25|max:1000',
        ]);

        // Если это вариация, используем ID родительского товара для отзыва
        $targetProductId = $product->isVariant() && $product->parent_product_id
            ? $product->parent_product_id
            : $productId;

        // Если пользователь авторизован, используем его ID
        $userId = auth()->id();

        try {
            $review = Review::create([
                'product_id' => $targetProductId, // Используем родительский товар для вариаций
                'user_id' => $userId,
                'name' => $validated['name'],
                'email' => $validated['email'] ?? null,
                'rating' => $validated['rating'],
                'comment' => $validated['comment'],
                'is_approved' => false, // Требует модерации
            ]);

            \Log::info('Review created', [
                'review_id' => $review->id,
                'requested_product_id' => $productId,
                'is_variant' => $product->isVariant(),
                'target_product_id' => $targetProductId,
                'is_approved' => $review->is_approved,
            ]);

            return response()->json([
                'message' => 'Отзыв успешно добавлен и ожидает модерации',
                'review' => new ReviewResource($review),
            ], 201);
        } catch (\Exception $e) {
            \Log::error('Failed to create review', [
                'product_id' => $productId,
                'target_product_id' => $targetProductId ?? null,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'message' => 'Ошибка при создании отзыва',
                'error' => $e->getMessage(),
            ], 500);
        }
    }
}

