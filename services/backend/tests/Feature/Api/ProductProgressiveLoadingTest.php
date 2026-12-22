<?php

namespace Tests\Feature\Api;

use App\Models\Inventory\Warehouse;
use App\Models\Pricing\PricingRule;
use App\Models\Pricing\PrivatePriceLink;
use App\Models\Product\Product;
use App\Models\Shipping\ShippingLocation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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
                return [$json, array_column(DB::getQueryLog(), 'query')];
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
        $this->assertLessThan(count($fullQueries), count($coreQueries));
        foreach (['product_related_products', 'product_bundle_products'] as $pivot) {
            $this->assertStringContainsString($pivot, implode("\n", $fullQueries));
            $this->assertStringNotContainsString($pivot, implode("\n", $coreQueries));
        }
        $this->assertSame($bundle->id, $full['bundle']['data'][0]['id']);
        $this->assertSame($related->id, $full['related']['data'][0]['id']);

        $this->getJson('/api/v1/products/'.$product->id.'/related')
            ->assertOk()->assertJsonPath('data', $full['related']['data']);
        $this->getJson($url.'?include_related=0')
            ->assertOk()->assertJsonMissingPath('related')->assertJsonPath('bundle.data.0.id', $bundle->id);
        $this->getJson($url.'?include_bundle=0')
            ->assertOk()->assertJsonMissingPath('bundle')->assertJsonPath('related.data.0.id', $related->id);
    }

    public function test_variable_parent_and_offer_keep_the_same_payload_and_use_root_recommendations(): void
    {
        $parent = Product::factory()->create(['state' => 'active', 'is_variable' => true, 'related_products_mode' => 'manual']);
        $offer = Product::factory()->create(['state' => 'active', 'parent_product_id' => $parent->id, 'sku' => 'CHAIR-RED', 'price' => 1300]);
        $inactive = Product::factory()->create(['state' => 'inactive', 'parent_product_id' => $parent->id]);
        $related = Product::factory()->create(['state' => 'active']);
        $parent->attachRelatedProduct($related);

        foreach ([$parent, $offer] as $entry) {
            $url = '/api/v1/products/'.$entry->slug;
            $full = $this->getJson($url)->assertOk()->json();
            $core = $this->getJson($url.'?include_related=0&include_bundle=0')->assertOk()
                ->assertJsonMissingPath('related')->assertJsonMissingPath('bundle')
                ->assertJsonPath('product.id', $entry->id)
                ->assertJsonPath('product.is_variant', $entry->isVariant())
                ->assertJsonPath('product.variants.0.id', $offer->id)
                ->assertJsonPath('product.variants.0.price', 1300)
                ->assertJsonCount(1, 'product.variants');
            $this->assertSame($full['product'], $core->json('product'));
            $this->assertSame($full['variant_info'], $core->json('variant_info'));
            $this->assertSame($related->id, $full['related']['data'][0]['id']);
            $this->getJson('/api/v1/products/'.$entry->id.'/related')->assertOk()
                ->assertJsonPath('data', $full['related']['data']);
        }
        $this->getJson('/api/v1/products/'.$inactive->slug.'?include_related=0&include_bundle=0')->assertNotFound();
    }

    public function test_sellable_bundle_components_and_price_are_part_of_core_not_the_editorial_list(): void
    {
        $kit = Product::factory()->create(['state' => 'active', 'is_sellable_bundle' => true, 'price' => 1500]);
        $part = Product::factory()->create(['state' => 'active', 'sku' => 'TOP-RED', 'price' => 700]);
        $editorial = Product::factory()->create(['state' => 'active']);
        $kit->sellableBundleComponents()->attach($part->id, ['quantity' => 2, 'sort_order' => 1]);
        $kit->attachBundleProducts([$editorial->id]);
        $url = '/api/v1/products/'.$kit->slug;
        $full = $this->getJson($url)->assertOk()->assertJsonPath('bundle.data.0.id', $editorial->id);
        $core = $this->getJson($url.'?include_related=0&include_bundle=0')->assertOk()
            ->assertJsonMissingPath('bundle')
            ->assertJsonPath('product.is_sellable_bundle', true)
            ->assertJsonPath('product.price', 2900)
            ->assertJsonCount(2, 'product.sellable_bundle_components')
            ->assertJsonPath('product.sellable_bundle_components.0.product_id', $kit->id)
            ->assertJsonPath('product.sellable_bundle_components.1.product_id', $part->id)
            ->assertJsonPath('product.sellable_bundle_components.1.quantity', 2);
        $this->assertSame($full->json('product'), $core->json('product'));
        $this->getJson('/api/v1/products/'.$kit->id.'/bundle')->assertOk()
            ->assertJsonPath('data', $full->json('bundle.data'));
    }

    public function test_regional_prices_and_warehouse_stock_match_in_core_and_deferred_recommendations(): void
    {
        $region = ShippingLocation::factory()->create(['type' => 'region', 'code' => '48', 'is_active' => true]);
        $other = ShippingLocation::factory()->create(['type' => 'region', 'code' => '50', 'is_active' => true]);
        $product = Product::factory()->create(['state' => 'active', 'price' => 1300, 'related_products_mode' => 'manual', 'backorder' => false]);
        $related = Product::factory()->create(['state' => 'active', 'price' => 1000, 'backorder' => false]);
        $product->attachRelatedProduct($related);
        // В БД хранится короткий код субъекта (VARCHAR(10)), в справочнике — полный КЛАДР.
        $directoryRegionCode = '4800000000000';
        Http::fake(function () use ($region, $directoryRegionCode) {
            $directoryRegion = ['kind' => 'region', 'externalId' => $directoryRegionCode, 'name' => $region->name, 'kladrCode' => $directoryRegionCode];

            return Http::response(['target' => $directoryRegion, 'path' => [$directoryRegion], 'label' => $region->name]);
        });
        $warehouse = Warehouse::create(['name' => 'Региональный склад', 'is_active' => true, 'source_type' => 'physical', 'stock_mode' => 'quantity']);
        $warehouse->deliveryProfiles()->create([
            'name' => 'Область', 'coverage_type' => 'locations', 'is_active' => true, 'base_price' => 500,
            'directory_territories' => [['region_id' => $directoryRegionCode]], 'service_tariffs' => [],
        ]);
        $warehouse->productStocks()->create(['product_id' => $product->id, 'quantity' => 7]);
        $warehouse->productStocks()->create(['product_id' => $related->id, 'quantity' => 3]);
        PricingRule::create([
            'name' => 'Региональная акция', 'is_active' => true, 'target_type' => 'products',
            'product_ids' => [$product->id, $related->id], 'audience_type' => 'all',
            'location_ids' => [$region->id], 'adjustment_type' => 'discount_percent', 'amount' => 50,
        ]);

        // Воспроизводим переход секунды непосредственно при загрузке цены рекомендации.
        $this->freezeTime();
        $clock = now()->copy();
        $crossed = false;
        DB::listen(function ($query) use (&$crossed, $clock, $related): void {
            if (! $crossed && str_contains($query->sql, 'pricing_base')
                && str_contains($query->sql, 'AS pricing_rule_id')
                && (int) ($query->bindings[array_key_last($query->bindings)] ?? 0) === (int) $related->id) {
                $crossed = true;
                $this->travelTo($clock->copy()->addSecond());
            }
        });

        foreach ([[$region, 650, 7, 500, 3], [$other, 1300, 0, 1000, 0]] as [$location, $price, $stock, $relatedPrice, $relatedStock]) {
            $url = '/api/v1/products/'.$product->slug.'?shipping_location_id='.$location->id;
            $full = $this->getJson($url)->assertOk()
                ->assertJsonPath('related.data.0.id', $related->id)
                ->assertJsonPath('related.data.0.price', $relatedPrice)
                ->assertJsonPath('related.data.0.stock', $relatedStock);
            $this->assertTrue($crossed, 'SQL рекомендации должен пересечь границу секунды');
            $core = $this->getJson($url.'&include_related=0&include_bundle=0')->assertOk()
                ->assertJsonPath('product.price', $price)->assertJsonPath('product.stock', $stock)
                ->assertJsonPath('product.in_stock', $stock > 0);
            $this->assertSame($full->json('product'), $core->json('product'));
            $this->getJson('/api/v1/products/'.$product->id.'/related?region_id='.$location->id)
                ->assertOk()->assertJsonPath('data', $full->json('related.data'));
        }
    }

    public function test_personal_prices_do_not_cross_buyers_with_or_without_editorial_lists(): void
    {
        $product = Product::factory()->create(['state' => 'active', 'price' => 1000]);
        $buyer = User::factory()->create();
        $other = User::factory()->create();
        PricingRule::create([
            'name' => 'Персональная цена', 'is_active' => true, 'target_type' => 'products',
            'product_ids' => [$product->id], 'audience_type' => 'users', 'user_ids' => [$buyer->id],
            'adjustment_type' => 'discount_percent', 'amount' => 10,
        ]);
        $url = '/api/v1/products/'.$product->slug;
        $this->getJson($url)->assertOk()->assertJsonPath('product.price', 1000);

        foreach ([[$buyer, 900], [$other, 1000]] as [$customer, $price]) {
            $full = $this->actingAs($customer)->getJson($url)->assertOk()->assertJsonPath('product.price', $price);
            $core = $this->actingAs($customer)->getJson($url.'?include_related=0&include_bundle=0')
                ->assertOk()->assertJsonPath('product.price', $price);
            $this->assertSame($full->json('product'), $core->json('product'));
        }
        $this->getJson($url.'?include_related=0&include_bundle=0')->assertOk()->assertJsonPath('product.price', 1000);
    }

    public function test_closed_offer_requires_active_grant_and_context_in_core_and_full_responses(): void
    {
        $product = Product::factory()->create(['state' => 'active', 'price' => 1500]);
        $link = PrivatePriceLink::create([
            'name' => 'Закрытое предложение', 'product_id' => $product->id, 'price' => 1000,
            'expires_at' => now()->addMinute(),
        ]);
        $url = '/api/v1/products/'.$product->slug;
        $coreUrl = $url.'?include_related=0&include_bundle=0';
        $context = ['X-Private-Price-Context' => (string) $link->id];
        $this->getJson($coreUrl, $context)->assertOk()->assertJsonPath('product.price', 1500);
        $this->postJson('/api/v1/private-offers/activate', ['token' => $link->rotateToken()])->assertOk();
        $this->getJson($coreUrl)->assertOk()->assertJsonPath('product.price', 1500);
        $full = $this->getJson($url, $context)->assertOk()->assertJsonPath('product.price', 1000);
        $core = $this->getJson($coreUrl, $context)->assertOk()->assertJsonPath('product.price', 1000);
        $this->assertSame($full->json('product'), $core->json('product'));

        $this->travel(1)->minutes();
        $this->getJson($coreUrl, $context)->assertOk()->assertJsonPath('product.price', 1500);
    }

    public function test_core_keeps_not_found_status(): void
    {
        $this->getJson('/api/v1/products/absent-product?include_related=0&include_bundle=0')->assertNotFound();
    }

    public function test_private_offer_expiring_during_price_sql_keeps_current_public_discount(): void
    {
        $this->freezeTime();
        $clock = now()->copy();
        $product = Product::factory()->create(['state' => 'active', 'price' => 1500]);
        PricingRule::create([
            'name' => 'Открытая акция', 'is_active' => true, 'target_type' => 'products',
            'product_ids' => [$product->id], 'audience_type' => 'all',
            'adjustment_type' => 'discount_percent', 'amount' => 20,
        ]);
        $link = PrivatePriceLink::create([
            'name' => 'Закрытое предложение', 'product_id' => $product->id, 'price' => 1000,
            'expires_at' => $clock->copy()->addSecond(),
        ]);
        $this->postJson('/api/v1/private-offers/activate', ['token' => $link->rotateToken()])->assertOk();
        $crossed = false;
        DB::listen(function ($query) use (&$crossed, $clock): void {
            if (! $crossed && str_contains($query->sql, 'pricing_base') && str_contains($query->sql, 'AS pricing_rule_id')) {
                $crossed = true;
                $this->travelTo($clock->copy()->addSecond());
            }
        });
        $url = '/api/v1/products/'.$product->slug.'?include_related=0&include_bundle=0';
        $context = ['X-Private-Price-Context' => (string) $link->id];
        $this->getJson($url, $context)->assertOk()->assertJsonPath('product.price', 1200);
        $this->assertTrue($crossed, 'Допуск должен истечь после SQL расчёта');
        $this->getJson($url, $context)->assertOk()->assertJsonPath('product.price', 1200);
        $this->getJson($url)->assertOk()->assertJsonPath('product.price', 1200);
    }
}
