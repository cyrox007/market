<?php

namespace Tests\Feature\Api;

use App\Models\Product\Category;
use App\Models\Product\Product;
use App\Models\Shipping\ShippingLocation;
use App\Services\Inventory\WarehouseStockResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Tests\Concerns\ProductColorFixtures;
use Tests\TestCase;

class IndividualSkuCatalogTest extends TestCase
{
    use ProductColorFixtures;

    private function items(): array
    {
        WarehouseStockResolver::clearCache();
        $category = Category::factory()->create();
        $parent = Product::factory()->create(['name' => 'Бруно', 'is_variable' => true, 'state' => 'active']);
        $parent->taxons()->attach($category);
        $red = Product::factory()->create(['name' => 'Красный', 'sku' => 'AUDIT-RED-001', 'parent_product_id' => $parent->id, 'state' => 'active', 'price' => 100]);
        $blue = Product::factory()->create(['name' => 'Синий', 'sku' => 'AUDIT-BLUE-002', 'parent_product_id' => $parent->id, 'state' => 'active', 'price' => 300]);
        $simple = Product::factory()->create(['state' => 'active', 'price' => 200]);
        $simple->taxons()->attach($category);
        foreach ([[$red, 'red'], [$blue, 'blue']] as [$product, $name]) {
            $this->colorRow($product, $name);
        }

        return [$category, $parent, $red, $blue, $simple];
    }

    public function test_catalog_pagination_counts_each_sku_once_with_own_price_and_url(): void
    {
        [$category, $parent, $red, $blue, $simple] = $this->items();
        $url = '/api/v1/products?category_slug='.$category->slug.'&sort_by=price&sort_order=asc&per_page=2';
        $first = $this->getJson($url)->assertOk()->assertJsonPath('meta.total', 3);
        $this->assertSame([$red->id, $simple->id], array_column($first->json('data'), 'id'));
        $first->assertJsonPath('data.0.slug', $red->slug)->assertJsonPath('data.0.sku', $red->sku)->assertJsonPath('data.0.parent_id', $parent->id);
        $this->assertSame(100.0, (float) $first->json('data.0.price'));
        $first->assertJsonPath('meta.fulfillment.delivery_quote_endpoint', '/api/v1/shipping/quote');
        $this->getJson($url.'&page=2')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $blue->id);
        $this->getJson('/api/v1/products/count?category_slug='.$category->slug)->assertExactJson(['total' => 3]);
    }

    public function test_catalog_cards_are_reused_across_regions_and_orders_and_invalidated_on_changes(): void
    {
        // Use the real serialized database cache for this multi-request regression,
        // not an object-reference array cache.
        config(['cache.default' => 'database']);
        [$category, $parent, $red, $blue, $simple] = $this->items();
        // Color-row fixtures schedule a deferred global revision bump. Complete
        // the fixture's after-response work before testing the first cold read.
        app(\Illuminate\Support\Defer\DeferredCallbackCollection::class)->invoke();
        $firstLocation = ShippingLocation::factory()->create(['is_active' => true]);
        $secondLocation = ShippingLocation::factory()->create(['is_active' => true]);
        config(['api_metrics.enabled' => true, 'api_metrics.header_response_time' => true]);
        $url = '/api/v1/products?category_slug='.$category->slug.'&sort_by=price&shipping_location_id=';

        $first = $this->getJson($url.$firstLocation->id.'&sort_order=asc')->assertOk()->assertJsonPath('meta.total', 3);
        $this->assertSame([$red->id, $simple->id, $blue->id], array_column($first->json('data'), 'id'));
        $this->assertStringContainsString('catalog_cards_miss;', $first->headers->get('Server-Timing'));
        $ids = array_map('intval', [$red->id, $blue->id, $simple->id]);
        sort($ids, SORT_NUMERIC);
        $key = Product::cacheKey('idx:sku-cards-v1:'.sha1(json_encode([
            Cache::get('catalog_filters_revision', '0'), Cache::get('fulfillment_revision', '0'), $ids,
        ])));
        $this->assertNotNull(Cache::get($key), 'The shared batch must be stored under the current revision.');

        $other = $this->getJson($url.$secondLocation->id.'&sort_order=desc')->assertOk()->assertJsonPath('meta.total', 3);
        $this->assertSame([$blue->id, $simple->id, $red->id], array_column($other->json('data'), 'id'));
        $this->assertStringContainsString('catalog_page_miss;', $other->headers->get('Server-Timing'));
        $this->assertStringContainsString('catalog_cards_hit_or_empty;', $other->headers->get('Server-Timing'));
        $this->assertSame(300.0, (float) $other->json('data.0.price'));

        $red->update(['name' => 'Новое название', 'price' => 400]);
        $changed = $this->getJson($url.$secondLocation->id.'&sort_order=desc')->assertOk()
            ->assertJsonPath('data.0.id', $red->id)->assertJsonPath('data.0.name', 'Новое название');
        $this->assertSame(400.0, (float) $changed->json('data.0.price'));
        $this->assertStringContainsString('catalog_cards_miss;', $changed->headers->get('Server-Timing'));

        $category->update(['name' => 'Новое название категории']);
        $renamed = $this->getJson($url.$firstLocation->id.'&sort_order=asc')->assertOk();
        $this->assertStringContainsString('catalog_cards_miss;', $renamed->headers->get('Server-Timing'));
        $this->assertSame('Новое название категории', $renamed->json('data.0.category.name'));
    }

    public function test_single_flight_hits_warm_cache_and_does_not_run_a_contending_fill(): void
    {
        config(['cache.default' => 'array']);
        $repository = Cache::store();
        $key = 'catalog-single-flight-test';
        $lock = $repository->getStore()->lock('catalog-fill:'.hash('sha256', $key), 120);
        $this->assertTrue($lock->get());
        $calls = 0;
        $fill = function () use (&$calls) {
            $calls++;

            return ['result'];
        };
        try {
            try {
                Product::rememberSingleFlight($repository, $key, 300, $fill, 0);
                $this->fail('A contending cold request must time out, not fill.');
            } catch (LockTimeoutException) {
                $this->assertSame(0, $calls);
            }
            $repository->put($key, [], 300);
            $this->assertSame([], Product::rememberSingleFlight($repository, $key, 300, $fill, 0));
            $this->assertSame(0, $calls);
        } finally {
            $lock->release();
        }
        $repository->forget($key);
        $this->assertSame(['result'], Product::rememberSingleFlight($repository, $key, 300, $fill, 0));
        $this->assertSame(['result'], Product::rememberSingleFlight($repository, $key, 300, $fill, 0));
        $this->assertSame(1, $calls);
    }

    public function test_single_flight_releases_lock_after_failed_fill(): void
    {
        config(['cache.default' => 'array']);
        $repository = Cache::store();
        $key = 'catalog-single-flight-failure';
        try {
            Product::rememberSingleFlight($repository, $key, 300, fn () => throw new \RuntimeException('fill failed'), 0);
            $this->fail('The exception must be propagated.');
        } catch (\RuntimeException $error) {
            $this->assertSame('fill failed', $error->getMessage());
        }
        $this->assertNull($repository->get($key));
        $this->assertSame(['recovered'], Product::rememberSingleFlight($repository, $key, 300, fn () => ['recovered'], 0));
    }

    public function test_catalog_busy_is_distinct_from_address_directory_outage(): void
    {
        config(['cache.default' => 'array']);
        // Simulate an exhausted wait on the existing Product cache entry point
        // without sleeping or querying another worker.
        $controller = app(\App\Http\Controllers\Api\ProductController::class);
        $method = new \ReflectionMethod($controller, 'catalogCacheFill');
        try {
            $method->invoke($controller, fn () => throw new LockTimeoutException);
            $this->fail('Expected catalog busy response.');
        } catch (\Illuminate\Http\Exceptions\HttpResponseException $error) {
            $response = $error->getResponse();
            $this->assertSame(503, $response->getStatusCode());
            $this->assertSame('catalog_cache_busy', json_decode($response->getContent(), true)['code']);
            $this->assertSame('2', $response->headers->get('Retry-After'));
            $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        }
    }

    public function test_manual_featured_selection_does_not_require_fabricated_sales(): void
    {
        [, $parent, $red, $blue] = $this->items();
        $red->update(['units_sold' => 0]);
        $blue->update(['units_sold' => 0]);
        $collection = \App\Models\Product\ProductCollection::create([
            'name' => 'Популярные', 'slug' => 'featured', 'is_auto' => false, 'is_active' => true, 'limit' => 8,
        ]);
        $collection->products()->attach($parent->id, ['sort_order' => 0]);
        $response = $this->getJson('/api/v1/products/featured')->assertOk()->assertJsonCount(2, 'data');
        $this->assertSame([$red->id, $blue->id], array_column($response->json('data'), 'id'));
        $this->assertSame([0, 0], array_column($response->json('data'), 'units_sold'));
    }

    public function test_search_and_filters_apply_to_the_same_offer(): void
    {
        [$category, $parent, $red, $blue] = $this->items();
        $this->getJson('/api/v1/products/search?q=AUDIT-BLUE-002')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $blue->id);
        $this->getJson('/api/v1/products/search?q='.urlencode('Бруно').'&colors=red')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $red->id);
        $this->getJson('/api/v1/products/search?q=AUDIT-RED-001&price_min=150')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/products?colors=red&price_min=150')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_facets_count_sibling_offers_individually(): void
    {
        [$category, $parent, $red, $blue] = $this->items();
        $blue->colorRows()->update(['color_solution_id' => $this->colorSolution('red')->id]);
        $response = $this->getJson('/api/v1/products?category_slug='.$category->slug.'&colors=red')->assertOk()->assertJsonCount(2, 'data');
        $this->assertSame(2, $response->json('meta.filters.colors.0.count'));
        $response->assertJsonPath('meta.total', 2);
    }

    public function test_inactive_parent_hides_only_its_offers_and_empty_group_is_not_sellable(): void
    {
        [$category, $parent, $red, $blue, $simple] = $this->items();
        $parent->update(['state' => 'inactive']);
        Product::factory()->create(['state' => 'active', 'is_variable' => true]);
        $this->getJson('/api/v1/products')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $simple->id);
    }

    public function test_archived_region_rules_do_not_change_sku_prices_or_visibility(): void
    {
        [$category, $parent, $red, $blue, $simple] = $this->items();
        $location = ShippingLocation::factory()->create(['is_active' => true]);
        DB::table('product_region_rules')->insert([
            ['product_id' => $parent->id, 'variant_id' => $red->id, 'shipping_location_id' => $location->id, 'price_override' => 900, 'is_hidden' => false, 'is_active' => true, 'priority' => 100],
            ['product_id' => $parent->id, 'variant_id' => $blue->id, 'shipping_location_id' => $location->id, 'price_override' => null, 'is_hidden' => true, 'is_active' => true, 'priority' => 100],
        ]);
        $query = '?shipping_location_id='.$location->id.'&sort_by=price&sort_order=asc';
        $response = $this->getJson('/api/v1/products'.$query)->assertOk()->assertJsonCount(3, 'data');
        $this->assertSame([$red->id, $simple->id, $blue->id], array_column($response->json('data'), 'id'));
        $this->assertSame(100.0, (float) $response->json('data.0.price'));
        $this->getJson('/api/v1/products'.$query.'&price_min=250')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $blue->id);
        $this->getJson('/api/v1/products/count'.$query.'&price_min=250')->assertExactJson(['total' => 1]);
    }

    public function test_archived_parent_hiding_rule_does_not_hide_active_skus(): void
    {
        [$category, $parent, $red, $blue, $simple] = $this->items();
        $location = ShippingLocation::factory()->create(['is_active' => true]);
        DB::table('product_region_rules')->insert([
            ['product_id' => $parent->id, 'variant_id' => null, 'shipping_location_id' => $location->id, 'is_hidden' => true, 'is_active' => true, 'priority' => 100],
            ['product_id' => $parent->id, 'variant_id' => $red->id, 'shipping_location_id' => $location->id, 'is_hidden' => false, 'is_active' => true, 'priority' => 100],
        ]);
        $response = $this->getJson('/api/v1/products?shipping_location_id='.$location->id)->assertOk();
        $this->assertEqualsCanonicalizing([$red->id, $blue->id, $simple->id], array_column($response->json('data'), 'id'));
    }

    public function test_home_lists_and_existing_manual_collections_return_skus_not_groups(): void
    {
        [$category, $parent, $red, $blue, $simple] = $this->items();
        $this->getJson('/api/v1/products/new')->assertOk()->assertJsonCount(3, 'data');
        $collection = \App\Models\Product\ProductCollection::create(['name' => 'Audit', 'slug' => 'audit', 'is_active' => true, 'is_auto' => false, 'limit' => 10]);
        $collection->products()->attach($parent->id, ['sort_order' => 1]);
        $collection->products()->attach($simple->id, ['sort_order' => 0]);
        $response = $this->getJson('/api/v1/products/collections/audit')->assertOk()->assertJsonCount(3, 'data');
        $this->assertSame([$simple->id, $red->id, $blue->id], array_column($response->json('data'), 'id'));
    }
}
