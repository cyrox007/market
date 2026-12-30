<?php

namespace Tests\Feature\Catalog;

use App\Models\Product\Category;
use App\Models\Product\OzonSelectedReview;
use App\Models\Product\Product;
use App\Models\Product\Review;
use App\Services\Catalog\Transfer\OzonRatingSnapshotImport;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class UnifiedProductRatingsTest extends TestCase
{
    private function offer(string $code, array $fields = []): Product
    {
        return Product::factory()->create(['external_id' => $code, 'sku' => $code, ...$fields]);
    }

    private function csv(array $rows): string
    {
        $path = tempnam(sys_get_temp_dir(), 'synthetic-rating-');
        $this->beforeApplicationDestroyed(fn () => unlink($path));
        $stream = fopen($path, 'wb');
        foreach ([OzonRatingSnapshotImport::HEADER, ...$rows] as $row) {
            fputcsv($stream, $row, ';', '"', '');
        }
        fclose($stream);
        return $path;
    }

    private function text(Product $product): OzonSelectedReview
    {
        $row = OzonSelectedReview::create(['product_id' => $product->id, 'article' => $product->external_id,
            'article_key' => hash('sha256', $product->external_id), 'ozon_sku' => '123456789',
            'source_published_at' => '2026-12-29T01:00:00Z', 'rating' => 5, 'has_text' => true,
            'comment' => 'Synthetic published text', 'fingerprint' => str_repeat('a', 64)]);
        $row->forceFill(['approved_at' => now(), 'rights_reference' => 'Synthetic permission'])->save();
        return $row;
    }

    public function test_exact_snapshot_weighted_summary_and_global_sort_before_pagination(): void
    {
        $category = Category::factory()->create();
        $a = $this->offer('DEMO-A');
        $b = $this->offer('DEMO-B');
        $unknown = $this->offer('DEMO-C');
        foreach ([$a, $b, $unknown] as $product) {
            $product->taxons()->attach($category);
        }
        Review::factory()->create(['product_id' => $a->id, 'rating' => 2, 'is_approved' => true,
            'created_at' => '2026-01-02T00:00:00Z']);
        Review::factory()->create(['product_id' => $a->id, 'rating' => 1, 'is_approved' => false]);
        Review::factory()->create(['product_id' => $b->id, 'rating' => 4, 'is_approved' => true]);
        $this->text($a);
        $path = $this->csv([['DEMO-A', '123456789', 1, 0, 0, 0, 3, 4, 16, '2026-01-01', '2026-12-29']]);
        $this->artisan('catalog:import-ozon-rating-snapshot', ['csv' => $path])->assertExitCode(0);
        $this->assertDatabaseCount('ozon_rating_snapshots', 0);
        $this->artisan('catalog:import-ozon-rating-snapshot', ['csv' => $path, '--commit' => str_repeat('0', 64)])->assertExitCode(1);
        $args = ['csv' => $path, '--commit' => hash_file('sha256', $path)];
        $this->artisan('catalog:import-ozon-rating-snapshot', $args)->assertExitCode(0);
        $this->artisan('catalog:import-ozon-rating-snapshot', $args)->assertExitCode(0);
        $this->assertDatabaseCount('ozon_rating_snapshots', 1);
        $this->assertDatabaseCount('reviews', 3);
        $this->getJson("/api/v1/products/{$a->slug}?include_related=0&include_bundle=0")->assertOk()
            ->assertJsonPath('product.rating', 2)->assertJsonPath('product.reviews_count', 1)
            ->assertJsonPath('product.review_summary.count', 5)->assertJsonPath('product.review_summary.rating', 3.6)
            ->assertJsonPath('product.review_summary.source_count', 4);
        $base = '/api/v1/products?category_slug='.$category->slug.'&include_filters=false&sort_by=rating&per_page=1';
        foreach ([$b, $a, $unknown] as $n => $product) {
            $this->getJson($base.'&sort_order=desc&page='.($n + 1))->assertOk()->assertJsonPath('data.0.id', $product->id);
        }
        foreach ([$a, $b, $unknown] as $n => $product) {
            $this->getJson($base.'&sort_order=asc&page='.($n + 1))->assertOk()->assertJsonPath('data.0.id', $product->id);
        }
        $this->getJson("/api/v1/products/{$a->id}/reviews")->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/products/{$a->id}/reviews?view=storefront")->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('data.0.comment', 'Synthetic published text')
            ->assertJsonMissingPath('data.0.name')->assertJsonMissingPath('data.0.rights_reference')
            ->assertJsonPath('data.1.rating', 2);
        // Conflicting product identity never carries the verified ratings to another offer.
        $a->update(['sku' => 'DEMO-A-LOCAL']);
        $this->offer('OTHER', ['sku' => 'DEMO-A', 'state' => 'draft']);
        $this->getJson("/api/v1/products/{$a->slug}?include_related=0&include_bundle=0")->assertOk()
            ->assertJsonPath('product.review_summary.count', 1)->assertJsonPath('product.review_summary.source_count', 0);
    }

    public function test_missing_or_unavailable_snapshot_keeps_published_reviews_without_false_rating(): void
    {
        $product = $this->offer('DEMO-MISSING');
        Review::factory()->create(['product_id' => $product->id, 'rating' => 2, 'is_approved' => true]);
        $text = $this->text($product);
        $ratingOnly = $text->replicate();
        $ratingOnly->forceFill(['fingerprint' => str_repeat('b', 64), 'comment' => '', 'has_text' => false])->save();
        $detail = "/api/v1/products/{$product->slug}?include_related=0&include_bundle=0";
        $this->getJson($detail)->assertOk()
            ->assertJsonPath('product.review_summary.count', null)
            ->assertJsonPath('product.review_summary.rating', null)
            ->assertJsonPath('product.review_summary.published_count', 3)
            ->assertJsonPath('product.selected_reviews_count', 2);
        $this->getJson("/api/v1/products/{$product->id}/reviews?view=storefront")->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('published_count', 3)
            ->assertJsonPath('review_summary.count', null);
        app()->instance(\App\Services\Catalog\Transfer\UnifiedRatingSummary::class, new class {
            public function forOffers(array $ids, ?array $counts = null): array
            {
                throw new \Illuminate\Database\QueryException('synthetic', 'select rating snapshot', [], new \RuntimeException('Fixture unavailable'));
            }
        });
        $this->getJson($detail)->assertOk()->assertJsonPath('product.review_summary', null)
            ->assertJsonPath('product.selected_reviews_count', 2)->assertJsonPath('product.reviews_count', 1);
        $this->getJson("/api/v1/products/{$product->id}/reviews?view=storefront")->assertOk()
            ->assertJsonPath('review_summary', null)->assertJsonPath('published_count', 3)->assertJsonCount(2, 'data');
    }

    public function test_rating_search_revalidates_only_unpaginated_filtered_source_candidates_at_scale(): void
    {
        $category = Category::factory()->create();
        $a = $this->offer('RANK-NEEDLE-A', ['name' => 'Rankneedle synthetic first']);
        $b = $this->offer('RANK-NEEDLE-B', ['name' => 'Rankneedle synthetic second']);
        $unknown = $this->offer('RANK-NEEDLE-C', ['name' => 'Rankneedle synthetic unknown']);
        foreach ([$a, $b, $unknown] as $product) {
            $product->taxons()->attach($category);
        }
        // Bulk synthetic fixtures deliberately exceed several matcher batches,
        // but do not match the query's search or category scope.
        $outside = [];
        for ($i = 1; $i <= 320; $i++) {
            $code = 'RANK-OUT-'.$i;
            $outside[] = [...Product::factory()->raw(), 'external_id' => $code, 'sku' => $code,
                'name' => 'Distractor '.$i, 'slug' => 'rating-sort-out-'.$i,
                'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk($outside, 40) as $chunk) {
            DB::table('products')->insert($chunk);
        }
        $outsideIds = DB::table('products')->whereIn('external_id', array_column($outside, 'external_id'))
            ->pluck('id', 'external_id');
        $snapshots = $selections = [];
        $snapshot = static fn ($id, $article, $sku, $count, $sum) => [
            'product_id' => $id, 'article' => $article, 'ozon_sku' => (string) $sku,
            'period_start' => '2026-01-01', 'period_end' => '2026-12-29',
            'rating_count' => $count, 'rating_sum' => $sum,
            'distribution' => json_encode($sum === $count * 5 ? [0,0,0,0,$count] : [0,0,$count,0,0]),
            'file_hash' => str_repeat('c', 64),
        ];
        foreach ($outsideIds as $article => $id) {
            $sku = 200000 + $id;
            $snapshots[] = $snapshot($id, $article, $sku, 1, 5);
            $selections[] = ['product_id' => $id, 'article' => $article, 'article_key' => hash('sha256', $article),
                'ozon_sku' => (string) $sku, 'source_published_at' => '2026-12-01T10:00:00Z',
                'rating' => 5, 'comment' => '', 'has_text' => false, 'fingerprint' => hash('sha256', 'outside-'.$article),
                'rights_reference' => 'Synthetic', 'approved_at' => now(), 'created_at' => now(), 'updated_at' => now()];
        }
        $snapshots[] = $snapshot($a->id, $a->external_id, 300001, 3, 9);
        $snapshots[] = $snapshot($b->id, $b->external_id, 300002, 2, 10);
        foreach (array_chunk($snapshots, 40) as $chunk) {
            DB::table('ozon_rating_snapshots')->insert($chunk);
        }
        foreach (array_chunk($selections, 40) as $chunk) {
            DB::table('ozon_selected_reviews')->insert($chunk);
        }
        $base = '/api/v1/products/search?q=Rankneedle&include_filters=false&sort_by=rating&sort_order=desc&per_page=1';
        DB::enableQueryLog();
        try {
            DB::flushQueryLog();
            $this->getJson($base.'&page=1')->assertOk()->assertJsonPath('data.0.id', $b->id)
                ->assertJsonPath('data.0.review_summary.rating', 5);
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }
        $matchQueries = array_values(array_filter($queries, fn ($q) => str_contains($q['query'], 'requested_article_index')));
        $this->assertNotEmpty($matchQueries);
        foreach ($matchQueries as $query) {
            foreach ($query['bindings'] as $binding) {
                $this->assertFalse(is_string($binding) && str_starts_with($binding, 'RANK-OUT-'),
                    'Unrelated source articles must not be revalidated for this search.');
            }
        }
        $this->assertLessThanOrEqual(3, count($matchQueries), 'Only exact candidates and returned page are matched.');
        // Verify the actual cold-path SQL, not just small-fixture timings.
        $ordered = collect($queries)->first(fn ($q) => str_contains(strtolower($q['query']), 'native_rating')
            && str_contains(strtolower($q['query']), 'order by'));
        $this->assertNotNull($ordered);
        $this->assertMatchesRegularExpression('/^select [`"]?products[`"]?\.[`"]?id[`"]? from/i', $ordered['query']);
        $this->assertStringNotContainsString('products.*', $ordered['query']);
        $countQuery = collect($queries)->first(fn ($q) => preg_match('/^select count\(.*products.*id/i', $q['query']));
        $this->assertNotNull($countQuery);
        $this->assertStringNotContainsString('native_rating', $countQuery['query']);
        $this->assertStringNotContainsString('source_rating', $countQuery['query']);
        $this->getJson($base.'&page=2')->assertOk()->assertJsonPath('data.0.id', $a->id)
            ->assertJsonPath('data.0.review_summary.rating', 3);
        $this->getJson($base.'&page=3')->assertOk()->assertJsonPath('data.0.id', $unknown->id);

        // Hidden cross-category collision invalidates the apparent winner;
        // it must not be ignored merely because it fails the catalog filter.
        $b->update(['sku' => 'RANK-LOCAL-B']);
        $this->offer('RANK-HIDDEN-ALIAS', ['sku' => 'RANK-NEEDLE-B', 'state' => 'draft']);
        $this->getJson($base.'&page=1')->assertOk()->assertJsonPath('data.0.id', $a->id);

        // Large broad matcher retains one bounded query per batch; compare representative scalar identities.
        $codes = array_keys($outsideIds->all());
        DB::enableQueryLog();
        try {
            DB::flushQueryLog();
            $matches = app(\App\Services\Catalog\Transfer\OzonTransfer::class)->matchManyForRead($codes);
            $bulkQueries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }
        $this->assertCount(4, $bulkQueries);
        foreach ($outsideIds as $code => $id) {
            $this->assertSame((int) $id, (int) $matches[$code]->id);
        }
    }

    public function test_only_exact_variant_gets_source_rating_and_invalid_snapshot_is_atomic(): void
    {
        $parent = $this->offer('DEMO-PARENT', ['is_variable' => true]);
        $a = $this->offer('DEMO-VAR-A', ['parent_product_id' => $parent->id]);
        $b = $this->offer('DEMO-VAR-B', ['parent_product_id' => $parent->id]);
        Review::factory()->create(['product_id' => $parent->id, 'rating' => 3, 'is_approved' => true]);
        $valid = ['DEMO-VAR-A', '123456789', 0, 1, 0, 0, 1, 2, 7, '2026-01-01', '2026-12-29'];
        $bad = ['DEMO-VAR-B', '987654321', 0, 0, 0, 0, 1, 2, 5, '2026-01-01', '2026-12-29'];
        $path = $this->csv([$valid, $bad]);
        $this->artisan('catalog:import-ozon-rating-snapshot', ['csv' => $path, '--commit' => hash_file('sha256', $path)])->assertExitCode(1);
        $this->assertDatabaseCount('ozon_rating_snapshots', 0);
        $path = $this->csv([$valid]);
        $this->artisan('catalog:import-ozon-rating-snapshot', ['csv' => $path, '--commit' => hash_file('sha256', $path)])->assertExitCode(0);
        $summary = app(\App\Services\Catalog\Transfer\UnifiedRatingSummary::class)->forOffers([$parent->id, $a->id, $b->id]);
        $this->assertEquals(3.3, $summary[$a->id]['rating']);
        $this->assertSame(3, $summary[$a->id]['count']);
        $this->assertEquals(3, $summary[$b->id]['rating']);
        $this->assertSame(1, $summary[$b->id]['count']);
        $this->assertSame(0, $summary[$parent->id]['source_count']);
    }
}
