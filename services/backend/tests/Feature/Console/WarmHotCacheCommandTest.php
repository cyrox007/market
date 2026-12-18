<?php

namespace Tests\Feature\Console;

use App\Http\Controllers\Api\ProductController;
use App\Models\Product\Category;
use App\Models\Product\Product;
use App\Models\Product\Room;
use App\Models\Shipping\ShippingLocation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WarmHotCacheCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'cache.default' => 'array',
            'cache_segments.warm_category_limit' => 1,
            'cache_segments.warm_location_contexts' => '[]',
            'api_metrics.enabled' => true,
            'api_metrics.header_response_time' => true,
            'api_metrics.store_enabled' => false,
        ]);
    }

    private function createCategoryWithProduct(string $slug, int $sales): Category
    {
        $category = Category::factory()->create(['slug' => $slug]);
        $product = Product::factory()->create(['units_sold' => $sales]);
        $product->taxons()->attach($category->id);

        return $category;
    }

    public function test_dry_run_uses_storefront_parameters_and_respects_category_and_location_limits(): void
    {
        $this->createCategoryWithProduct('popular', 100);
        $this->createCategoryWithProduct('less-popular', 1);
        $region = ShippingLocation::factory()->create(['type' => 'region', 'location_type' => 'oblast']);
        config(['cache_segments.warm_location_contexts' => json_encode([
            ['region_id' => $region->id, 'directory_external_id' => 'eacb5f15-1a2e-432e-904a-ca56bd635f1b'],
            ['region_id' => $region->id, 'directory_external_id' => 'eacb5f15-1a2e-432e-904a-ca56bd635f1b'],
        ])]);
        Http::fake();

        $this->artisan('cache:warm-hot', ['--dry-run' => true])
            ->expectsOutput('PLANNED /api/v1/categories/tree?view=menu')
            ->expectsOutput('PLANNED /api/v1/rooms/tree?view=menu')
            ->expectsOutput('PLANNED /api/v1/products?category_slug=popular&sort_by=units_sold&sort_order=desc&per_page=12&page=1&include_filters=0')
            ->expectsOutput('PLANNED /api/v1/products/filters?category_slug=popular')
            ->expectsOutput('PLANNED /api/v1/products/filters?category_slug=popular&region_id='.$region->id.'&directory_external_id=eacb5f15-1a2e-432e-904a-ca56bd635f1b')
            ->doesntExpectOutputToContain('less-popular')
            ->expectsOutput('Операций: 10, ошибок: 0 (dry-run)')
            ->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_real_storefront_requests_hit_warmed_product_and_facet_keys_in_each_context(): void
    {
        $this->createCategoryWithProduct('popular', 100);
        $region = ShippingLocation::factory()->create(['type' => 'region', 'location_type' => 'oblast']);
        config(['cache_segments.warm_location_contexts' => [['region_id' => $region->id]]]);
        Cache::flush();

        $this->artisan('cache:warm-hot')->assertSuccessful();

        foreach (['', '&region_id='.$region->id] as $location) {
            $scope = 'category_slug=popular'.$location;
            $cards = $this->getJson('/api/v1/products?'.$scope.'&sort_by=units_sold&sort_order=desc&per_page=12&page=1&include_filters=0')
                ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.filters', null);
            $this->assertStringContainsString('catalog_page_hit;dur=', $cards->headers->get('Server-Timing'));
            $this->assertStringContainsString('catalog_cards_hit_or_empty;dur=', $cards->headers->get('Server-Timing'));

            $filters = $this->getJson('/api/v1/products/filters?'.$scope)
                ->assertOk()->assertJsonStructure(['filters' => ['price', 'colors', 'attributes']]);
            $this->assertStringContainsString('catalog_filters_hit_or_skipped;dur=', $filters->headers->get('Server-Timing'));
            $this->assertStringNotContainsString('catalog_filters_miss;dur=', $filters->headers->get('Server-Timing'));
        }

        foreach ([Category::class, Room::class] as $model) {
            $this->assertTrue(Cache::tags($model::getCacheTags())->has($model::cacheKey('menu_tree_v1')));
        }
    }

    public function test_http_failure_is_counted_and_other_operations_continue(): void
    {
        $this->createCategoryWithProduct('popular', 100);
        $this->partialMock(ProductController::class, function ($mock) {
            $mock->shouldReceive('filters')->once()->andReturn(response()->json(['message' => 'Unavailable'], 503));
        });

        $this->artisan('cache:warm-hot')
            ->expectsOutputToContain('FAIL /api/v1/products/filters?category_slug=popular: HTTP 503')
            ->expectsOutput('Операций: 8, ошибок: 1')
            ->assertFailed();
    }

    public function test_invalid_context_is_a_failure_even_in_dry_run(): void
    {
        config(['cache_segments.warm_location_contexts' => '[{"region_id":0}]']);

        $this->artisan('cache:warm-hot', ['--dry-run' => true])->assertFailed();
    }
}
