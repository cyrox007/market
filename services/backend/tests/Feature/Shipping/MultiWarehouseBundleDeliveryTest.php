<?php

namespace Tests\Feature\Shipping;

use App\Actions\Integration\Integration1C\BuildOrderSyncPayloadAction;
use App\Models\Inventory\Warehouse;
use App\Models\Order\Order;
use App\Models\Payment\PaymentMethod;
use App\Models\Product\Product;
use App\Services\Product\SellableBundle;
use App\Services\Shipping\WarehouseDeliveryQuote;
use App\Services\Shipping\WarehouseOrderStock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class MultiWarehouseBundleDeliveryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['bundles.multi_warehouse_enabled' => true]);
        $this->fakeAddress();
    }

    private function kit(): array
    {
        $root = Product::factory()->create([
            'name' => 'Шкаф с антресолью', 'is_variable' => true,
            'is_sellable_bundle' => true, 'price' => 0, 'stock' => 0,
        ]);
        $wardrobes = Product::factory()->create(['name' => 'Шкаф', 'is_variable' => true]);
        $tops = Product::factory()->create(['name' => 'Антресоль', 'is_variable' => true]);
        $offer = Product::factory()->create([
            'name' => 'Комплект Белый', 'parent_product_id' => $root->id,
            'price' => 0, 'stock' => 0, 'sku' => 'KIT-WHITE',
        ]);
        $wardrobe = Product::factory()->create([
            'name' => 'Шкаф белый', 'parent_product_id' => $wardrobes->id,
            'price' => 1000, 'stock' => 0, 'sku' => 'W-WHITE', 'external_id' => '1c-w-white',
        ]);
        $top = Product::factory()->create([
            'name' => 'Антресоль белая', 'parent_product_id' => $tops->id,
            'price' => 500, 'stock' => 0, 'sku' => 'T-WHITE', 'external_id' => '1c-t-white',
        ]);
        $root->sellableBundleGroups()->attach([
            $wardrobes->id => ['sort_order' => 0], $tops->id => ['sort_order' => 1],
        ]);
        app(SellableBundle::class)->saveOfferComposition($offer, [
            ['group_id' => $wardrobes->id, 'product_id' => $wardrobe->id, 'quantity' => 1],
            ['group_id' => $tops->id, 'product_id' => $top->id, 'quantity' => 1],
        ]);
        return [$root, $offer, $wardrobe, $top];
    }

    private function paymentAndContact(): array
    {
        Queue::fake();
        PaymentMethod::firstOrCreate(['code' => 'cash'], ['name' => 'Test payment', 'gateway' => 'manual', 'is_active' => true, 'is_enabled' => true]);
        return ['directory_external_id' => 'house', 'delivery_type' => 'delivery',
            'payment_method' => 'cash', 'contact_name' => 'Buyer', 'contact_phone' => '+79001234567',
            'contact_email' => 'combination@example.test', 'accept_offer' => true, 'accept_personal_data' => true];
    }

    public function test_json_object_key_order_does_not_change_saved_bundle_selection(): void
    {
        [$root, $offer, $sku, $top] = $this->kit();
        $warehouse = $this->warehouse($sku, 5, 100, 'Central');
        $warehouse->productStocks()->create(['product_id' => $top->id, 'quantity' => 5]);
        $response = $this->postJson('/api/v1/cart', ['product_id' => $offer->id, 'quantity' => 1])->assertCreated();
        $item = \Vanilo\Cart\Facades\Cart::model()->items()->firstOrFail();
        $configuration = $item->configuration;
        $configuration['bundle_selection'] = array_map(fn ($line) => [
            'quantity' => $line['quantity'], 'product_id' => $line['product_id'],
        ], $configuration['bundle_selection']);
        $item->update(['configuration' => $configuration]);
        app(\App\Services\Product\CartFulfillment::class)->rememberSelection($item->fresh(), $offer);
        $item->update(['configuration' => $configuration]);
        $expanded = app(\App\Services\Product\CartFulfillment::class)->expand([$item->fresh()]);
        $this->assertCount(2, $expanded);
        $this->assertEquals(2, $expanded->sum('quantity'));
        $this->putJson('/api/v1/cart/'.$response->json('item.id'), ['quantity' => 2])->assertOk();
        $this->assertEquals(4, DB::table('cart_stock_reservations')->sum('quantity'));
        $offer->sellableBundleComponents()->updateExistingPivot($top->id, ['quantity' => 2]);
        try {
            app(\App\Services\Product\CartFulfillment::class)->rememberSelection($item->fresh(), $offer->fresh());
            $this->fail('An actual component quantity change must still be rejected');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('cart', $error->errors());
        }
        $this->expectException(ValidationException::class);
        app(\App\Services\Product\CartFulfillment::class)->expand([$item->fresh()]);
    }

    public function test_cart_reserves_split_quantity_and_releases_all_sources(): void
    {
        [$root, $offer, $sku] = $this->kit();
        $this->warehouse($sku, 3, 100, 'A');
        $this->warehouse($sku, 2, 200, 'B');
        $response = $this->postJson('/api/v1/cart', ['product_id' => $sku->id, 'quantity' => 5])->assertCreated();
        $this->assertDatabaseCount('cart_stock_reservations', 2);
        $this->assertEquals(5, DB::table('cart_stock_reservations')->sum('quantity'));
        $this->deleteJson('/api/v1/cart/'.$response->json('item.id'))->assertOk();
        $this->assertDatabaseCount('cart_stock_reservations', 0);
    }

    public function test_split_cart_update_keeps_original_deadline(): void
    {
        [$root, $offer, $sku, $top] = $this->kit();
        $this->warehouse($sku, 3, 100, 'A');
        $this->warehouse($sku, 2, 200, 'B');
        $response = $this->postJson('/api/v1/cart', ['product_id' => $sku->id, 'quantity' => 5])->assertCreated();
        $deadline = DB::table('cart_stock_reservations')->min('expires_at');
        $this->travel(10)->minutes();
        $this->putJson('/api/v1/cart/'.$response->json('item.id'), ['quantity' => 4])->assertOk();
        $this->assertEquals(4, DB::table('cart_stock_reservations')->sum('quantity'));
        $this->assertSame($deadline, DB::table('cart_stock_reservations')->max('expires_at'));
    }

    public function test_shared_bundle_component_cannot_be_reserved_twice_by_the_same_cart(): void
    {
        [$root, $offer, $sku, $top] = $this->kit();
        $central = $this->warehouse($sku, 1, 100, 'A');
        $central->productStocks()->create(['product_id' => $top->id, 'quantity' => 1]);
        $this->postJson('/api/v1/cart', ['product_id' => $offer->id, 'quantity' => 1])->assertCreated();
        $this->postJson('/api/v1/cart', ['product_id' => $sku->id, 'quantity' => 1])->assertStatus(422);
        $this->assertEquals(1, DB::table('cart_stock_reservations')->where('product_id', $sku->id)->sum('quantity'));
        $this->assertSame(1, \Vanilo\Cart\Facades\Cart::model()->items()->count());
    }

    public function test_preorder_component_is_orderable_without_fake_physical_stock(): void
    {
        [$root, $offer, $sku, $top] = $this->kit();
        $first = $this->warehouse($sku, 2, 100, 'Central');
        $first->productStocks()->create(['product_id' => $top->id, 'quantity' => 0]);
        $top->update(['backorder' => true]);
        $composition = app(SellableBundle::class)->composition($root->id, $offer->id);
        $this->assertSame(0, app(SellableBundle::class)->availableSets($composition['items']));
        $this->assertTrue(app(SellableBundle::class)->canOrder($composition['items']));
        $this->getJson('/api/v1/products/'.$offer->slug)->assertOk()
            ->assertJsonPath('product.in_stock', false)->assertJsonPath('product.available_to_order', true);
        $response = $this->postJson('/api/v1/orders', $this->paymentAndContact() + [
            'bundle_id' => $root->id, 'primary_sku_id' => $offer->id, 'bundle_quantity' => 1,
            'items' => $composition['items'], 'expected_subtotal' => 1500,
        ])->assertCreated();
        $order = Order::findOrFail($response->json('order.id'));
        $this->assertEquals(1, $first->productStocks()->where('product_id', $sku->id)->value('reserved_quantity'));
        $this->assertEquals(1, $first->productStocks()->where('product_id', $top->id)->value('reserved_quantity'));
        $payload = app(BuildOrderSyncPayloadAction::class)->execute($order);
        $topLine = collect($payload['products'])->first(fn ($line) => $line['modifications'] === ['1c-t-white']);
        $this->assertSame(1, $topLine['preorderQuantity']);
        $this->assertTrue($order->fulfillment_snapshot['has_preorders']);
        $this->assertNull($order->fulfillment_snapshot['delivery']['date_max']);
        try {
            app(WarehouseOrderStock::class)->consume($order);
            $this->fail('Preorder cannot be delivered before physical receipt');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('stock', $error->errors());
        }
        $first->productStocks()->where('product_id', $top->id)->update(['quantity' => 1]);
        app(WarehouseOrderStock::class)->consume($order);
        $this->assertEquals(0, $first->productStocks()->where('product_id', $top->id)->value('quantity'));
        $this->assertSame(2, $order->items()->count());
    }

    public function test_mixed_cart_keeps_bundle_price_and_shared_component_reservations(): void
    {
        [$root, $offer, $sku, $top] = $this->kit();
        $offer->update(['bundle_price' => 1200]);
        $central = $this->warehouse($sku, 5, 100, 'Central');
        $central->productStocks()->create(['product_id' => $top->id, 'quantity' => 5]);
        $this->postJson('/api/v1/cart', ['product_id' => $offer->id, 'quantity' => 1])->assertCreated();
        $this->postJson('/api/v1/cart', ['product_id' => $sku->id, 'quantity' => 1])->assertCreated();
        $this->assertEquals(2, DB::table('cart_stock_reservations')->where('product_id', $sku->id)->sum('quantity'));
        $this->postJson('/api/v1/shipping/quote', ['directory_external_id' => 'house'])
            ->assertOk()->assertJsonPath('subtotal', 2200);
        $response = $this->postJson('/api/v1/orders', $this->paymentAndContact() + ['expected_subtotal' => 2200])->assertCreated();
        $order = Order::findOrFail($response->json('order.id'));
        $this->assertEquals(2200, $order->subtotal);
        $this->assertSame(2, $order->bundle_snapshot['version']);
        $this->assertEquals(1200, $order->bundle_snapshot['bundles'][0]['subtotal']);
        $this->assertEquals(2, $order->items()->where('product_id', $sku->id)->sum('quantity'));
        $this->assertEquals(1, $order->items()->where('product_id', $top->id)->sum('quantity'));
        $this->assertFalse($order->items()->where('product_id', $offer->id)->exists());
        $this->assertDatabaseCount('cart_stock_reservations', 0);
    }

    public function test_preorder_on_multiple_sources_is_exported_and_cancelled_without_creating_stock(): void
    {
        [$root, $offer, $sku, $top] = $this->kit();
        $first = $this->warehouse($sku, 2, 100, 'A');
        $second = $this->warehouse($top, 0, 200, 'B');
        $top->update(['backorder' => true]);
        $composition = app(SellableBundle::class)->composition($root->id, $offer->id);
        $response = $this->postJson('/api/v1/orders', $this->paymentAndContact() + [
            'bundle_id' => $root->id, 'primary_sku_id' => $offer->id, 'bundle_quantity' => 1,
            'items' => $composition['items'], 'expected_subtotal' => 1500,
        ])->assertCreated();
        $order = Order::findOrFail($response->json('order.id'));
        $this->assertTrue($order->fulfillment_snapshot['has_preorders']);
        $this->assertSame('multi', $order->fulfillment_snapshot['stock_mode']);
        $payload = app(BuildOrderSyncPayloadAction::class)->execute($order);
        $this->assertSame(1, collect($payload['products'])->sum('preorderQuantity'));
        app(WarehouseOrderStock::class)->release($order);
        $this->assertEquals(2, $first->productStocks()->first()->quantity);
        $this->assertEquals(0, $second->productStocks()->first()->quantity);
        $this->assertEquals(0, $second->productStocks()->first()->reserved_quantity);
    }

    public function test_missing_source_service_tariff_blocks_the_selected_service(): void
    {
        [$root, $offer, $sku, $top] = $this->kit();
        $this->warehouse($sku, 2, 100, 'A')->deliveryProfiles()->first()->update(['service_tariffs' => ['assembly_price' => 100]]);
        $this->warehouse($top, 2, 200, 'B');
        $items = app(SellableBundle::class)->composition($root->id, $offer->id)['items'];
        $quote = app(WarehouseDeliveryQuote::class)->calculate('house', $items, null, [
            'allow_multi_warehouse' => true, 'requires_assembly' => true,
        ]);
        $this->assertFalse($quote['available']);
        $this->assertNull($quote['selected']);
    }

    public function test_simple_and_variable_bundles_can_share_one_cart_and_one_component(): void
    {
        [$root, $offer, $sku, $top] = $this->kit();
        $simple = Product::factory()->create(['price' => 2000, 'is_sellable_bundle' => true, 'is_variable' => false]);
        $simple->sellableBundleComponents()->attach($top->id, ['quantity' => 1, 'sort_order' => 0]);
        $central = $this->warehouse($sku, 5, 100, 'Central');
        $central->productStocks()->create(['product_id' => $top->id, 'quantity' => 5]);
        $central->productStocks()->create(['product_id' => $simple->id, 'quantity' => 5]);
        $this->postJson('/api/v1/cart', ['product_id' => $offer->id, 'quantity' => 1])->assertCreated();
        $this->postJson('/api/v1/cart', ['product_id' => $simple->id, 'quantity' => 1])->assertCreated();
        $response = $this->postJson('/api/v1/orders', $this->paymentAndContact() + ['expected_subtotal' => 4000])->assertCreated();
        $order = Order::findOrFail($response->json('order.id'));
        $this->assertEquals(4000, $order->subtotal);
        $this->assertCount(2, $order->bundle_snapshot['bundles']);
        $this->assertEquals(2, $order->items()->where('product_id', $top->id)->sum('quantity'));
        $this->assertFalse($order->items()->where('product_id', $offer->id)->exists());
    }

    public function test_preorder_bundle_can_be_picked_up_after_arrival_without_fake_reservation(): void
    {
        [$root, $offer, $sku, $top] = $this->kit();
        $central = $this->warehouse($sku, 2, 100, 'Central');
        $central->update(['pickup_enabled' => true, 'address' => 'Test pickup address', 'latitude' => 52.6, 'longitude' => 39.6]);
        $this->partialMock(\App\Services\Shipping\WarehousePickup::class)->shouldReceive('customerPoint')->andReturn(['latitude' => 52.6, 'longitude' => 39.6]);
        $central->productStocks()->create(['product_id' => $top->id, 'quantity' => 0]);
        $top->update(['backorder' => true]);
        $body = $this->paymentAndContact();
        unset($body['directory_external_id']);
        $response = $this->postJson('/api/v1/orders', array_replace($body, [
            'delivery_type' => 'pickup', 'pickup_directory_external_id' => 'region48', 'warehouse_id' => $central->id,
            'bundle_id' => $root->id, 'primary_sku_id' => $offer->id, 'bundle_quantity' => 1,
            'items' => app(SellableBundle::class)->composition($root->id, $offer->id)['items'],
            'expected_subtotal' => 1500,
        ]))->assertCreated();
        $order = Order::findOrFail($response->json('order.id'));
        $this->assertTrue($order->fulfillment_snapshot['has_preorders']);
        $this->assertNull($order->fulfillment_snapshot['ready']['date_min']);
        $this->assertEquals(1, $central->productStocks()->where('product_id', $top->id)->value('reserved_quantity'));
        $this->assertEquals(0, $order->delivery_cost);
    }

    public function test_multisource_services_are_priced_for_every_shipment(): void
    {
        [$root, $offer, $sku, $top] = $this->kit();
        $first = $this->warehouse($sku, 2, 100, 'A');
        $second = $this->warehouse($top, 2, 200, 'B');
        $type = \App\Models\Shipping\DeliveryHandlingType::factory()->create(['requires_floor' => false]);
        $service = \App\Models\Shipping\AdditionalService::create(['name' => 'Packing', 'slug' => 'packing', 'code' => 'packing', 'price_type' => 'fixed', 'is_active' => true]);
        foreach ([$first, $second] as $warehouse) {
            $warehouse->deliveryProfiles()->first()->update(['service_tariffs' => [
                'assembly_price' => 100, 'handling' => [['id' => $type->id, 'base_price' => 50]],
                'additional' => [['id' => $service->id, 'price' => 25]],
            ]]);
        }
        $items = app(SellableBundle::class)->composition($root->id, $offer->id)['items'];
        $selected = app(WarehouseDeliveryQuote::class)->calculate('house', $items, null, [
            'allow_multi_warehouse' => true, 'requires_assembly' => true,
            'delivery_handling_type_id' => $type->id, 'additional_services' => [['id' => $service->id]],
        ])['selected'];
        $this->assertNotNull($selected);
        $this->assertEquals(400, $selected['delivery_cost']);
        $this->assertEquals(200, $selected['assembly_cost']);
        $this->assertEquals(50, $selected['additional_services_cost']);
        $this->assertEquals(650, $selected['total_fulfillment_cost']);
        $this->assertEquals(50, $selected['additional_services'][0]['price']);
    }

    public function test_zero_stock_regular_sku_can_be_ordered_when_backorder_is_enabled(): void
    {
        Queue::fake();
        $sku = Product::factory()->create(['price' => 500, 'stock' => 0, 'backorder' => true]);
        $warehouse = $this->warehouse($sku, 0, 100, 'Central');
        $this->getJson('/api/v1/products/'.$sku->slug)->assertOk()
            ->assertJsonPath('product.stock', 0)->assertJsonPath('product.in_stock', false)
            ->assertJsonPath('product.available_to_order', true);
        PaymentMethod::create(['name' => 'Test payment', 'code' => 'cash', 'gateway' => 'manual', 'is_active' => true, 'is_enabled' => true]);
        $response = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $sku->id, 'quantity' => 2]],
            'expected_subtotal' => 1000, 'directory_external_id' => 'house', 'delivery_type' => 'delivery',
            'payment_method' => 'cash', 'contact_name' => 'Buyer', 'contact_phone' => '+79001234567',
            'contact_email' => 'backorder@example.test', 'accept_offer' => true, 'accept_personal_data' => true,
        ])->assertCreated();
        $this->assertEquals(0, $warehouse->productStocks()->first()->quantity);
        $this->assertTrue(Order::findOrFail($response->json('order.id'))->fulfillment_snapshot['contains_backorder']);
    }

    public function test_stock_loss_after_quote_requires_recalculation_instead_of_preserving_false_dates(): void
    {
        [$root, $offer, $sku, $top] = $this->kit();
        $warehouse = $this->warehouse($sku, 2, 100, 'Central');
        $part = $warehouse->productStocks()->create(['product_id' => $top->id, 'quantity' => 1]);
        $top->update(['backorder' => true]);
        $items = app(SellableBundle::class)->composition($root->id, $offer->id)['items'];
        $quote = app(WarehouseDeliveryQuote::class)->calculate('house', $items)['selected'];
        $this->assertFalse($quote['contains_backorder']);
        $part->update(['quantity' => 0]);
        $order = Order::factory()->create(['fulfillment_snapshot' => $quote,
            'bundle_snapshot' => ['bundle_id' => $root->id], 'cooling_until' => now()->addHour(),
            'status' => \App\Models\Order\OrderStatus::MANAGER_PROCESSING->value]);
        try {
            DB::transaction(fn () => app(WarehouseOrderStock::class)->reserve($order));
            $this->fail('Changed stock must require a new quote');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('cart', $error->errors());
        }
        $this->assertEquals(0, $warehouse->productStocks()->sum('reserved_quantity'));
    }

    public function test_multisource_stock_loss_requires_requote_without_partial_reservations(): void
    {
        [$root, $offer, $sku, $top] = $this->kit();
        $first = $this->warehouse($sku, 2, 100, 'A');
        $second = $this->warehouse($top, 1, 200, 'B');
        $top->update(['backorder' => true]);
        $items = app(SellableBundle::class)->composition($root->id, $offer->id)['items'];
        $quote = app(WarehouseDeliveryQuote::class)->calculate('house', $items, null, ['allow_multi_warehouse' => true])['selected'];
        $this->assertSame('multi', $quote['stock_mode']);
        $this->assertFalse($quote['has_preorders']);
        $second->productStocks()->update(['quantity' => 0]);
        $order = Order::factory()->create(['fulfillment_snapshot' => $quote, 'cooling_until' => now()->addHour(), 'status' => \App\Models\Order\OrderStatus::MANAGER_PROCESSING->value]);
        try {
            DB::transaction(fn () => app(WarehouseOrderStock::class)->reserve($order));
            $this->fail('Changed source stock requires a fresh quote');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('cart', $error->errors());
        }
        $this->assertEquals(0, $first->productStocks()->sum('reserved_quantity'));
        $this->assertEquals(0, $second->productStocks()->sum('reserved_quantity'));
    }

    public function test_growing_shortage_after_preorder_quote_requires_recalculation(): void
    {
        [$root, $offer, $sku, $top] = $this->kit();
        $warehouse = $this->warehouse($sku, 5, 100, 'Central');
        $part = $warehouse->productStocks()->create(['product_id' => $top->id, 'quantity' => 1]);
        $top->update(['backorder' => true]);
        $items = app(SellableBundle::class)->composition($root->id, $offer->id, 2)['items'];
        $quote = app(WarehouseDeliveryQuote::class)->calculate('house', $items)['selected'];
        $this->assertTrue($quote['has_preorders']);
        $part->update(['quantity' => 0]);
        $order = Order::factory()->create(['fulfillment_snapshot' => $quote, 'cooling_until' => now()->addHour(), 'status' => \App\Models\Order\OrderStatus::MANAGER_PROCESSING->value]);
        try {
            DB::transaction(fn () => app(WarehouseOrderStock::class)->reserve($order));
            $this->fail('Preorder quantities cannot silently grow after quote');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('cart', $error->errors());
        }
        $this->assertEquals(0, $warehouse->productStocks()->sum('reserved_quantity'));
    }

    public function test_disabled_rollout_does_not_offer_cross_warehouse_stock_or_delivery(): void
    {
        config(['bundles.multi_warehouse_enabled' => false]);
        [$root, $offer, $wardrobe, $top] = $this->kit();
        $this->warehouse($wardrobe, 3, 100, 'Шкафы');
        $this->warehouse($top, 3, 200, 'Антресоли');
        $composition = app(SellableBundle::class)->composition($root->id, $offer->id);
        $this->assertSame(0, app(SellableBundle::class)->availableSets($composition['items']));
        $quote = app(WarehouseDeliveryQuote::class)->calculate('house', $composition['items'], null, ['allow_multi_warehouse' => true]);
        $this->assertFalse($quote['available']);
    }

    public function test_source_free_delivery_threshold_uses_discounted_checkout_prices(): void
    {
        [$root, $offer, $wardrobe, $top] = $this->kit();
        $first = $this->warehouse($wardrobe, 3, 100, 'Шкафы');
        $this->warehouse($top, 3, 200, 'Антресоли');
        $first->deliveryProfiles()->first()->update(['free_delivery_threshold' => 900]);
        $composition = app(SellableBundle::class)->composition($root->id, $offer->id);
        $quote = app(WarehouseDeliveryQuote::class)->calculate('house', $composition['items'], null, [
            'allow_multi_warehouse' => true,
            '_priced_unit_prices' => [$wardrobe->id => 800, $top->id => 500],
        ]);
        $this->assertEquals(300, $quote['selected']['delivery_cost']);
        $this->assertFalse($quote['selected']['service_options']['assembly']['available']);
        $this->assertSame([], $quote['selected']['service_options']['handling']);
        $this->assertSame([], $quote['selected']['service_options']['additional']);
    }

    public function test_weighted_handling_is_priced_per_actual_shipment_instead_of_entire_order(): void
    {
        [$root, $offer, $sku, $top] = $this->kit();
        $sku->update(['weight' => 30]);
        $top->update(['weight' => 30]);
        $lift = \App\Models\Shipping\DeliveryHandlingType::factory()->create(['requires_floor' => false, 'requires_elevator' => true]);
        $tariffs = ['handling' => [['id' => $lift->id, 'weight_limit_kg' => 50, 'weight_up_to_price' => 300, 'weight_over_price' => 500]]];
        $a = $this->warehouse($sku, 2, 100, 'A');
        $b = $this->warehouse($top, 2, 200, 'B');
        $a->deliveryProfiles()->first()->update(['service_tariffs' => $tariffs]);
        $b->deliveryProfiles()->first()->update(['service_tariffs' => $tariffs]);
        $lines = [['product_id' => $sku->id, 'quantity' => 1], ['product_id' => $top->id, 'quantity' => 1]];
        $quote = app(WarehouseDeliveryQuote::class)->calculate('house', $lines, null, [
            'allow_multi_warehouse' => true, 'delivery_handling_type_id' => $lift->id,
        ]);
        $this->assertCount(2, $quote['selected']['warehouse_allocations']);
        $this->assertEquals(600, $quote['selected']['handling_cost']);
        $this->assertEquals(900, $quote['selected']['total_fulfillment_cost']);
        $this->assertEquals(600, $quote['selected']['service_options']['handling'][0]['elevator_price']);
    }

    private function warehouse(Product $sku, int $quantity, int $deliveryCost, string $name): Warehouse
    {
        $warehouse = Warehouse::create([
            'address_snapshot' => ['path' => [['kind' => 'region', 'externalId' => 'region48']]],
            'name' => $name, 'is_active' => true, 'stock_mode' => 'quantity',
            'processing_days_min' => 1, 'processing_days_max' => 2,
        ]);
        $warehouse->productStocks()->create(['product_id' => $sku->id, 'quantity' => $quantity]);
        $warehouse->deliveryProfiles()->create([
            'name' => 'По области', 'coverage_type' => 'locations',
            'directory_territories' => [['region_id' => 'region48']],
            'base_price' => $deliveryCost, 'service_tariffs' => [],
            'delivery_days_min' => 1, 'delivery_days_max' => 3,
        ]);
        return $warehouse;
    }

    private function fakeAddress(): void
    {
        Http::fake(function ($request) {
            $region = ['kind' => 'region', 'externalId' => 'region48', 'name' => 'Липецкая область'];
            return Http::response([
                'target' => str_ends_with($request->url(), '/region48') ? $region
                    : ['kind' => 'building', 'externalId' => 'house', 'name' => '1'],
                'path' => [$region, ['kind' => 'locality', 'externalId' => 'lipetsk', 'name' => 'Липецк']],
                'label' => 'Липецк, тестовый дом 1',
            ]);
        });
    }

    public function test_kit_stock_is_computed_from_parts_stored_at_different_sources(): void
    {
        [$root, $offer, $wardrobe, $top] = $this->kit();
        $this->warehouse($wardrobe, 3, 100, 'Склад шкафов');
        $this->warehouse($top, 2, 200, 'Склад антресолей');

        $composition = app(SellableBundle::class)->composition($root->id, $offer->id);
        $this->assertSame(2, app(SellableBundle::class)->availableSets($composition['items']));
        $this->assertNotContains($offer->id, array_column($composition['items'], 'product_id'));
        $this->assertSame(0, (int) $offer->fresh()->stock);
        $this->assertSame(0, (int) $root->fresh()->stock);
    }

    public function test_quote_exposes_each_source_and_delivery_cost_once_per_warehouse(): void
    {
        $this->fakeAddress();
        [$root, $offer, $wardrobe, $top] = $this->kit();
        $first = $this->warehouse($wardrobe, 3, 100, 'Шкафы');
        $second = $this->warehouse($top, 3, 200, 'Антресоли');
        $composition = app(SellableBundle::class)->composition($root->id, $offer->id);

        $singleSource = app(WarehouseDeliveryQuote::class)->calculate('house', $composition['items']);
        $this->assertFalse($singleSource['available']);

        $quote = app(WarehouseDeliveryQuote::class)->calculate(
            'house', $composition['items'], null, ['allow_multi_warehouse' => true]
        );
        $this->assertTrue($quote['available']);
        $this->assertSame('multi', $quote['selected']['stock_mode']);
        $this->assertTrue($quote['selected']['multi_warehouse']);
        $this->assertCount(2, $quote['selected']['warehouse_allocations']);
        $this->assertEquals(300, $quote['selected']['delivery_cost']);
        $allocations = collect($quote['selected']['warehouse_allocations'])->keyBy('warehouse_id');
        $this->assertSame($wardrobe->id, $allocations[$first->id]['items'][0]['product_id']);
        $this->assertSame($top->id, $allocations[$second->id]['items'][0]['product_id']);

        $this->postJson('/api/v1/shipping/quote', [
            'directory_external_id' => 'house',
            'bundle_id' => $root->id, 'primary_sku_id' => $offer->id, 'bundle_quantity' => 1,
            'items' => $composition['items'],
        ])->assertOk()->assertJsonPath('selected.multi_warehouse', true)
            ->assertJsonPath('selected.delivery_cost', 300);
    }

    public function test_checkout_reserves_only_physical_skus_at_their_actual_warehouses_and_cancel_releases_both(): void
    {
        Queue::fake();
        $this->fakeAddress();
        [$root, $offer, $wardrobe, $top] = $this->kit();
        $first = $this->warehouse($wardrobe, 2, 100, 'Шкафы');
        $second = $this->warehouse($top, 2, 200, 'Антресоли');
        PaymentMethod::create([
            'name' => 'Наличные', 'code' => 'cash', 'gateway' => 'manual',
            'is_active' => true, 'is_enabled' => true,
        ]);
        $response = $this->withHeader('Idempotency-Key', 'multi-warehouse-kit')
            ->postJson('/api/v1/orders', [
                'bundle_id' => $root->id, 'primary_sku_id' => $offer->id, 'bundle_quantity' => 1,
                'items' => [
                    ['product_id' => $wardrobe->id, 'quantity' => 1],
                    ['product_id' => $top->id, 'quantity' => 1],
                ],
                'expected_subtotal' => 1500,
                'directory_external_id' => 'house', 'delivery_type' => 'delivery',
                'payment_method' => 'cash',
                'contact_name' => 'Покупатель', 'contact_phone' => '+79001234567',
                'contact_email' => 'buyer-kit@example.test',
                'accept_offer' => true, 'accept_personal_data' => true,
            ])->assertCreated()->assertJsonPath('order.delivery_cost', 300);

        $order = Order::findOrFail($response->json('order.id'));
        $this->assertSame('multi', $order->fulfillment_snapshot['stock_mode']);
        $this->assertCount(2, $order->fulfillment_snapshot['warehouse_allocations']);
        $this->assertSame([$wardrobe->id, $top->id], $order->items->pluck('product_id')->all());
        $this->assertNotContains($offer->id, $order->items->pluck('product_id')->all());
        $this->assertSame(0, (int) $offer->fresh()->stock);
        $this->assertEquals(1, $first->productStocks()->first()->reserved_quantity);
        $this->assertEquals(1, $second->productStocks()->first()->reserved_quantity);

        $payload = app(BuildOrderSyncPayloadAction::class)->execute($order);
        $this->assertNull($payload['warehouseExternalId']);
        $this->assertSame([$first->external_id, $second->external_id],
            array_column($payload['products'], 'warehouseExternalId'));
        $this->assertSame([['1c-w-white'], ['1c-t-white']],
            array_column($payload['products'], 'modifications'));

        $this->withHeader('X-Order-Token', $response->json('guest_order_token'))
            ->postJson('/api/v1/order-access/'.$order->id.'/cancel')->assertOk();
        $this->assertEquals(0, $first->productStocks()->first()->reserved_quantity);
        $this->assertEquals(0, $second->productStocks()->first()->reserved_quantity);
        $this->assertSame([], app(WarehouseOrderStock::class)->release($order));
    }

    public function test_failed_reservation_on_second_source_does_not_reserve_first_source(): void
    {
        $this->fakeAddress();
        [$root, $offer, $wardrobe, $top] = $this->kit();
        $first = $this->warehouse($wardrobe, 2, 100, 'Шкафы');
        $second = $this->warehouse($top, 2, 200, 'Антресоли');
        $composition = app(SellableBundle::class)->composition($root->id, $offer->id);
        $snapshot = app(WarehouseDeliveryQuote::class)->calculate(
            'house', $composition['items'], null, ['allow_multi_warehouse' => true]
        )['selected'];
        $order = Order::factory()->create(['fulfillment_snapshot' => $snapshot]);
        $second->productStocks()->first()->update(['quantity' => 0]);

        try {
            DB::transaction(fn () => app(WarehouseOrderStock::class)->reserve($order));
            $this->fail('Stock must fail as a whole');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('cart', $e->errors());
        }
        $this->assertEquals(0, $first->productStocks()->first()->reserved_quantity);
        $this->assertArrayNotHasKey('stock_state', $order->fresh()->fulfillment_snapshot);
    }

    public function test_confirmation_consumes_reserved_quantities_at_both_original_sources(): void
    {
        $this->fakeAddress();
        [$root, $offer, $wardrobe, $top] = $this->kit();
        $first = $this->warehouse($wardrobe, 2, 100, 'Шкафы');
        $second = $this->warehouse($top, 2, 200, 'Антресоли');
        $composition = app(SellableBundle::class)->composition($root->id, $offer->id);
        $snapshot = app(WarehouseDeliveryQuote::class)->calculate('house',
            $composition['items'], null, ['allow_multi_warehouse' => true])['selected'];
        $order = Order::factory()->create([
            'fulfillment_snapshot' => $snapshot,
            'cooling_until' => now()->addHour(),
            'status' => \App\Models\Order\OrderStatus::MANAGER_PROCESSING->value,
        ]);

        DB::transaction(fn () => app(WarehouseOrderStock::class)->reserve($order));
        $this->assertEquals(1, $first->productStocks()->first()->reserved_quantity);
        $this->assertEquals(1, $second->productStocks()->first()->reserved_quantity);
        app(WarehouseOrderStock::class)->consume($order);

        $this->assertSame('consumed', $order->fresh()->fulfillment_snapshot['stock_state']);
        $this->assertDatabaseHas('onec_order_stock_fences', ['order_id'=>$order->id, 'warehouse_id'=>$first->id, 'product_id'=>$wardrobe->id, 'movement_state'=>'consumed', 'confirmed_at'=>null]);
        $this->assertDatabaseHas('onec_order_stock_fences', ['order_id'=>$order->id, 'warehouse_id'=>$second->id, 'product_id'=>$top->id, 'movement_state'=>'consumed', 'confirmed_at'=>null]);
        $first->update(['external_id'=>'FIRST-FENCE']);
        $second->update(['external_id'=>'SECOND-FENCE']);
        $sync = app(\App\Actions\Inventory\Sync\ApplyOneCStockSnapshotAction::class);
        $this->assertSame(1,$sync->execute($wardrobe,[['stockId'=>'FIRST-FENCE','count'=>2]])['blocked_stock_rows']);
        $this->assertSame(1,$sync->execute($top,[['stockId'=>'SECOND-FENCE','count'=>2]])['blocked_stock_rows']);
        $this->assertEquals(1, $first->productStocks()->first()->quantity);
        $this->assertEquals(1, $second->productStocks()->first()->quantity);
        $this->assertEquals(0, $first->productStocks()->first()->reserved_quantity);
        $this->assertEquals(0, $second->productStocks()->first()->reserved_quantity);
        // A repeated consume cannot deduct twice.
        app(WarehouseOrderStock::class)->consume($order);
        $this->assertEquals(1, $first->productStocks()->first()->quantity);
        $this->assertEquals(1, $second->productStocks()->first()->quantity);
    }

    public function test_public_quote_hides_nested_fingerprints_and_splits_sku_across_sources(): void
    {
        $this->fakeAddress();
        [$root, $offer, $wardrobe, $top] = $this->kit();
        $this->warehouse($wardrobe, 1, 100, 'Шкафы');
        $this->warehouse($top, 1, 200, 'Антресоли');
        $composition = app(SellableBundle::class)->composition($root->id, $offer->id);
        $response = $this->postJson('/api/v1/shipping/quote', [
            'directory_external_id' => 'house',
            'bundle_id' => $root->id, 'primary_sku_id' => $offer->id, 'bundle_quantity' => 1,
            'items' => $composition['items'],
        ])->assertOk()->assertJsonPath('selected.multi_warehouse', true);
        $this->assertStringNotContainsString('profile_fingerprint', $response->getContent());
        $this->assertStringNotContainsString('warehouse_fingerprint', $response->getContent());

        // Same SKU can be supplied by two one-unit warehouses.
        $second = $this->warehouse($wardrobe, 1, 100, 'Другие шкафы');
        $result = app(WarehouseDeliveryQuote::class)->calculate('house', [
            ['product_id' => $wardrobe->id, 'quantity' => 2],
            ['product_id' => $top->id, 'quantity' => 1],
        ], null, ['allow_multi_warehouse' => true]);
        $this->assertTrue($result['available']);
        $this->assertCount(3, $result['selected']['warehouse_allocations']);
    }

    public function test_split_sku_reserves_and_releases_every_source(): void
    {
        [$root, $offer, $sku, $top] = $this->kit();
        $first = $this->warehouse($sku, 1, 100, 'A');
        $second = $this->warehouse($sku, 1, 200, 'B');
        $quote = app(WarehouseDeliveryQuote::class)->calculate('house', [
            ['product_id' => $sku->id, 'quantity' => 2],
        ], null, ['allow_multi_warehouse' => true])['selected'];
        $this->assertEquals(300, $quote['delivery_cost']);
        $this->assertSame(1, app(SellableBundle::class)->availableSets([
            ['product_id' => $sku->id, 'quantity' => 2],
        ]));
        $order = Order::factory()->create([
            'fulfillment_snapshot' => $quote, 'cooling_until' => now()->addHour(),
            'status' => \App\Models\Order\OrderStatus::MANAGER_PROCESSING->value,
        ]);
        DB::transaction(fn () => app(WarehouseOrderStock::class)->reserve($order));
        $this->assertEquals(1, $first->productStocks()->first()->reserved_quantity);
        $this->assertEquals(1, $second->productStocks()->first()->reserved_quantity);
        app(WarehouseOrderStock::class)->release($order);
        $this->assertEquals(0, $first->productStocks()->first()->reserved_quantity);
        $this->assertEquals(0, $second->productStocks()->first()->reserved_quantity);
    }

    public function test_split_checkout_exports_each_source_quantity_without_merging_skus(): void
    {
        Queue::fake();
        [$root, $offer, $sku, $top] = $this->kit();
        $first = $this->warehouse($sku, 1, 100, 'A');
        $second = $this->warehouse($sku, 1, 200, 'B');
        $this->warehouse($top, 2, 300, 'C');
        PaymentMethod::create([
            'name' => 'Cash', 'code' => 'cash', 'gateway' => 'manual',
            'is_active' => true, 'is_enabled' => true,
        ]);
        $response = $this->postJson('/api/v1/orders', [
            'bundle_id' => $root->id, 'primary_sku_id' => $offer->id, 'bundle_quantity' => 2,
            'items' => [['product_id' => $sku->id, 'quantity' => 2], ['product_id' => $top->id, 'quantity' => 2]],
            'expected_subtotal' => 3000, 'directory_external_id' => 'house', 'delivery_type' => 'delivery',
            'payment_method' => 'cash', 'contact_name' => 'Buyer', 'contact_phone' => '+79001234567',
            'contact_email' => 'split@example.test', 'accept_offer' => true, 'accept_personal_data' => true,
        ])->assertCreated();
        $order = Order::findOrFail($response->json('order.id'));
        $payload = app(BuildOrderSyncPayloadAction::class)->execute($order);
        $parts = collect($payload['products'])->filter(fn ($line) => $line['modifications'] === ['1c-w-white']);
        $this->assertCount(2, $parts);
        $this->assertEqualsCanonicalizing([$first->external_id, $second->external_id], $parts->pluck('warehouseExternalId')->all());
        $this->assertSame([1, 1], $parts->pluck('quantity')->values()->all());
        $this->assertEquals(3000, collect($payload['products'])->sum(fn ($line) => $line['quantity'] * $line['promoPrice']));
    }

    public function test_multi_source_kit_with_zero_stock_backorder_preserves_physical_quantity_and_releases(): void
    {
        Queue::fake();
        [$root, $offer, $wardrobe, $top] = $this->kit();
        $top->update(['backorder' => true]);
        $first = $this->warehouse($wardrobe, 2, 100, 'Шкафы');
        $second = $this->warehouse($top, 0, 200, 'Антресоли под заказ');
        $composition = app(SellableBundle::class)->composition($root->id, $offer->id);
        $this->assertSame(0, app(SellableBundle::class)->availableSets($composition['items']));
        $this->assertTrue(app(SellableBundle::class)->canOrder($composition['items']));
        $quote = app(WarehouseDeliveryQuote::class)->calculate('house', $composition['items'], null, [
            'allow_multi_warehouse' => true,
            'allow_component_backorder' => true,
        ]);
        $this->assertTrue($quote['available']);
        $this->assertTrue($quote['selected']['contains_backorder']);
        $this->assertSame('multi', $quote['selected']['stock_mode']);
        $this->assertNull($quote['selected']['delivery_days_max']);

        $order = Order::factory()->create([
            'fulfillment_snapshot' => $quote['selected'],
            'bundle_snapshot' => ['bundle_id' => $root->id, 'primary_sku_id' => $offer->id],
            'cooling_until' => now()->addHour(),
            'status' => \App\Models\Order\OrderStatus::MANAGER_PROCESSING->value,
        ]);
        DB::transaction(fn () => app(WarehouseOrderStock::class)->reserve($order));
        $this->assertSame(0.0, (float) $second->productStocks()->first()->quantity);
        $this->assertEquals(1, $second->productStocks()->first()->reserved_quantity);
        $this->assertEquals(1, $first->productStocks()->first()->reserved_quantity);

        try {
            app(WarehouseOrderStock::class)->consume($order);
            $this->fail('Cannot consume a backordered SKU before goods arrive');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('stock', $e->errors());
        }
        $this->assertSame('reserved', $order->fresh()->fulfillment_snapshot['stock_state']);
        $second->productStocks()->first()->update(['quantity' => 1]);
        app(WarehouseOrderStock::class)->consume($order);
        $this->assertEquals(0, $second->productStocks()->first()->reserved_quantity);
        $this->assertEquals(0, $second->productStocks()->first()->quantity);
        $this->assertEquals(1, $first->productStocks()->first()->quantity);
        $this->assertSame('consumed', $order->fresh()->fulfillment_snapshot['stock_state']);
    }

    public function test_pickup_does_not_promise_unconfigured_inter_warehouse_transfer(): void
    {
        [$root, $offer, $wardrobe, $top] = $this->kit();
        $this->warehouse($wardrobe, 2, 100, 'Шкафы')->update(['pickup_enabled' => true, 'address' => 'Шкафы', 'latitude' => 52.6, 'longitude' => 39.6]);
        $this->warehouse($top, 2, 200, 'Антресоли')->update(['pickup_enabled' => true, 'address' => 'Антресоли', 'latitude' => 52.6, 'longitude' => 39.6]);
        $composition = app(SellableBundle::class)->composition($root->id, $offer->id);
        $this->assertSame([], app(\App\Services\Shipping\WarehousePickup::class)->options($composition['items'], ['latitude' => 52.6, 'longitude' => 39.6]));
    }
}
