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
