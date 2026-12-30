<?php

namespace Tests\Feature\Catalog;

use App\Models\Product\Category;
use App\Models\Product\OzonSelectedReview;
use App\Models\Product\Product;
use App\Models\Product\ProductCollection;
use App\Models\Shipping\ShippingLocation;
use App\Models\Product\Review;
use App\Services\Catalog\Transfer\OzonSelectedReviewImport;
use App\Services\Catalog\Transfer\OzonSelectedReviewModeration;
use App\Services\Catalog\Transfer\OzonSelectedReviewRead;
use App\Services\Catalog\Transfer\OzonTransfer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class OzonSelectedReviewsTest extends TestCase
{
    private function product(string $code, array $fields = []): Product
    {
        return Product::factory()->create(['external_id' => $code, 'sku' => $code, ...$fields]);
    }

    private function csv(array $header, array $rows): string
    {
        $path = tempnam(sys_get_temp_dir(), 'synthetic-ozon-');
        $this->beforeApplicationDestroyed(fn () => unlink($path));
        $stream = fopen($path, 'wb');
        fwrite($stream, "\xEF\xBB\xBF");
        foreach ([$header, ...$rows] as $row) {
            fputcsv($stream, $row, ';', '"', '');
        }
        fclose($stream);

        return $path;
    }

    public function test_command_imports_only_pending_exact_selection_without_native_rating_or_private_order_data(): void
    {
        Http::preventStrayRequests();
        $product = $this->product('S-01');
        $other = $this->product('S-02');
        Review::factory()->create(['product_id' => $product->id, 'rating' => 2, 'is_approved' => true]);
        $row = ['S-01', '111', 'synthetic product', 'PRIVATE-ORDER-FIXTURE', 'Получен',
            "Подлинный синтетический текст;\nстрока 2", '2026-12-01T05:33:04Z', 'Новый', '5', '7', '1', '0'];
        $ratingOnly = $row;
        $ratingOnly[5] = '';
        $ratingOnly[6] = '2026-12-02T05:33:04Z';
        $excluded = $row;
        $excluded[8] = '4';
        $notReceived = $row;
        $notReceived[4] = 'Не получен';
        $missing = $row;
        $missing[0] = 'MISSING';
        $path = $this->csv(OzonSelectedReviewImport::HEADER, [$row, $row, $ratingOnly, $excluded, $notReceived, $missing]);

        $this->artisan('catalog:import-ozon-selected-reviews', ['csv' => $path])->assertExitCode(0);
        $this->assertDatabaseCount('ozon_selected_reviews', 0);
        $this->artisan('catalog:import-ozon-selected-reviews', ['csv' => $path, '--commit' => str_repeat('0', 64)])->assertExitCode(1);
        $this->artisan('catalog:import-ozon-selected-reviews', ['csv' => $path, '--commit' => hash_file('sha256', $path)])->assertExitCode(0);
        $this->assertDatabaseCount('ozon_selected_reviews', 2);
        $this->assertDatabaseHas('ozon_selected_reviews', ['product_id' => $product->id, 'comment' => $row[5], 'approved_at' => null]);
        $this->assertDatabaseHas('ozon_selected_reviews', ['product_id' => $product->id, 'comment' => '', 'approved_at' => null]);
        $this->assertStringNotContainsString('PRIVATE-ORDER-FIXTURE', OzonSelectedReview::all()->toJson());
        $this->artisan('catalog:import-ozon-selected-reviews', ['csv' => $path, '--commit' => hash_file('sha256', $path)])->assertExitCode(0);
        $this->assertDatabaseCount('ozon_selected_reviews', 2);
        $detail = "/api/v1/products/{$product->slug}?include_related=0&include_bundle=0";
        $this->getJson($detail)->assertOk()->assertJsonPath('product.selected_reviews_count', 0);
        $this->getJson("/api/v1/products/{$product->id}/ozon-selected-reviews")->assertOk()->assertJsonPath('total', 0);
        $record = OzonSelectedReview::where('comment', $row[5])->firstOrFail();
        $this->artisan('catalog:moderate-ozon-selected-review', ['id' => $record->id, '--approve' => 'Synthetic rights record #1'])->assertExitCode(0);
        $this->getJson("/api/v1/products/{$product->id}/ozon-selected-reviews")->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.comment', $row[5])->assertJsonPath('data.0.source_published_at', $row[6])
            ->assertJsonMissingPath('data.0.rights_reference')->assertJsonMissingPath('data.0.article')->assertJsonMissingPath('data.0.ozon_sku');
        $summary = $this->getJson($detail)->assertOk()->assertJsonPath('product.selected_reviews_count', 1)
            ->assertJsonPath('product.reviews_count', 1)->assertJsonMissingPath('product.ozon_selected_reviews');
        $this->assertStringNotContainsString('Подлинный синтетический текст', $summary->getContent());
        $this->getJson("/api/v1/products/{$other->id}/ozon-selected-reviews")->assertOk()->assertJsonPath('total', 0);
        $this->getJson("/api/v1/products/{$product->id}/reviews")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.rating', 2);
        $this->assertSame(1, $product->fresh()->reviews_count);
        $this->assertEquals(2, $product->fresh()->rating);
        $this->artisan('catalog:moderate-ozon-selected-review', ['id' => $record->id, '--withdraw' => true])->assertExitCode(0);
        $this->getJson("/api/v1/products/{$product->id}/ozon-selected-reviews")->assertOk()->assertJsonPath('total', 0);
        $this->getJson($detail)->assertOk()->assertJsonPath('product.selected_reviews_count', 0);

    }

    public function test_minimized_csv_rejects_ambiguous_malformed_and_mismatched_offer_without_remapping(): void
    {
        $parent = $this->product('P', ['is_variable' => true]);
        $a = $this->product('A', ['parent_product_id' => $parent->id]);
        $b = $this->product('B', ['parent_product_id' => $parent->id]);
        $this->product('AMB', ['sku' => 'OTHER']);
        $this->product('OTHER-EXT', ['sku' => 'AMB']);
        $base = fn (string $article, string $sku = '222') => [$article, $sku, 'Получен', 'Синтетический текст', '2026-11-01T01:02:03Z', 'Просмотрен', '5'];
        $bad = $base('B');
        $bad[4] = '2026-11-31T01:02:03Z';
        $path = $this->csv(OzonSelectedReviewImport::MINIMIZED_HEADER, [$base('A'), $base('AMB'), $bad, $base('B'), $base('B', '333')]);
        $this->artisan('catalog:import-ozon-selected-reviews', ['csv' => $path, '--commit' => hash_file('sha256', $path)])->assertExitCode(0);
        $record = OzonSelectedReview::sole();
        $this->assertEquals($a->id, $record->product_id);
        $this->artisan('catalog:moderate-ozon-selected-review', ['id' => $record->id, '--approve' => 'Synthetic permission'])->assertExitCode(0);
        $this->getJson("/api/v1/products/{$a->id}/ozon-selected-reviews")->assertOk()->assertJsonPath('total', 1);
        $this->getJson("/api/v1/products/{$b->id}/ozon-selected-reviews")->assertOk()->assertJsonPath('total', 0);
        $this->getJson("/api/v1/products/{$parent->id}/ozon-selected-reviews")->assertNotFound();
        $detail = "/api/v1/products/{$parent->slug}?include_related=0&include_bundle=0";
        $variants = collect($this->getJson($detail)->assertOk()
            ->assertJsonPath('product.selected_reviews_count', 0)->json('product.variants'))->keyBy('id');
        $this->assertSame(1, $variants[$a->id]['selected_reviews_count']);
        $this->assertSame(0, $variants[$b->id]['selected_reviews_count']);
        $this->getJson("/api/v1/products/{$a->id}?include_related=0&include_bundle=0")->assertOk()
            ->assertJsonPath('product.selected_reviews_count', 1);
        $a->update(['sku' => 'A-LOCAL']);
        $conflict = $this->product('CONFLICT', ['sku' => 'A']);
        $this->getJson("/api/v1/products/{$a->id}/ozon-selected-reviews")->assertOk()->assertJsonPath('total', 0);
        $this->getJson($detail)->assertOk()->assertJsonPath('product.selected_reviews_count', 0);
        $afterConflict = collect($this->getJson($detail)->assertOk()->json('product.variants'))->keyBy('id');
        $this->assertSame(0, $afterConflict[$a->id]['selected_reviews_count']);
        $conflict->update(['sku' => 'CONFLICT']);
        $a->update(['sold_only_in_bundle' => true]);
        $this->getJson("/api/v1/products/{$a->id}/ozon-selected-reviews")->assertNotFound();
        $this->artisan('catalog:moderate-ozon-selected-review', ['id' => $record->id, '--approve' => 'Synthetic permission'])->assertExitCode(1);
        $a->update(['sold_only_in_bundle' => false, 'state' => 'draft']);
        $this->getJson("/api/v1/products/{$a->id}/ozon-selected-reviews")->assertNotFound();
    }

    public function test_line_ending_changes_are_idempotent_but_original_text_is_unchanged(): void
    {
        $this->product('NEWLINES');
        $base = ['NEWLINES', '111', 'Получен', "Строка 1\r\nСтрока 2\rСтрока 3", '2026-12-01T05:33:04Z', 'Новый', '5'];
        $first = $this->csv(OzonSelectedReviewImport::MINIMIZED_HEADER, [$base]);
        $this->artisan('catalog:import-ozon-selected-reviews', ['csv' => $first, '--commit' => hash_file('sha256', $first)])->assertExitCode(0);
        $next = $base;
        $next[3] = "Строка 1\nСтрока 2\nСтрока 3";
        $second = $this->csv(OzonSelectedReviewImport::MINIMIZED_HEADER, [$next]);
        $this->artisan('catalog:import-ozon-selected-reviews', ['csv' => $second, '--commit' => hash_file('sha256', $second)])->assertExitCode(0);
        $this->assertSame($base[3], OzonSelectedReview::sole()->comment);
        $next[3] .= ' ';
        $third = $this->csv(OzonSelectedReviewImport::MINIMIZED_HEADER, [$next]);
        $this->artisan('catalog:import-ozon-selected-reviews', ['csv' => $third, '--commit' => hash_file('sha256', $third)])->assertExitCode(0);
        $this->assertDatabaseCount('ozon_selected_reviews', 2);
    }

    public function test_selection_counts_and_pagination_include_only_approved_exact_product_and_text_first(): void
    {
        $product = $this->product('COUNTED');
        $blank = $this->product('BLANK');
        $rows = [];
        for ($i = 0; $i < 33; $i++) {
            $rows[] = ['COUNTED', '111', 'Получен', $i < 25 ? 'Синтетический текст '.$i : '', sprintf('2026-12-01T05:33:%02dZ', $i), 'Новый', '5'];
        }
        $rows[] = ['BLANK', '222', 'Получен', ' ', '2026-12-01T05:33:00Z', 'Новый', '5'];
        $path = $this->csv(OzonSelectedReviewImport::MINIMIZED_HEADER, $rows);
        $this->artisan('catalog:import-ozon-selected-reviews', ['csv' => $path, '--commit' => hash_file('sha256', $path)])->assertExitCode(0);
        $approved = OzonSelectedReview::where('product_id', $product->id)->orderBy('id')->limit(32)->pluck('id')->all();
        app(\App\Services\Catalog\Transfer\OzonSelectedReviewModeration::class)->approve($approved, 'Synthetic shared permission');
        app(\App\Services\Catalog\Transfer\OzonSelectedReviewModeration::class)->approve([OzonSelectedReview::where('product_id', $blank->id)->value('id')], 'Synthetic permission');
        $route = "/api/v1/products/{$product->id}/ozon-selected-reviews";
        $this->getJson($route)->assertOk()->assertJsonPath('total', 32)->assertJsonPath('text_count', 25)
            ->assertJsonPath('rating_only_count', 7)->assertJsonPath('last_page', 2)->assertJsonCount(20, 'data')
            ->assertJsonPath('data.0.comment', 'Синтетический текст 24');
        $this->getJson($route.'?page=2')->assertOk()->assertJsonPath('total', 32)->assertJsonPath('text_count', 25)
            ->assertJsonPath('rating_only_count', 7)->assertJsonCount(5, 'data');
        $this->getJson($route.'?kind=rating_only')->assertOk()->assertJsonPath('total', 32)->assertJsonCount(7, 'data')
            ->assertJsonPath('data.0.comment', '');
        $this->getJson("/api/v1/products/{$blank->id}/ozon-selected-reviews")->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('text_count', 0)->assertJsonPath('rating_only_count', 1)->assertJsonCount(0, 'data');
    }

    public function test_batched_offer_counts_use_constant_round_trips_and_preserve_exact_match_semantics(): void
    {
        Http::preventStrayRequests();
        $parent = $this->product('BATCH-PARENT', ['is_variable' => true]);
        $offers = [];
        $approvedIds = [];
        for ($i = 0; $i < 10; $i++) {
            $article = 'BATCH-'.$i;
            $offers[$i] = $this->product($article, [
                'parent_product_id' => $parent->id,
                // Both-column match and SKU-only match must each count once.
                ...($i === 1 ? ['external_id' => null] : []),
            ]);
            $review = OzonSelectedReview::create([
                'product_id' => $offers[$i]->id,
                'article' => $article, 'article_key' => hash('sha256', $article),
                'ozon_sku' => (string) (1000 + $i), 'source_published_at' => '2026-12-01T05:33:04Z',
                'rating' => 5, 'comment' => '', 'has_text' => false,
                'fingerprint' => hash('sha256', 'synthetic-batch-'.$i),
            ]);
            if ($i !== 9) {
                $approvedIds[] = $review->id;
            }
        }
        app(OzonSelectedReviewModeration::class)->approve($approvedIds, 'Synthetic batch rights');
        $read = app(OzonSelectedReviewRead::class);
        $ids = array_map(fn (Product $offer) => $offer->id, $offers);
        DB::enableQueryLog();
        try {
            DB::flushQueryLog();
            $single = $read->countsForOffers([$ids[0]]);
            $singleQueries = count(DB::getQueryLog());
            DB::flushQueryLog();
            $many = $read->countsForOffers($ids);
            $manyQueries = count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }
        $this->assertSame([$ids[0] => 1], $single);
        $this->assertSame(array_fill_keys(array_slice($ids, 0, 9), 1) + [$ids[9] => 0], $many);
        $this->assertSame(3, $singleQueries);
        $this->assertSame($singleQueries, $manyQueries, 'Offer revalidation must not add one SQL request per SKU.');

        // Exact collision with a hidden, different product is still ambiguous.
        $offers[2]->update(['sku' => 'BATCH-LOCAL-2']);
        $this->product('BATCH-CONFLICT-2', ['sku' => 'BATCH-2', 'state' => 'draft']);
        // MySQL's collation also detects aliases that SQLite's default does
        // not. Compare with the original scalar matcher on the actual DB.
        $offers[3]->update(['sku' => 'BATCH-LOCAL-3']);
        $this->product('BATCH-CONFLICT-3', ['sku' => 'batch-3', 'state' => 'draft']);
        $offers[4]->update(['external_id' => 'BATCH-CHANGED-4', 'sku' => 'BATCH-CHANGED-4']);
        $offers[5]->update(['sold_only_in_bundle' => true]);
        $offers[6]->update(['state' => 'draft']);
        $this->product('BATCH-OTHER-EXT', ['sku' => 'BATCH-WRONG-SKU']);
        $matcher = app(OzonTransfer::class);
        $codes = ['BATCH-0', 'BATCH-1', 'BATCH-2', 'BATCH-3', 'BATCH-4', 'BATCH-WRONG-SKU', 'BATCH-NOT-FOUND', 'BATCH-0'];
        $batch = $matcher->matchManyForRead($codes);
        foreach (array_unique($codes) as $code) {
            try {
                $expected = $matcher->match($code);
            } catch (\DomainException) {
                $expected = null;
            }
            $this->assertSame($expected?->id, $batch[$code]?->id, $code);
        }
        $this->assertNull($batch['BATCH-2']);
        $this->assertNull($batch['BATCH-WRONG-SKU']);
        $this->assertNull($batch['BATCH-NOT-FOUND']);
        $boundaryCodes = ['BATCH-0', ...array_map(fn (int $i): string => 'NONEXISTENT-'.$i, range(1, 99)), 'BATCH-1'];
        DB::enableQueryLog();
        try {
            DB::flushQueryLog();
            $boundary = $matcher->matchManyForRead($boundaryCodes);
            $this->assertCount(2, DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }
        $this->assertCount(101, $boundary);
        $this->assertSame($ids[0], $boundary['BATCH-0']->id);
        $this->assertSame($ids[1], $boundary['BATCH-1']->id);
        $this->assertNull($boundary['NONEXISTENT-99']);
        $expectedCaseCount = $batch['BATCH-3']?->id === $ids[3] ? 1 : 0;
        $expectedCounts = [
            $ids[0] => 1, $ids[1] => 1, $ids[2] => 0, $ids[3] => $expectedCaseCount,
            $ids[4] => 0, $ids[5] => 0, $ids[6] => 0, $ids[7] => 1, $ids[8] => 1, $ids[9] => 0,
        ];
        $this->assertSame($expectedCounts, $read->countsForOffers($ids));

        // Actual PDP API entry point: only visible offers, one batched
        // matcher query, and no review body or source metadata in summary.
        DB::enableQueryLog();
        try {
            DB::flushQueryLog();
            $response = $this->getJson("/api/v1/products/{$parent->slug}?include_related=0&include_bundle=0")
                ->assertOk()->assertJsonPath('product.selected_reviews_count', 0);
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }
        $variants = collect($response->json('product.variants'))->keyBy('id');
        foreach ([0, 1, 2, 3, 4, 5, 7, 8, 9] as $i) {
            $this->assertSame($expectedCounts[$ids[$i]], $variants[$ids[$i]]['selected_reviews_count']);
        }
        $this->assertFalse($variants->has($ids[6]));
        $matchQueries = array_filter($queries, fn (array $query): bool => str_contains(strtolower($query['query']), 'requested_article_index'));
        $this->assertCount(1, $matchQueries);
        $this->assertStringNotContainsString('synthetic-batch-', $response->getContent());

        $this->getJson("/api/v1/products/{$ids[2]}/ozon-selected-reviews")->assertOk()->assertJsonPath('total', 0);
        $this->getJson("/api/v1/products/{$ids[3]}/ozon-selected-reviews")->assertOk()->assertJsonPath('total', $expectedCaseCount);
    }


    private function listingReview(Product $product, string $article, string $suffix, bool $publish = true): OzonSelectedReview
    {
        $review = OzonSelectedReview::create([
            'product_id' => $product->id, 'article' => $article, 'article_key' => hash('sha256', $article),
            'ozon_sku' => (string) (100000 + $product->id), 'source_published_at' => '2026-12-01T05:33:04Z',
            'rating' => 5, 'comment' => 'Synthetic private review fixture '.$suffix,
            'has_text' => true, 'fingerprint' => hash('sha256', 'listing-'.$suffix),
        ]);
        if ($publish) {
            app(OzonSelectedReviewModeration::class)->approve([$review->id], 'Synthetic rights basis');
        }

        return $review;
    }

    /** Exercise real catalog, search, homepage and selected-collection API
     * paths; group selection expands to exact child cards, never a sum. */
    public function test_card_counts_are_exact_for_catalog_search_and_all_home_blocks(): void
    {
        $category = Category::factory()->create();
        $region = ShippingLocation::factory()->create(['is_active' => true]);
        $name = 'Review listing synthetic';
        $simple = $this->product('LIST-SIMPLE', ['name' => $name.' A', 'stock' => 0]);
        $simple->taxons()->attach($category);
        $parent = $this->product('LIST-PARENT', ['name' => $name.' parent', 'is_variable' => true]);
        $parent->taxons()->attach($category);
        $a = $this->product('LIST-A', ['name' => $name.' B', 'parent_product_id' => $parent->id]);
        $b = $this->product('LIST-B', ['name' => $name.' C', 'parent_product_id' => $parent->id]);
        $hidden = $this->product('LIST-HIDDEN', ['name' => $name.' hidden', 'parent_product_id' => $parent->id]);
        $this->listingReview($simple, 'LIST-SIMPLE', 'simple');
        $this->listingReview($a, 'LIST-A', 'a1');
        $withdrawn = $this->listingReview($a, 'LIST-A', 'a2');
        $this->listingReview($b, 'LIST-B', 'b-pending', false);
        $this->listingReview($hidden, 'LIST-HIDDEN', 'hidden');
        $hidden->update(['sold_only_in_bundle' => true]);
        Review::factory()->create(['product_id' => $parent->id, 'rating' => 2, 'is_approved' => true]);
        // Having native reviews for the parent must not change any external count.
        foreach (['featured', 'new', 'sale', 'review-listing'] as $slug) {
            $collection = ProductCollection::create([
                'name' => $slug, 'slug' => $slug, 'is_auto' => false, 'is_active' => true, 'limit' => 12,
            ]);
            $collection->products()->attach([$simple->id, $parent->id]);
        }
        $routes = [
            '/api/v1/products?category_slug='.$category->slug.'&include_filters=false',
            '/api/v1/products/search?q='.rawurlencode($name).'&include_filters=false',
            '/api/v1/products?category_slug='.$category->slug.'&include_filters=false&region_id='.$region->id,
            '/api/v1/products/search?q='.rawurlencode($name).'&include_filters=false&region_id='.$region->id,
        ];
        foreach (['featured', 'new', 'sale', 'collections/review-listing'] as $path) {
            $routes[] = '/api/v1/products/'.$path.'?region_id='.$region->id;
        }
        foreach ($routes as $route) {
            $response = $this->getJson($route)->assertOk();
            $cards = collect($response->json('data'))->keyBy('id');
            $this->assertSame(1, $cards[$simple->id]['selected_reviews_count'], $route);
            $this->assertSame(2, $cards[$a->id]['selected_reviews_count'], $route);
            $this->assertSame(0, $cards[$b->id]['selected_reviews_count'], $route);
            $this->assertFalse($cards->has($parent->id), $route);
            $this->assertFalse($cards->has($hidden->id), $route);
            $this->assertSame(0, $cards[$simple->id]['reviews_count']);
            $this->assertEquals(0, $cards[$simple->id]['rating']);
            $this->assertSame(1, $cards[$a->id]['reviews_count']);
            $this->assertEquals(2, $cards[$a->id]['rating']);
            $this->assertSame(1, $cards[$b->id]['reviews_count']);
            $this->assertStringNotContainsString('Synthetic private review fixture', $response->getContent());
            $this->assertStringNotContainsString('Synthetic rights basis', $response->getContent());
        }
        // Counts are query-specific and fresh even if the existing card/home
        // membership cache is warm: moderation or a newly ambiguous article
        // cannot be masked by a cached model.
        app(OzonSelectedReviewModeration::class)->withdraw($withdrawn->id);
        $catalog = collect($this->getJson($routes[0])->assertOk()->json('data'))->keyBy('id');
        $this->assertSame(1, $catalog[$a->id]['selected_reviews_count']);
        $home = collect($this->getJson('/api/v1/products/featured?region_id='.$region->id)->assertOk()->json('data'))->keyBy('id');
        $this->assertSame(1, $home[$a->id]['selected_reviews_count']);
        $a->update(['sku' => 'LIST-A-LOCAL']);
        $this->product('LIST-CONFLICT', ['sku' => 'LIST-A', 'state' => 'draft']);
        $cards = collect($this->getJson($routes[0])->assertOk()->json('data'))->keyBy('id');
        $this->assertSame(0, $cards[$a->id]['selected_reviews_count']);
        $this->assertSame(0, $cards[$b->id]['selected_reviews_count']);
    }

    public function test_listing_review_queries_are_bounded_by_the_serialized_page_and_not_run_for_facets(): void
    {
        $category = Category::factory()->create();
        for ($i = 1; $i <= 12; $i++) {
            $code = 'PAGE-'.$i;
            $product = $this->product($code, ['name' => sprintf('Review page %02d', $i)]);
            $product->taxons()->attach($category);
            $this->listingReview($product, $code, 'page-'.$i);
        }
        $url = '/api/v1/products?category_slug='.$category->slug.'&include_filters=false&sort_by=name&sort_order=asc';
        $reviewQueries = fn (array $queries): array => array_values(array_filter($queries, fn (array $q): bool =>
            str_contains(strtolower($q['query']), 'ozon_selected_reviews')
            || str_contains(strtolower($q['query']), 'requested_article_index')
            || preg_match('/select\s+["`]?id["`]?\s*,\s*["`]?external_id["`]?\s*,\s*["`]?sku["`]?\s+from\s+["`]?products\b/i', $q['query'])));
        foreach ([1, 10] as $limit) {
            DB::enableQueryLog();
            try {
                DB::flushQueryLog();
                $cards = $this->getJson($url.'&per_page='.$limit)->assertOk()->assertJsonCount($limit, 'data')->json('data');
                $queries = $reviewQueries(DB::getQueryLog());
            } finally {
                DB::disableQueryLog();
                DB::flushQueryLog();
            }
            $this->assertCount(3, $queries, 'One aggregate, one eligibility read and one batched matcher, not one lookup per card.');
            $aggregate = collect($queries)->first(fn ($query) => str_contains(strtolower($query['query']), 'ozon_selected_reviews'));
            $this->assertNotNull($aggregate);
            $this->assertEqualsCanonicalizing(array_column($cards, 'id'), array_slice($aggregate['bindings'], 1));
            foreach ($cards as $card) {
                $this->assertSame(1, $card['selected_reviews_count']);
            }
        }
        DB::enableQueryLog();
        try {
            DB::flushQueryLog();
            $this->getJson('/api/v1/products/count?category_slug='.$category->slug)->assertOk();
            $this->getJson('/api/v1/products/filters?category_slug='.$category->slug)->assertOk();
            $this->assertSame([], $reviewQueries(DB::getQueryLog()));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    public function test_listing_review_query_failure_is_unknown_not_zero_and_does_not_break_cards(): void
    {
        $category = Category::factory()->create();
        $product = $this->product('LIST-ERROR');
        $product->taxons()->attach($category);
        Review::factory()->create(['product_id' => $product->id, 'rating' => 3, 'is_approved' => true]);
        // Do not drop a production-style table or break the transaction on
        // MySQL: exercise the controller's query-failure boundary explicitly.
        app()->instance(OzonSelectedReviewRead::class, new class {
            public function countsForOffers(array $ids): array
            {
                throw new \Illuminate\Database\QueryException('synthetic', 'select count(*)', [], new \RuntimeException('Fixture unavailable'));
            }
        });
        $response = $this->getJson('/api/v1/products?category_slug='.$category->slug.'&include_filters=false')->assertOk()
            ->assertJsonPath('data.0.id', $product->id)
            ->assertJsonPath('data.0.reviews_count', 1);
        $card = $response->json('data.0');
        $this->assertArrayHasKey('selected_reviews_count', $card);
        $this->assertNull($card['selected_reviews_count']);
        $this->assertEquals(3, $card['rating']);
    }

}
