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
        $valid = $this->sourceRows();
        // Missing or incomplete snapshots have no comparable overall rating.
        // Match the source identity once per bounded batch, not per catalog row.
        $selectedIds = DB::table('ozon_selected_reviews')->whereNotNull('approved_at')
            ->whereNotNull('rights_reference')->where('rating', 5)->distinct()->pluck('product_id')->all();
        $selected = app(OzonSelectedReviewRead::class)->countsForOffers($selectedIds);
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
        $source = DB::table('ozon_rating_snapshots')->whereIn('product_id', array_keys($valid))
            ->selectRaw('product_id AS source_product, rating_count AS source_count, rating_sum AS source_sum');
        $count = '(COALESCE(native_rating.native_count, 0) + COALESCE(source_rating.source_count, 0))';
        $sum = '(COALESCE(native_rating.native_sum, 0) + COALESCE(source_rating.source_sum, 0))';
        $query->leftJoinSub($native, 'native_rating', function ($join): void {
            $join->on('native_rating.native_product', '=', DB::raw('COALESCE(products.parent_product_id, products.id)'));
        })->leftJoinSub($source, 'source_rating', 'source_rating.source_product', '=', 'products.id')
            ->addSelect('products.*')
            ->orderByRaw("CASE WHEN {$count} = 0".($unknown ? ' OR products.id IN ('.implode(',', $unknown).')' : '')." THEN 1 ELSE 0 END")
            ->orderByRaw("CASE ".($unknown ? 'WHEN products.id IN ('.implode(',', $unknown).') THEN NULL ' : '')."WHEN {$count} = 0 THEN NULL ELSE 1.0 * {$sum} / NULLIF({$count}, 0) END ".($direction === 'asc' ? 'ASC' : 'DESC'));
    }
}
