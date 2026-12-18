<?php

namespace Tests\Feature\Api;

use App\Models\Product\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProductProgressiveLoadingTest extends TestCase
{
    use RefreshDatabase;

    public function test_core_keeps_product_and_skips_editorial_relation_queries(): void
    {
        $product = Product::factory()->create([
            'state' => 'active', 'related_products_mode' => 'manual', 'price' => 1300,
        ]);
        $related = Product::factory()->create(['state' => 'active']);
        $bundle = Product::factory()->create(['state' => 'active']);
        $product->attachRelatedProduct($related);
        $product->attachBundleProducts([$bundle->id]);
        $url = '/api/v1/products/'.$product->slug;

        $measure = function (string $url): array {
            Cache::flush();
            DB::flushQueryLog();
            DB::enableQueryLog();
            try {
                $json = $this->getJson($url)->assertOk()->json();
                return [$json, count(DB::getQueryLog())];
            } finally {
                DB::disableQueryLog();
            }
        };

        [$full, $fullQueries] = $measure($url);
        [$core, $coreQueries] = $measure($url.'?include_related=0&include_bundle=0');
        $this->assertSame($full['product'], $core['product']);
        $this->assertSame($full['variant_info'], $core['variant_info']);
        $this->assertArrayNotHasKey('bundle', $core);
        $this->assertArrayNotHasKey('related', $core);
        $this->assertLessThan($fullQueries, $coreQueries);
        $this->assertSame($bundle->id, $full['bundle']['data'][0]['id']);
        $this->assertSame($related->id, $full['related']['data'][0]['id']);

        $this->getJson('/api/v1/products/'.$product->id.'/related')
            ->assertOk()->assertJsonPath('data', $full['related']['data']);
        $this->getJson($url.'?include_related=0')
            ->assertOk()->assertJsonMissingPath('related')->assertJsonPath('bundle.data.0.id', $bundle->id);
        $this->getJson($url.'?include_bundle=0')
            ->assertOk()->assertJsonMissingPath('bundle')->assertJsonPath('related.data.0.id', $related->id);
    }

    public function test_core_keeps_not_found_status(): void
    {
        $this->getJson('/api/v1/products/absent-product?include_related=0&include_bundle=0')->assertNotFound();
    }
}
