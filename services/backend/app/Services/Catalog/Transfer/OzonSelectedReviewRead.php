<?php

namespace App\Services\Catalog\Transfer;

use App\Models\Product\OzonSelectedReview;
use App\Models\Product\Product;
use Illuminate\Database\Eloquent\Builder;

/** Public read contract shared by the product summary and paginated selection.
 * No external API or private metadata is exposed. */
final class OzonSelectedReviewRead
{
    private function published(): Builder
    {
        return OzonSelectedReview::query()->whereNotNull('approved_at')
            ->whereNotNull('rights_reference')->where('rating', 5);
    }

    private function article(Product $product): string
    {
        return (string) ($product->external_id ?: $product->sku);
    }

    private function exact(Product $product, string $article): bool
    {
        try {
            $matched = app(OzonTransfer::class)->match($article);
        } catch (\DomainException) {
            return false;
        }

        return $matched && (int) $matched->id === (int) $product->id
            && OzonSelectedReviewImport::matchesExactly($matched, $article);
    }

    /** Caller has already applied public catalog, sale and region visibility. */
    public function forOffer(Product $product): Builder
    {
        $article = $this->article($product);
        $query = $this->published()->where('product_id', $product->id)
            ->where('article_key', hash('sha256', $article));

        return $this->exact($product, $article) ? $query : $query->whereRaw('1 = 0');
    }

    /** Only aggregates, not review bodies. Revalidate exact mapping only for
     * offers with published ratings, and whether they are still separately sold.
     * Callers pass only the current PDP offers or concrete cards in one
     * serialized page/collection, never the entire catalogue or facets. */
    public function countsForOffers(array $ids): array
    {
        $result = array_fill_keys($ids, 0);
        if ($ids === []) {
            return $result;
        }
        $groups = $this->published()->whereIn('product_id', $ids)
            ->selectRaw('product_id, article_key, COUNT(*) AS total')
            ->groupBy('product_id', 'article_key')->get()->groupBy('product_id');
        if ($groups->isEmpty()) {
            return $result;
        }
        $offers = Product::catalogItems()->soldSeparately()->whereIn('id', $groups->keys())
            ->get(['id', 'external_id', 'sku']);
        $candidates = [];
        foreach ($offers as $offer) {
            $article = $this->article($offer);
            $group = $groups[$offer->id]->first(fn ($row) => $row->article_key === hash('sha256', $article));
            if ($group) {
                $candidates[] = [$offer, $article, (int) $group->total];
            }
        }
        $matches = app(OzonTransfer::class)->matchManyForRead(array_column($candidates, 1));
        foreach ($candidates as [$offer, $article, $total]) {
            $matched = $matches[$article] ?? null;
            if ($matched && (int) $matched->id === (int) $offer->id
                && OzonSelectedReviewImport::matchesExactly($matched, $article)) {
                $result[$offer->id] = $total;
            }
        }

        return $result;
    }
}
