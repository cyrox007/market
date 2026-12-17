<?php

namespace Tests\Feature\Api;

use App\Models\Product\Category;
use App\Models\Product\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;

class ProductCatalogSplitEndpointsTest extends TestCase
{
    use RefreshDatabase;

    public function test_products_endpoint_can_skip_filter_facets_without_changing_pagination(): void
    {
        Product::factory()->count(3)->create([
            'state' => Product::ACTIVE,
            'parent_product_id' => null,
        ]);

        $response = $this->getJson('/api/v1/products?per_page=2&include_filters=false')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.filters', null);

        $this->assertSame(2, $response->json('meta.per_page'));
    }

    public function test_products_endpoint_keeps_filter_metadata_for_legacy_callers_by_default(): void
    {
        $category = Category::factory()->create(['slug' => 'catalog-split-legacy']);
        $product = Product::factory()->create([
            'state' => Product::ACTIVE,
            'parent_product_id' => null,
        ]);
        $product->taxons()->attach($category->id);

        $this->getJson('/api/v1/products?category_slug=catalog-split-legacy')
            ->assertOk()
            ->assertJsonStructure(['data', 'meta' => ['filters' => ['price', 'colors', 'sizes', 'attributes']]]);
    }

    public function test_filters_endpoint_reports_filter_and_response_timing(): void
    {
        Cache::flush();
        Config::set('api_metrics.enabled', true);
        Config::set('api_metrics.header_response_time', true);
        Config::set('api_metrics.store_enabled', false);

        $category = Category::factory()->create(['slug' => 'catalog-split-timing']);
        $product = Product::factory()->create([
            'state' => Product::ACTIVE,
            'parent_product_id' => null,
        ]);
        $product->taxons()->attach($category->id);

        $response = $this->getJson('/api/v1/products/filters?category_slug=catalog-split-timing')
            ->assertOk()
            ->assertJsonStructure(['filters' => ['price', 'colors', 'sizes', 'attributes']]);

        $serverTiming = $response->headers->get('Server-Timing');
        $this->assertIsString($serverTiming);
        $this->assertStringContainsString('catalog_filters_miss;dur=', $serverTiming);
        $this->assertStringContainsString('catalog_response;dur=', $serverTiming);

        $cachedResponse = $this->getJson('/api/v1/products/filters?category_slug=catalog-split-timing')->assertOk();
        $cachedServerTiming = $cachedResponse->headers->get('Server-Timing');
        $this->assertIsString($cachedServerTiming);
        $this->assertStringContainsString('catalog_filters_hit_or_skipped;dur=', $cachedServerTiming);
    }

    public function test_filters_endpoint_uses_the_same_category_and_filter_context_as_products(): void
    {
        $category = Category::factory()->create(['slug' => 'catalog-split-facets']);
        $matching = Product::factory()->create([
            'name' => 'Matching product',
            'state' => Product::ACTIVE,
            'parent_product_id' => null,
        ]);
        $matching->taxons()->attach($category->id);
        $other = Product::factory()->create([
            'name' => 'Outside category',
            'state' => Product::ACTIVE,
            'parent_product_id' => null,
        ]);

        $this->getJson('/api/v1/products/filters?category_slug=catalog-split-facets')
            ->assertOk()
            ->assertJsonStructure(['filters' => ['price', 'colors', 'sizes', 'attributes']]);

        $products = $this->getJson('/api/v1/products?category_slug=catalog-split-facets&include_filters=false')
            ->assertOk();

        $ids = collect($products->json('data'))->pluck('id')->map(fn ($id) => (int) $id);
        $this->assertTrue($ids->contains($matching->id));
        $this->assertFalse($ids->contains($other->id));
    }
}
