<?php

declare(strict_types=1);

namespace Tests\Feature\Catalog;

use App\Models\Product\Product;
use App\Services\Catalog\Transfer\EmptyDescriptionFill;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class EmptyDescriptionFillTest extends TestCase
{
    private array $plans = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['catalog_transfer.ozon_client_id' => '123', 'catalog_transfer.ozon_api_key' => 'synthetic']);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        foreach ($this->plans as $name) {
            @unlink($this->path($name));
        }
        parent::tearDown();
    }

    private function product(string $code, array $fields = []): Product
    {
        return Product::factory()->create([
            'external_id' => $code, 'sku' => $code, 'description' => null, ...$fields,
        ]);
    }

    private function history(Product $product, string $description, ?string $code = null): void
    {
        $run = DB::table('catalog_transfer_runs')->insertGetId(['status' => 'done', 'apply_enabled' => true]);
        $file = DB::table('catalog_transfer_files')->insertGetId([
            'run_id' => $run, 'name' => 'synthetic own catalog', 'path' => 'synthetic.xlsx',
            'mapping' => '{}', 'status' => 'done',
        ]);
        DB::table('catalog_transfer_rows')->insert([
            'run_id' => $run, 'file_id' => $file, 'row_number' => 1, 'code' => $code ?? $product->external_id,
            'status' => 'applied', 'applied_product_id' => $product->id, 'table_applied_at' => now(),
            'source' => json_encode(['product_data' => ['description' => $description]], JSON_THROW_ON_ERROR),
        ]);
    }

    private function newPlan(): string
    {
        $name = 'test-'.Str::uuid();
        $this->plans[] = $name;

        return $name;
    }

    private function path(string $name): string
    {
        return storage_path('app/private/catalog-description-plans/'.$name.'.json');
    }

    public function test_preview_matches_only_existing_empty_exact_sellable_positions_and_applies_description_only(): void
    {
        $history = $this->product('H-1');
        $this->history($history, '<p>Описание из своей таблицы</p>');
        $this->history($history, '<p>Описание из своей таблицы</p>');
        $ozon = $this->product('O-1');
        $existing = $this->product('EX-1', ['description' => 'Существующий текст']);
        $parent = Product::factory()->create(['description' => 'Общее описание', 'is_variable' => true, 'external_id' => null]);
        $inherited = $this->product('IN-1', ['parent_product_id' => $parent->id]);
        $owned = $this->product('OWN-1');
        $this->history($owned, '<p>&nbsp;</p>');
        $ambiguous = $this->product('AMB-1');
        $this->history($ambiguous, '<p>Один текст</p>');
        $this->history($ambiguous, '<p>Другой текст</p>');
        $wrong = $this->product('WRONG-1');
        $this->history($wrong, 'Не та карточка', 'OTHER-1');
        $duplicate = $this->product('DUP-1');
        $collision = $this->product('LOCAL-DUP', ['sku' => 'LOCAL-DUP-SKU']);
        $this->product('OTHER-CODE', ['sku' => 'LOCAL-DUP', 'description' => 'Другой товар']);
        $hidden = $this->product('HIDDEN-1', ['sold_only_in_bundle' => true]);
        $inactive = $this->product('INACTIVE-1', ['state' => 'inactive']);

        Http::fake([
            'https://api-seller.ozon.ru/v3/product/list' => Http::response(['result' => [
                'items' => [
                    ['offer_id' => 'O-1', 'product_id' => 100],
                    ['offer_id' => 'DUP-1', 'product_id' => 101],
                    ['offer_id' => 'DUP-1', 'product_id' => 102],
                    ['offer_id' => 'EX-1', 'product_id' => 103],
                    ['offer_id' => 'IN-1', 'product_id' => 104],
                    ['offer_id' => 'OWN-1', 'product_id' => 105],
                    ['offer_id' => 'HIDDEN-1', 'product_id' => 106],
                    ['offer_id' => 'INACTIVE-1', 'product_id' => 107],
                    ['offer_id' => 'NO-MARKET', 'product_id' => 108],
                    ['offer_id' => 'LOCAL-DUP', 'product_id' => 109],
                ], 'last_id' => '',
            ]]),
            'https://api-seller.ozon.ru/v3/product/info/list' => Http::response(['items' => [['id' => 100, 'offer_id' => 'O-1']]]),
            'https://api-seller.ozon.ru/v1/product/info/description' => Http::response(['result' => ['description' => '<p>Точное описание продавца</p><script>alert(1)</script>']]),
        ]);
        $before = $ozon->fresh()->getRawOriginal();
        $this->getJson('/api/v1/products/'.$ozon->slug)->assertOk()->assertJsonPath('product.description', null);
        $name = $this->newPlan();
        $this->artisan('catalog:fill-empty-descriptions', ['--plan' => $name])->assertSuccessful();
        $plan = json_decode(file_get_contents($this->path($name)), true, 32, JSON_THROW_ON_ERROR);
        $this->assertSame([$history->id, $ozon->id], array_column($plan['rows'], 'id'));
        $this->assertSame(['history', 'ozon'], array_column($plan['rows'], 'source'));
        $this->assertSame(1, $plan['stats']['ozon_ambiguous']);
        $this->assertSame(1, $plan['stats']['code_conflict']);
        $this->assertNull($ozon->fresh()->description);
        $this->assertNull($history->fresh()->description);
        $this->assertSame(0, fileperms($this->path($name)) & 0077);
        $this->assertStringNotContainsString('synthetic', file_get_contents($this->path($name)));
        $this->assertStringNotContainsString('<script', $plan['rows'][1]['description']);
        Http::assertSentCount(3);

        $this->artisan('catalog:fill-empty-descriptions', [
            '--plan' => $name, '--apply' => str_repeat('0', 64),
        ])->assertFailed();
        $this->assertNull($ozon->fresh()->description);
        $this->artisan('catalog:fill-empty-descriptions', [
            '--plan' => $name, '--apply' => hash_file('sha256', $this->path($name)),
        ])->assertSuccessful();
        $this->assertStringContainsString('Точное описание продавца', $ozon->fresh()->description);
        $this->getJson('/api/v1/products/'.$ozon->slug)->assertOk()
            ->assertJsonPath('product.description', $ozon->fresh()->description);
        $this->assertStringContainsString('Описание из своей таблицы', $history->fresh()->description);
        $this->assertSame('Существующий текст', $existing->fresh()->description);
        $this->assertSame('Общее описание', $inherited->fresh()->getEffectiveDescription());
        foreach ([$owned, $ambiguous, $wrong, $duplicate, $collision, $hidden, $inactive] as $untouched) {
            $this->assertNull($untouched->fresh()->description);
        }
        $otherFields = fn (array $row) => array_diff_key($row, array_flip(['description', 'updated_at']));
        $this->assertSame($otherFields($before), $otherFields($ozon->fresh()->getRawOriginal()));
        Http::assertSentCount(3); // Apply does not refetch or write to Ozon.
        $this->artisan('catalog:fill-empty-descriptions', [
            '--plan' => $name, '--apply' => hash_file('sha256', $this->path($name)),
        ])->assertFailed(); // No replay over now-filled content.
    }

    public function test_stale_parent_description_aborts_entire_plan_and_does_not_recalculate_prices(): void
    {
        $other = $this->product('OTHER-2');
        $this->history($other, 'История другой позиции');
        $parent = Product::factory()->create(['description' => null, 'is_variable' => true, 'external_id' => null]);
        $offer = $this->product('OFFER-2', ['parent_product_id' => $parent->id]);
        $this->history($offer, 'История предложения');
        $plan = app(EmptyDescriptionFill::class)->preview('history', 10, 1);
        $this->assertCount(2, $plan['rows']);
        $parent->description = 'Родитель заполнен менеджером';
        $parent->saveQuietly();
        try {
            app(EmptyDescriptionFill::class)->apply($plan);
            $this->fail('Expected stale parent rejection');
        } catch (\RuntimeException) {
            $this->assertNull($other->fresh()->description);
            $this->assertNull($offer->fresh()->description);
        }
        $parent->description = null;
        $parent->price = 123.45;
        $parent->saveQuietly();
        $plan = app(EmptyDescriptionFill::class)->preview('history', 10, 1);
        $this->assertSame(2, app(EmptyDescriptionFill::class)->apply($plan));
        $this->assertEquals(123.45, (float) $parent->fresh()->price);
        $this->assertStringContainsString('История предложения', $offer->fresh()->description);
    }

    public function test_partial_ozon_error_leaves_no_plan_or_database_write(): void
    {
        $history = $this->product('H-FAIL');
        $this->history($history, 'Своё историческое описание');
        $ozon = $this->product('O-FAIL');
        Http::fake([
            'https://api-seller.ozon.ru/v3/product/list' => Http::sequence()
                ->push(['result' => ['items' => [['offer_id' => 'O-FAIL', 'product_id' => 300]], 'last_id' => 'next']])
                ->push([], 503),
        ]);
        $name = $this->newPlan();
        $this->artisan('catalog:fill-empty-descriptions', ['--plan' => $name])->assertFailed();
        $this->assertFileDoesNotExist($this->path($name));
        $this->assertNull($history->fresh()->description);
        $this->assertNull($ozon->fresh()->description);
        Http::assertSentCount(2);
    }

    public function test_page_cap_fails_closed(): void
    {
        $p = $this->product('CAP-1');
        Http::fake([
            'https://api-seller.ozon.ru/v3/product/list' => Http::response(['result' => [
                'items' => [['offer_id' => 'CAP-1', 'product_id' => 500]], 'last_id' => 'next',
            ]]),
        ]);
        $name = $this->newPlan();
        $this->artisan('catalog:fill-empty-descriptions', ['--plan' => $name, '--max-pages' => 1])->assertFailed();
        $this->assertFileDoesNotExist($this->path($name));
        $this->assertNull($p->fresh()->description);
    }

    public function test_wrong_product_identity_and_changed_merchant_are_rejected(): void
    {
        $p = $this->product('IDENTITY-1');
        Http::fake([
            'https://api-seller.ozon.ru/v3/product/list' => Http::response(['result' => [
                'items' => [['offer_id' => 'IDENTITY-1', 'product_id' => 500]], 'last_id' => '',
            ]]),
            'https://api-seller.ozon.ru/v3/product/info/list' => Http::sequence()
                ->push(['items' => [['id' => 500, 'offer_id' => 'WRONG']]])
                ->push(['items' => [['id' => 500, 'offer_id' => 'IDENTITY-1']]]),
            'https://api-seller.ozon.ru/v1/product/info/description' => Http::response(['result' => ['description' => 'Своё описание']]),
        ]);
        $bad = $this->newPlan();
        $this->artisan('catalog:fill-empty-descriptions', ['--plan' => $bad])->assertFailed();
        $this->assertFileDoesNotExist($this->path($bad));
        Http::assertSentCount(2);
        $good = $this->newPlan();
        $this->artisan('catalog:fill-empty-descriptions', ['--plan' => $good])->assertSuccessful();
        config(['catalog_transfer.ozon_client_id' => '456']);
        $this->artisan('catalog:fill-empty-descriptions', [
            '--plan' => $good, '--apply' => hash_file('sha256', $this->path($good)),
        ])->assertFailed();
        $this->assertNull($p->fresh()->description);
        Http::assertSentCount(5);
    }

    public function test_preview_cannot_apply_after_historical_source_changes(): void
    {
        $p = $this->product('H-CHANGED');
        $this->history($p, 'Первый вариант');
        $plan = app(EmptyDescriptionFill::class)->preview('history', 10, 1);
        $this->assertCount(1, $plan['rows']);
        $this->history($p, 'Другой вариант');
        $this->expectException(\RuntimeException::class);
        try {
            app(EmptyDescriptionFill::class)->apply($plan);
        } finally {
            $this->assertNull($p->fresh()->description);
        }
    }
}
