<?php

namespace Tests\Feature\Pricing;

use App\Actions\Integration\Integration1C\BuildOrderSyncPayloadAction;
use App\Models\Inventory\Warehouse;
use App\Models\Order\Order;
use App\Models\Payment\PaymentMethod;
use App\Models\Pricing\PricingRule;
use App\Models\Pricing\PrivatePriceLink;
use App\Models\Product\Product;
use App\Models\Shipping\AdditionalService;
use App\Models\Shipping\DeliveryHandlingType;
use App\Models\Shipping\ShippingLocation;
use App\Services\Product\SellableBundle;
use App\Services\Shipping\WarehouseOrderStock;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Synthetic regressions at the established purchase and fulfillment entry points. */
class PrivateOfferBundleFulfillmentTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
    }

    private function kit(): array
    {
        $root = Product::factory()->create(['name' => 'Тестовый комплект', 'is_variable' => true,
            'is_sellable_bundle' => true, 'price' => 0, 'stock' => 0]);
        $wardrobes = Product::factory()->create(['name' => 'Шкаф', 'is_variable' => true]);
        $mezzanines = Product::factory()->create(['name' => 'Антресоль', 'is_variable' => true]);
        $root->sellableBundleGroups()->attach([
            $wardrobes->id => ['sort_order' => 0], $mezzanines->id => ['sort_order' => 1],
        ]);
        $offer = Product::factory()->create(['name' => 'Комплект', 'parent_product_id' => $root->id,
            'sku' => 'TEST-KIT', 'price' => 0, 'stock' => 0]);
        $wardrobe = Product::factory()->create(['name' => 'Шкаф', 'parent_product_id' => $wardrobes->id,
            'price' => 19890, 'stock' => 0, 'sku' => 'TEST-WARD', 'external_id' => 'TEST-1C-WARD']);
        $mezzanine = Product::factory()->create(['name' => 'Антресоль', 'parent_product_id' => $mezzanines->id,
            'price' => 5950, 'stock' => 0, 'sku' => 'TEST-MEZZ', 'external_id' => 'TEST-1C-MEZZ']);
        app(SellableBundle::class)->saveOfferComposition($offer, [
            ['group_id' => $wardrobes->id, 'product_id' => $wardrobe->id, 'quantity' => 1],
            ['group_id' => $mezzanines->id, 'product_id' => $mezzanine->id, 'quantity' => 1],
        ]);
        return [$root, $offer, $wardrobe, $mezzanine];
    }

    private function activate(Product $offer, float $managerPrice = 19230): PrivatePriceLink
    {
        $link = PrivatePriceLink::create(['name' => 'Synthetic private offer', 'product_id' => $offer->id,
            'price' => $managerPrice, 'expires_at' => now()->addDay()]);
        $this->postJson('/api/v1/private-offers/activate', ['token' => $link->rotateToken()])->assertOk();
        $this->withHeader('X-Private-Price-Context', (string) $link->id);
        return $link;
    }

    private function cents(array $rows, string $unit = 'price'): int
    {
        return array_sum(array_map(fn ($row) => (int) round($row[$unit] * 100) * (int) $row['quantity'], $rows));
    }

    private function fakeAddress(): void
    {
        Http::fake(function ($request) {
            $id = rawurldecode(basename(parse_url($request->url(), PHP_URL_PATH)));
            $region = ['kind' => 'region', 'externalId' => 'test-region', 'name' => 'Синтетическая область'];
            return Http::response([
                'target' => $id === 'test-region' ? $region : [
                    'kind' => 'building', 'source' => 'gar', 'externalId' => 'house', 'name' => '1',
                    'latitude' => 52.6, 'longitude' => 39.6, 'coordinatePrecision' => 'building',
                ],
                'path' => [$region, ['kind' => 'locality', 'externalId' => 'test-city', 'name' => 'Тестовый город']],
                'label' => 'Тестовый адрес',
            ]);
        });
    }

    private function contact(): array
    {
        PaymentMethod::create(['code' => 'cash', 'name' => 'Тестовая оплата', 'gateway' => 'manual',
            'is_active' => true, 'is_enabled' => true]);
        return ['payment_method' => 'cash', 'contact_name' => 'Тестовый покупатель',
            'contact_phone' => '+79001234567', 'contact_email' => 'buyer@example.test',
            'accept_offer' => true, 'accept_personal_data' => true];
    }

    private function warehouse(Product $sku, int $quantity, int $delivery, string $name, bool $pickup = false): Warehouse
    {
        $warehouse = Warehouse::create(['name' => $name, 'source_type' => 'physical',
            'external_id' => 'TEST-'.$name, 'stock_mode' => 'quantity', 'is_active' => true,
            'address' => 'Тестовый склад', 'latitude' => 52.6, 'longitude' => 39.6,
            'pickup_enabled' => $pickup,
            'address_snapshot' => ['path' => [['kind' => 'region', 'externalId' => 'test-region']]],
            'processing_days_min' => 1, 'processing_days_max' => 2]);
        $warehouse->productStocks()->create(['product_id' => $sku->id, 'quantity' => $quantity]);
        $warehouse->deliveryProfiles()->create(['name' => 'Тестовый тариф', 'coverage_type' => 'locations',
            'directory_territories' => [['region_id' => 'test-region']], 'base_price' => $delivery,
            'service_tariffs' => [], 'delivery_days_min' => 1, 'delivery_days_max' => 3]);
        return $warehouse;
    }

    public function test_private_bundle_pickup_uses_exact_manager_price_without_delivery_charge_and_preserves_physical_stock(): void
    {
        $this->fakeAddress();
        [$root, $offer, $wardrobe, $mezzanine] = $this->kit();
        $warehouse = $this->warehouse($wardrobe, 4, 3100, 'Pickup', true);
        $warehouse->productStocks()->create(['product_id' => $mezzanine->id, 'quantity' => 4]);
        $this->activate($offer);
        $preview = $this->postJson('/api/v1/orders/one-click', [
            'bundle_id' => $root->id, 'primary_sku_id' => $offer->id, 'quantity' => 1,
        ])->assertOk();
        $response = $this->postJson('/api/v1/orders', $this->contact() + [
            'bundle_id' => $root->id, 'primary_sku_id' => $offer->id, 'bundle_quantity' => 1,
            'items' => $preview->json('items'), 'expected_subtotal' => 19230,
            'delivery_type' => 'pickup', 'pickup_directory_external_id' => 'house', 'warehouse_id' => $warehouse->id,
        ])->assertCreated();
        $order = Order::findOrFail($response->json('order.id'));
        $this->assertEquals(19230, $order->subtotal);
        $this->assertEquals(19230, $preview->json('subtotal'));
        $this->assertEquals(0, $order->delivery_cost);
        $this->assertEquals(0, $order->assembly_cost);
        $this->assertEquals(19230, $order->total);
        $this->assertEquals(19230, $order->getAmount());
        $this->assertSame(1923000, $this->cents($order->items->toArray()));
        $this->assertEqualsCanonicalizing([$wardrobe->id, $mezzanine->id], $order->items->pluck('product_id')->all());
        $payload = app(BuildOrderSyncPayloadAction::class)->execute($order);
        $this->assertSame(1923000, $this->cents($payload['products'], 'promoPrice'));
        $this->assertTrue($payload['pickFromStore']);
        $this->assertEquals(0, $payload['deliveryCost']);
        $this->assertEquals(19230, $payload['total']);
        foreach ([$wardrobe, $mezzanine] as $part) {
            $stock = $warehouse->productStocks()->where('product_id', $part->id)->firstOrFail();
            $this->assertEquals(4, $stock->quantity);
            $this->assertEquals(1, $stock->reserved_quantity);
        }
        app(WarehouseOrderStock::class)->release($order);
        foreach ([$wardrobe, $mezzanine] as $part) {
            $stock = $warehouse->productStocks()->where('product_id', $part->id)->firstOrFail();
            $this->assertEquals(4, $stock->quantity);
            $this->assertEquals(0, $stock->reserved_quantity);
        }
    }

    public function test_exact_manager_price_overrides_lower_regional_promotion_and_survives_city_switch(): void
    {
        [$root, $offer, $wardrobe, $mezzanine] = $this->kit();
        $orel = ShippingLocation::factory()->create(['name' => 'Орёл', 'type' => 'locality', 'is_active' => true]);
        $other = ShippingLocation::factory()->create(['name' => 'Другой город', 'type' => 'locality', 'is_active' => true]);
        PricingRule::create(['name' => 'Синтетическая региональная акция', 'is_active' => true,
            'target_type' => 'products', 'product_ids' => [$wardrobe->id, $mezzanine->id], 'audience_type' => 'all',
            'location_ids' => [$orel->id], 'adjustment_type' => 'discount_percent', 'amount' => 30, 'priority' => 100]);
        $this->getJson('/api/v1/products/'.$offer->slug.'?region_id='.$orel->id)->assertOk()->assertJsonPath('product.price', 18088);
        $this->activate($offer);
        $this->getJson('/api/v1/products/'.$offer->slug.'?region_id='.$orel->id)->assertOk()->assertJsonPath('product.price', 19230);
        $this->postJson('/api/v1/orders/one-click', ['bundle_id' => $root->id, 'primary_sku_id' => $offer->id,
            'quantity' => 1, 'region_id' => $orel->id])->assertOk()->assertJsonPath('subtotal', 19230);
        $this->getJson('/api/v1/products/'.$offer->slug.'?region_id='.$other->id)->assertOk()->assertJsonPath('product.price', 19230);
        $this->getJson('/api/v1/products/'.$offer->slug.'?region_id='.$orel->id)->assertOk()->assertJsonPath('product.price', 19230);
        $this->withHeader('X-Private-Price-Context', '');
        $this->getJson('/api/v1/products/'.$offer->slug.'?region_id='.$orel->id)->assertOk()->assertJsonPath('product.price', 18088);
        $this->getJson('/api/v1/products/'.$offer->slug.'?region_id='.$other->id)->assertOk()->assertJsonPath('product.price', 25840);
        $this->assertEquals(19890, $wardrobe->fresh()->price);
        $this->assertEquals(5950, $mezzanine->fresh()->price);
    }

    public function test_private_bundle_split_warehouse_preorder_keeps_allocated_prices_and_stock_states(): void
    {
        config(['bundles.multi_warehouse_enabled' => true]);
        $this->fakeAddress();
        [$root, $offer, $wardrobe, $mezzanine] = $this->kit();
        $first = $this->warehouse($wardrobe, 2, 1000, 'A');
        $second = $this->warehouse($mezzanine, 0, 2100, 'B');
        $mezzanine->update(['backorder' => true]);
        $this->activate($offer, 16130);
        $preview = $this->postJson('/api/v1/orders/one-click', [
            'bundle_id' => $root->id, 'primary_sku_id' => $offer->id, 'quantity' => 1,
        ])->assertOk();
        $response = $this->postJson('/api/v1/orders', $this->contact() + [
            'bundle_id' => $root->id, 'primary_sku_id' => $offer->id, 'bundle_quantity' => 1,
            'items' => $preview->json('items'), 'expected_subtotal' => 16130,
            'delivery_type' => 'delivery', 'directory_external_id' => 'house',
        ])->assertCreated();
        $order = Order::findOrFail($response->json('order.id'));
        $this->assertEquals(16130, $preview->json('subtotal'));
        $this->assertEquals(16130, $order->subtotal);
        $this->assertEquals(3100, $order->delivery_cost);
        $this->assertEquals(19230, $order->total);
        $this->assertSame(1613000, $this->cents($order->items->toArray()));
        $this->assertTrue($order->fulfillment_snapshot['has_preorders']);
        $this->assertSame('multi', $order->fulfillment_snapshot['stock_mode']);
        $this->assertCount(2, $order->fulfillment_snapshot['warehouse_allocations']);
        $payload = app(BuildOrderSyncPayloadAction::class)->execute($order);
        $this->assertSame(1613000, $this->cents($payload['products'], 'promoPrice'));
        $this->assertEquals(3100, $payload['deliveryCost']);
        $this->assertEquals(19230, $payload['total']);
        $this->assertEquals(1, collect($payload['products'])->sum('preorderQuantity'));
        $this->assertEquals(2, $first->productStocks()->first()->quantity);
        $this->assertEquals(0, $second->productStocks()->first()->quantity);
        $this->assertEquals(1, $first->productStocks()->first()->reserved_quantity);
        $this->assertEquals(1, $second->productStocks()->first()->reserved_quantity);
        app(WarehouseOrderStock::class)->release($order);
        $this->assertEquals(2, $first->productStocks()->first()->quantity);
        $this->assertEquals(0, $second->productStocks()->first()->quantity);
        $this->assertEquals(0, $first->productStocks()->first()->reserved_quantity);
        $this->assertEquals(0, $second->productStocks()->first()->reserved_quantity);
    }

    public function test_shipping_threshold_and_independent_service_tariffs_use_exact_manager_price(): void
    {
        $this->fakeAddress();
        [$root, $offer, $wardrobe, $mezzanine] = $this->kit();
        $warehouse = $this->warehouse($wardrobe, 4, 3100, 'Threshold');
        $warehouse->productStocks()->create(['product_id' => $mezzanine->id, 'quantity' => 4]);
        $handling = DeliveryHandlingType::factory()->create(['requires_floor' => false, 'is_active' => true]);
        $additional = AdditionalService::create(['name' => 'Тестовая упаковка', 'slug' => 'test-packaging', 'code' => 'test-packaging',
            'price_type' => 'fixed', 'is_active' => true]);
        $profile = $warehouse->deliveryProfiles()->firstOrFail();
        $profile->update(['free_delivery_threshold' => 20000, 'service_tariffs' => [
            'assembly_price' => 500, 'handling' => [['id' => $handling->id, 'base_price' => 300]],
            'additional' => [['id' => $additional->id, 'price' => 150]],
        ]]);
        $link = $this->activate($offer, 16130);
        $result = $this->postJson('/api/v1/orders/one-click', ['bundle_id' => $root->id,
            'primary_sku_id' => $offer->id, 'quantity' => 1])->assertOk()->assertJsonPath('subtotal', 16130);
        $body = ['bundle_id' => $root->id, 'primary_sku_id' => $offer->id, 'bundle_quantity' => 1,
            'items' => $result->json('items'), 'directory_external_id' => 'house', 'warehouse_id' => $warehouse->id,
            'requires_assembly' => true, 'delivery_handling_type_id' => $handling->id,
            'additional_services' => [['id' => $additional->id]]];
        $this->postJson('/api/v1/shipping/quote', $body)->assertOk()->assertJsonPath('subtotal', 16130)
            ->assertJsonPath('selected.transport_cost', 3100)->assertJsonPath('selected.delivery_cost', 3400)
            ->assertJsonPath('selected.assembly_cost', 500)->assertJsonPath('selected.additional_services_cost', 150)
            ->assertJsonPath('selected.total_fulfillment_cost', 4050);
        // Ordinary goods would not meet the higher threshold; the manager's exact price does.
        $profile->update(['free_delivery_threshold' => 26000]);
        $link->update(['price' => 27000]);
        $this->postJson('/api/v1/shipping/quote', $body)->assertOk()->assertJsonPath('subtotal', 27000)
            ->assertJsonPath('selected.transport_cost', 0)->assertJsonPath('selected.delivery_cost', 300)
            ->assertJsonPath('selected.assembly_cost', 500)->assertJsonPath('selected.additional_services_cost', 150)
            ->assertJsonPath('selected.total_fulfillment_cost', 950);
        $response = $this->postJson('/api/v1/orders', $body + $this->contact() + [
            'delivery_type' => 'delivery', 'expected_subtotal' => 27000,
        ])->assertCreated();
        $order = Order::findOrFail($response->json('order.id'));
        $this->assertEquals(27000, $order->subtotal);
        $this->assertEquals(300, $order->delivery_cost);
        $this->assertEquals(500, $order->assembly_cost);
        $this->assertEquals(27950, $order->total);
        $this->assertSame(2700000, $this->cents($order->items->toArray()));
        $this->withHeader('X-Private-Price-Context', '');
        $this->postJson('/api/v1/shipping/quote', $body)->assertOk()->assertJsonPath('subtotal', 25840)
            ->assertJsonPath('selected.transport_cost', 3100)->assertJsonPath('selected.total_fulfillment_cost', 4050);
    }

    public function test_expired_direct_offer_requires_price_confirmation_before_reserving_or_creating_order(): void
    {
        $this->fakeAddress();
        [$root, $offer, $wardrobe, $mezzanine] = $this->kit();
        $warehouse = $this->warehouse($wardrobe, 4, 3100, 'Expiry pickup', true);
        $warehouse->productStocks()->create(['product_id' => $mezzanine->id, 'quantity' => 4]);
        $this->activate($offer);
        $params = ['bundle_id' => $root->id, 'primary_sku_id' => $offer->id, 'quantity' => 1];
        $preview = $this->postJson('/api/v1/orders/one-click', $params)->assertOk()->assertJsonPath('subtotal', 19230);
        $this->travel(25)->hours();
        $body = $this->contact() + [
            'bundle_id' => $root->id, 'primary_sku_id' => $offer->id, 'bundle_quantity' => 1,
            'items' => $preview->json('items'), 'delivery_type' => 'pickup',
            'pickup_directory_external_id' => 'house', 'warehouse_id' => $warehouse->id,
        ];
        $this->postJson('/api/v1/orders', $body)->assertStatus(409)->assertJsonPath('code', 'price_changed');
        $this->postJson('/api/v1/orders', $body + ['expected_subtotal' => 19230])->assertStatus(409)->assertJsonPath('subtotal', 25840);
        $this->assertSame(0, Order::count());
        $this->assertEquals(0, $warehouse->productStocks()->sum('reserved_quantity'));
        $this->postJson('/api/v1/orders/one-click', $params)->assertOk()->assertJsonPath('subtotal', 25840);
        $response = $this->postJson('/api/v1/orders', $body + ['expected_subtotal' => 25840])->assertCreated();
        $order = Order::findOrFail($response->json('order.id'));
        $this->assertEquals(25840, $order->subtotal);
        $this->assertEquals(25840, $order->total);
        $this->assertEquals(2, $warehouse->productStocks()->sum('reserved_quantity'));
    }

    public function test_exact_private_price_splits_kopecks_even_after_ordinary_fixed_price_drops_below_it(): void
    {
        [$root, $offer, $wardrobe, $mezzanine] = $this->kit();
        $offer->update(['bundle_price' => 20000.01]);
        $this->activate($offer, 19230.01);
        $preview = $this->postJson('/api/v1/orders/one-click', ['bundle_id' => $root->id,
            'primary_sku_id' => $offer->id, 'quantity' => 3])->assertOk()->assertJsonPath('subtotal', 57690.03);
        $components = $preview->json('priced_components');
        $this->assertEqualsCanonicalizing([$wardrobe->id, $mezzanine->id], array_column($components, 'product_id'));
        $this->assertSame([3, 3], array_column($components, 'quantity'));
        $this->assertSame(5769003, (int) round(array_sum(array_column($components, 'total')) * 100));
        $this->assertSame(5769003, array_sum(array_map(fn ($row) => $this->cents($row['price_allocations'], 'unit_price'), $components)));
        $this->assertGreaterThan(2, array_sum(array_map(fn ($row) => count($row['price_allocations']), $components)));
        $offer->update(['bundle_price' => 19000.01]);
        $this->postJson('/api/v1/orders/one-click', ['bundle_id' => $root->id, 'primary_sku_id' => $offer->id,
            'quantity' => 3])->assertOk()->assertJsonPath('subtotal', 57690.03);
        $this->withHeader('X-Private-Price-Context', '');
        $this->postJson('/api/v1/orders/one-click', ['bundle_id' => $root->id, 'primary_sku_id' => $offer->id,
            'quantity' => 3])->assertOk()->assertJsonPath('subtotal', 57000.03);
        $this->assertEquals(19890, $wardrobe->fresh()->price);
        $this->assertEquals(5950, $mezzanine->fresh()->price);
    }
}
