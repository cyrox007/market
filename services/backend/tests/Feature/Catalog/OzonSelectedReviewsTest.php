<?php

namespace Tests\Feature\Catalog;

use App\Models\Product\OzonSelectedReview;
use App\Models\Product\Product;
use App\Models\Product\Review;
use App\Services\Catalog\Transfer\OzonSelectedReviewImport;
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
}
