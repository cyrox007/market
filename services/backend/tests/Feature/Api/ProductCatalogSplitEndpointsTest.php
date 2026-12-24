<?php

namespace Tests\Feature\Api;

use App\Models\Pricing\PrivatePriceLink;
use App\Models\Product\Category;
use App\Models\Product\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
        $this->assertMatchesRegularExpression('/catalog_filters_(?:miss|hit_or_skipped);dur=/', $serverTiming);
        $this->assertStringContainsString('catalog_response;dur=', $serverTiming);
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

    public function test_explicit_private_offer_context_applies_to_catalog_search_facets_and_count(): void
    {
        $category = Category::factory()->create(['slug' => 'catalog-private-offer']);
        $sku = Product::factory()->create([
            'name' => 'Offerbound Chair', 'sku' => 'OFFERBOUND-TEST', 'price' => 1500,
            'original_price' => null, 'state' => Product::ACTIVE, 'parent_product_id' => null,
        ]);
        $sku->taxons()->attach($category->id);
        $link = PrivatePriceLink::create([
            'name' => 'Offerbound test', 'product_id' => $sku->id, 'price' => 980,
            'expires_at' => now()->addDay(),
        ]);
        $context = ['X-Private-Price-Context' => (string) $link->id];
        $scope = 'category_slug='.$category->slug;
        $checks = function (int $price, array $headers = []) use ($scope, $sku): void {
            $this->getJson('/api/v1/products?'.$scope.'&include_filters=0', $headers)
                ->assertOk()->assertJsonPath('data.0.id', $sku->id)->assertJsonPath('data.0.price', $price);
            $this->getJson('/api/v1/products/search?q=OFFERBOUND-TEST&include_filters=0', $headers)
                ->assertOk()->assertJsonPath('data.0.id', $sku->id)->assertJsonPath('data.0.price', $price);
            $this->getJson('/api/v1/products/filters?'.$scope, $headers)
                ->assertOk()->assertJsonPath('filters.price.min', $price);
            $this->getJson('/api/v1/products/count?'.$scope.'&price_max=1000', $headers)
                ->assertOk()->assertJsonPath('total', $price === 980 ? 1 : 0);
        };
        $checks(1500, $context); // ID alone is not a grant.
        $this->postJson('/api/v1/private-offers/activate', ['token' => $link->rotateToken()])->assertOk();
        $checks(980, $context);
        $checks(1500); // Nothing from the previous request may reach the public key.
        $link->update(['is_active' => false]);
        $checks(1500, $context);
    }
}
