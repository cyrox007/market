<?php

declare(strict_types=1);

namespace App\Services\Catalog\Transfer;

use App\Models\Product\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Read-only, full seller rating snapshot plus published native ratings.
 * Native rating fields and Review relationships remain exclusively native. */
final class UnifiedRatingSummary
{
    public function __construct(private OzonTransfer $catalog) {}

    /** Exact current identity and collation-aware ambiguity checks, not a SKU inheritance. */
    private function sourceRows(?array $ids = null): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = DB::table('ozon_rating_snapshots')->when($ids !== null, fn ($q) => $q->whereIn('product_id', $ids))->get();
        if ($rows->isEmpty()) {
            return [];
        }
        $eligible = Product::catalogItems()->soldSeparately()->whereIn('id', $rows->pluck('product_id'))->pluck('id')->flip();
        $sourceSkus = DB::table('ozon_selected_reviews')
            ->whereIn('article_key', $rows->map(fn ($r) => hash('sha256', $r->article))->all())
            ->select('article_key', 'ozon_sku')->distinct()->get()->groupBy('article_key');
        $matches = $this->catalog->matchManyForRead($rows->pluck('article')->all());
        return $rows->filter(function ($row) use ($matches, $sourceSkus, $eligible): bool {
            $product = $matches[$row->article] ?? null;
            return isset($eligible[$row->product_id]) && $product && (int) $product->id === (int) $row->product_id
                && OzonSelectedReviewImport::matchesExactly($product, $row->article)
                && ! ($sourceSkus[hash('sha256', $row->article)] ?? collect())
                    ->contains(fn ($record) => $record->ozon_sku !== $row->ozon_sku);
        })->keyBy('product_id')->all();
    }

    /** @param list<int> $ids */
    public function forOffers(array $ids, ?array $selectedCounts = null): array
    {
        if ($ids === []) {
            return [];
        }
        $products = Product::whereIn('id', $ids)->get(['id', 'parent_product_id']);
        $source = $this->sourceRows($ids);
        $selectedCounts ??= app(OzonSelectedReviewRead::class)->countsForOffers($ids);
        $nativeIds = $products->map(fn ($p) => $p->parent_product_id ?: $p->id)->unique()->all();
        $native = DB::table('reviews')->whereIn('product_id', $nativeIds)->where('is_approved', true)
            ->selectRaw('product_id, COUNT(*) AS rating_count, SUM(rating) AS rating_sum')
            ->groupBy('product_id')->get()->keyBy('product_id');
        $result = [];
        foreach ($products as $product) {
            $site = $native[$product->parent_product_id ?: $product->id] ?? null;
            $ozon = $source[$product->id] ?? null;
            $siteCount = (int) ($site->rating_count ?? 0);
            $selected = $selectedCounts[$product->id] ?? null;
            $publishedCount = $selected === null ? ($siteCount > 0 ? $siteCount : null) : $siteCount + $selected;
            // A selected subset is evidence that the full external total is
            // unknown, not authority to replace it with a native-only mean.
            $complete = $ozon !== null ? ($selected === null || $selected <= (int) $ozon->rating_count) : $selected === 0;
            $count = $siteCount + (int) ($ozon->rating_count ?? 0);
            $sum = (int) ($site->rating_sum ?? 0) + (int) ($ozon->rating_sum ?? 0);
            $result[$product->id] = [
                'rating' => $complete && $count ? round($sum / $count, 1) : null,
                'count' => $complete ? $count : null,
                'published_count' => $publishedCount,
                'source_count' => $complete ? (int) ($ozon->rating_count ?? 0) : null,
                'period_start' => $ozon->period_start ?? null,
                'period_end' => $ozon->period_end ?? null,
            ];
        }
        return $result;
    }

    /** Same exact weighted sum/count as the card, applied before pagination. */
    public function sort(Builder $query, string $direction): void
    {
        // The unpaginated, already filtered catalog is the candidate set.
        // Restrict expensive mapping revalidation to its offers which have
        // source evidence. A narrow search must not scan unrelated ratings.
        // Ambiguity checks still consider every product (including hidden and
        // out-of-filter aliases) in the shared matcher.
        $candidates = (clone $query)->setEagerLoads([])->reorder()
            ->where(fn (Builder $scope) => $scope
                ->whereIn('products.id', DB::table('ozon_rating_snapshots')->select('product_id'))
                ->orWhereIn('products.id', DB::table('ozon_selected_reviews')->whereNotNull('approved_at')
                    ->whereNotNull('rights_reference')->where('rating', 5)->select('product_id')))
            ->select('products.id')->distinct()->pluck('products.id')->map(fn ($id) => (int) $id)->all();
        $valid = $this->sourceRows($candidates);
        // Missing or incomplete snapshots have no comparable overall rating.
        $selected = app(OzonSelectedReviewRead::class)->countsForOffers($candidates);
        $unknown = [];
        foreach ($selected as $id => $total) {
            if ($total > (int) ($valid[$id]->rating_count ?? 0)) {
                $unknown[] = (int) $id;
                unset($valid[$id]);
            }
        }
        $native = DB::table('reviews')->where('is_approved', true)
            ->selectRaw('product_id AS native_product, COUNT(*) AS native_count, SUM(rating) AS native_sum')
            ->groupBy('product_id');
        // Join the verified source table directly by its primary key. Avoid
        // materializing a redundant derived SELECT of the same snapshot rows.
        $count = '(COALESCE(native_rating.native_count, 0) + COALESCE(source_rating.rating_count, 0))';
        $sum = '(COALESCE(native_rating.native_sum, 0) + COALESCE(source_rating.rating_sum, 0))';
        $query->leftJoinSub($native, 'native_rating', function ($join): void {
            $join->on('native_rating.native_product', '=', DB::raw('COALESCE(products.parent_product_id, products.id)'));
        })->leftJoin('ozon_rating_snapshots AS source_rating', function ($join) use ($valid): void {
            $join->on('source_rating.product_id', '=', 'products.id')->whereIn('source_rating.product_id', array_keys($valid));
        })
            ->select('products.id')
            ->orderByRaw("CASE WHEN {$count} = 0".($unknown ? ' OR products.id IN ('.implode(',', $unknown).')' : '')." THEN 1 ELSE 0 END")
            ->orderByRaw("CASE ".($unknown ? 'WHEN products.id IN ('.implode(',', $unknown).') THEN NULL ' : '')."WHEN {$count} = 0 THEN NULL ELSE 1.0 * {$sum} / NULLIF({$count}, 0) END ".($direction === 'asc' ? 'ASC' : 'DESC'));
    }
}
