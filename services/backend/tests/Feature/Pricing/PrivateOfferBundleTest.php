<?php

namespace Tests\Feature\Pricing;

use App\Actions\Integration\Integration1C\BuildOrderSyncPayloadAction;
use App\Models\Inventory\Warehouse;
use App\Models\Order\Order;
use App\Models\Payment\PaymentMethod;
use App\Models\Pricing\PrivatePriceLink;
use App\Models\Product\Product;
use App\Models\Shipping\ShippingLocation;
use App\Services\Fiscalization\ReceiptPayload;
use App\Services\Product\CartFulfillment;
use App\Services\Product\SellableBundle;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;
use Vanilo\Cart\Facades\Cart;

class PrivateOfferBundleTest extends TestCase
{
    private function virtualKit(): array
    {
        $root = Product::factory()->create(['name' => 'Тестовый комплект', 'is_variable' => true, 'is_sellable_bundle' => true, 'price' => 0, 'stock' => 0]);
        $groups = [Product::factory()->create(['is_variable' => true]), Product::factory()->create(['is_variable' => true])];
        $root->sellableBundleGroups()->attach([$groups[0]->id => ['sort_order' => 0], $groups[1]->id => ['sort_order' => 1]]);
        $offers = [];
        foreach (['selected', 'other'] as $name) {
            $virtual = Product::factory()->create(['name' => 'Комплект '.$name, 'parent_product_id' => $root->id, 'sku' => 'KIT-'.$name, 'price' => 0, 'stock' => 0]);
            $parts = [
                Product::factory()->create(['name' => 'Шкаф '.$name, 'parent_product_id' => $groups[0]->id, 'price' => 19890, 'stock' => 20, 'sku' => 'WARD-'.$name, 'external_id' => 'TEST-WARD-'.$name]),
                Product::factory()->create(['name' => 'Антресоль '.$name, 'parent_product_id' => $groups[1]->id, 'price' => 5950, 'stock' => 20, 'sku' => 'MEZZ-'.$name, 'external_id' => 'TEST-MEZZ-'.$name]),
            ];
            app(SellableBundle::class)->saveOfferComposition($virtual, [
                ['group_id' => $groups[0]->id, 'product_id' => $parts[0]->id, 'quantity' => 1],
                ['group_id' => $groups[1]->id, 'product_id' => $parts[1]->id, 'quantity' => 1],
            ]);
            $offers[$name] = [$virtual, ...$parts];
        }
        return [$root, $offers['selected'], $offers['other']];
    }

    private function simpleKit(): array
    {
        $root = Product::factory()->create(['name' => 'Шкаф', 'price' => 19890, 'stock' => 20, 'is_sellable_bundle' => true]);
        $part = Product::factory()->create(['name' => 'Антресоль', 'price' => 5950, 'stock' => 20]);
        $root->sellableBundleComponents()->attach($part->id, ['quantity' => 1, 'sort_order' => 1]);
        return [$root, $part];
    }

    private function activate(Product $sku, float $cap = 19230): PrivatePriceLink
    {
        $link = PrivatePriceLink::create(['name' => 'Synthetic Avito', 'product_id' => $sku->id, 'price' => $cap, 'expires_at' => now()->addDay()]);
        $this->postJson('/api/v1/private-offers/activate', ['token' => $link->rotateToken()])->assertOk()->assertJsonPath('product_id', $sku->id);
        $this->withHeader('X-Private-Price-Context', (string) $link->id);
        return $link;
    }

    private function cents(array $rows, string $unit = 'price'): int
    {
        return array_sum(array_map(fn ($row) => (int) round($row[$unit] * 100) * (int) $row['quantity'], $rows));
    }

    public function test_virtual_offer_cap_is_applied_to_the_whole_kit_without_a_city_and_not_to_other_variants(): void
    {
        [$root, [$sku], [$other]] = $this->virtualKit();
        $this->getJson('/api/v1/products/'.$sku->slug)->assertOk()->assertJsonPath('product.price', 25840);
        $link = $this->activate($sku);
        $detail = $this->getJson('/api/v1/products/'.$sku->slug)->assertOk()->assertJsonPath('product.price', 19230)->assertJsonPath('product.private_offer_id', $link->id);
        $this->assertSame(1923000, (int) round(array_sum(array_column($detail->json('product.sellable_bundle_components'), 'total')) * 100));
        $this->getJson('/api/v1/products/'.$other->slug)->assertOk()->assertJsonPath('product.price', 25840)->assertJsonPath('product.private_offer_id', null);
        $region = ShippingLocation::factory()->create(['name' => 'Орёл', 'type' => 'locality']);
        $this->getJson('/api/v1/products/'.$sku->slug.'?region_id='.$region->id)->assertOk()->assertJsonPath('product.price', 19230);
        $this->getJson('/api/v1/products/'.$sku->slug)->assertOk()->assertJsonPath('product.price', 19230);
        $preview = $this->postJson('/api/v1/orders/one-click', ['bundle_id' => $root->id, 'primary_sku_id' => $sku->id, 'quantity' => 2])->assertOk()->assertJsonPath('subtotal', 38460);
        $this->assertSame(3846000, (int) round(array_sum(array_column($preview->json('priced_components'), 'total')) * 100));
        $this->withHeader('X-Private-Price-Context', '');
        $this->getJson('/api/v1/products/'.$sku->slug)->assertOk()->assertJsonPath('product.price', 25840);
        $this->assertSame(25840.0, (float) $sku->fresh()->price);
    }

    public function test_simple_kit_uses_exact_manager_price_even_when_ordinary_price_is_lower(): void
    {
        [$root, $part] = $this->simpleKit();
        $this->activate($root);
        $this->getJson('/api/v1/products/'.$root->slug)->assertOk()->assertJsonPath('product.price', 19230);
        $this->postJson('/api/v1/orders/one-click', ['bundle_id' => $root->id, 'quantity' => 1])->assertOk()->assertJsonPath('subtotal', 19230);
        $root->update(['bundle_price' => 18000]);
        $this->getJson('/api/v1/products/'.$root->slug)->assertOk()->assertJsonPath('product.price', 19230);
        $root->update(['bundle_price' => null, 'price' => 10000]);
        $this->getJson('/api/v1/products/'.$root->slug)->assertOk()->assertJsonPath('product.price', 19230);
        $this->assertEquals(5950, $part->fresh()->price);
        $this->withHeader('X-Private-Price-Context', '');
        $this->getJson('/api/v1/products/'.$root->slug)->assertOk()->assertJsonPath('product.price', 15950);
        $this->activate($root, 27000);
        $this->getJson('/api/v1/products/'.$root->slug)->assertOk()->assertJsonPath('product.price', 27000);
    }

    public function test_cart_stores_bundle_offer_per_line_and_reprices_after_expiry_without_leaking_to_plain_line(): void
    {
        Http::preventStrayRequests();
        [$root, [$sku, $wardrobe, $mezz]] = $this->virtualKit();
        $warehouse = Warehouse::create(['name' => 'Test warehouse', 'is_active' => true]);
        foreach ([$wardrobe, $mezz] as $part) { $warehouse->productStocks()->create(['product_id' => $part->id, 'quantity' => 20]); }
        $link = $this->activate($sku);
        $private = $this->postJson('/api/v1/cart', ['product_id' => $sku->id, 'quantity' => 2])->assertCreated()->assertJsonPath('item.price', 19230)->assertJsonPath('item.private_offer_id', $link->id);
        $this->withHeader('X-Private-Price-Context', '');
        $public = $this->postJson('/api/v1/cart', ['product_id' => $sku->id, 'quantity' => 1])->assertCreated()->assertJsonPath('item.price', 25840)->assertJsonPath('item.private_offer_id', null);
        $this->assertNotSame($private->json('item.id'), $public->json('item.id'));
        $this->getJson('/api/v1/cart')->assertOk()->assertJsonCount(2, 'items')->assertJsonPath('subtotal', 64300);
        $priced = app(CartFulfillment::class)->pricedItems(Cart::getItems(), null);
        $this->assertSame(6430000, $this->cents($priced));
        $this->assertDatabaseHas('cart_stock_reservations', ['product_id' => $wardrobe->id, 'quantity' => 3]);
        $this->assertDatabaseHas('cart_stock_reservations', ['product_id' => $mezz->id, 'quantity' => 3]);
        $link->update(['is_active' => false]);
        $this->getJson('/api/v1/cart')->assertOk()->assertJsonPath('subtotal', 77520);
        $priced = app(CartFulfillment::class)->pricedItems(Cart::getItems(), null);
        $this->assertSame(7752000, $this->cents($priced));
        $this->assertTrue(collect($priced)->contains('expired_offer', true));
        $this->assertDatabaseHas('cart_stock_reservations', ['product_id' => $wardrobe->id, 'quantity' => 3]);
    }

    public function test_component_offer_does_not_discount_a_kit_and_saved_bundle_ignores_new_header(): void
    {
        Http::preventStrayRequests();
        [$root, [$sku, $wardrobe, $mezz]] = $this->virtualKit();
        $warehouse = Warehouse::create(['name' => 'Test warehouse', 'is_active' => true]);
        foreach ([$wardrobe, $mezz] as $part) { $warehouse->productStocks()->create(['product_id' => $part->id, 'quantity' => 20]); }
        $this->activate($sku);
        $this->postJson('/api/v1/cart', ['product_id' => $sku->id, 'quantity' => 1])->assertCreated()->assertJsonPath('item.price', 19230);
        $this->activate($wardrobe, 10000);
        $this->getJson('/api/v1/products/'.$wardrobe->slug)->assertOk()->assertJsonPath('product.price', 10000);
        $this->getJson('/api/v1/products/'.$sku->slug)->assertOk()->assertJsonPath('product.price', 25840);
        $this->postJson('/api/v1/orders/one-click', ['bundle_id' => $root->id, 'primary_sku_id' => $sku->id, 'quantity' => 1])->assertOk()->assertJsonPath('subtotal', 25840);
        $this->postJson('/api/v1/cart', ['product_id' => $wardrobe->id, 'quantity' => 1])->assertCreated()->assertJsonPath('item.price', 10000);
        $this->getJson('/api/v1/cart')->assertOk()->assertJsonPath('subtotal', 29230);
        $this->assertSame(2923000, $this->cents(app(CartFulfillment::class)->pricedItems(Cart::getItems(), null)));
        $this->assertDatabaseHas('cart_stock_reservations', ['product_id' => $wardrobe->id, 'quantity' => 2]);
    }

    public function test_direct_bundle_order_allocations_delivery_payment_amount_1c_and_receipt_snapshot_are_exact(): void
    {
        Queue::fake();
        Http::preventStrayRequests();
        Http::fake(fn ($request) => Http::response([
            'target' => str_ends_with($request->url(), '/region57') ? ['kind' => 'region', 'externalId' => 'region57', 'name' => 'Орловская область']
                : ['kind' => 'building', 'externalId' => 'house', 'name' => '1'],
            'path' => [['kind' => 'region', 'externalId' => 'region57', 'name' => 'Орловская область'], ['kind' => 'locality', 'externalId' => 'orel', 'name' => 'Орёл']],
            'label' => 'Тестовый адрес',
        ]));
        [$root, [$sku, $wardrobe, $mezz]] = $this->virtualKit();
        $warehouse = Warehouse::create(['name' => 'Test warehouse', 'is_active' => true]);
        foreach ([$wardrobe, $mezz] as $part) { $warehouse->productStocks()->create(['product_id' => $part->id, 'quantity' => 20]); }
        $warehouse->deliveryProfiles()->create(['name' => 'Test delivery', 'coverage_type' => 'locations', 'directory_territories' => [['region_id' => 'region57']], 'base_price' => 3100, 'service_tariffs' => []]);
        PaymentMethod::create(['name' => 'Тестовая оплата', 'code' => 'cash', 'gateway' => 'manual', 'is_active' => true, 'is_enabled' => true]);
        $link = $this->activate($sku, 16130);
        $preview = $this->postJson('/api/v1/orders/one-click', ['bundle_id' => $root->id, 'primary_sku_id' => $sku->id, 'quantity' => 1])->assertOk()->assertJsonPath('subtotal', 16130);
        $body = ['bundle_id' => $root->id, 'primary_sku_id' => $sku->id, 'bundle_quantity' => 1, 'items' => $preview->json('items'),
            'directory_external_id' => 'house', 'delivery_type' => 'delivery', 'warehouse_id' => $warehouse->id,
            'payment_method' => 'cash', 'expected_subtotal' => 16130,
            'contact_name' => 'Тест', 'contact_phone' => '+79001234567', 'contact_email' => 'test@example.test', 'accept_offer' => true, 'accept_personal_data' => true];
        $quote = $this->postJson('/api/v1/shipping/quote', $body)->assertOk()->assertJsonPath('subtotal', 16130);
        $this->assertSame(1613000, (int) round(array_sum(array_column($quote->json('priced_components'), 'total')) * 100));
        $created = $this->postJson('/api/v1/orders', $body)->assertCreated();
        $order = Order::findOrFail($created->json('order.id'));
        $this->assertEquals(16130, $order->subtotal);
        $this->assertEquals(3100, $order->delivery_cost);
        $this->assertEquals(19230, $order->total);
        $this->assertEquals(19230, $order->getAmount());
        $this->assertEquals(16130, $order->items->sum('total'));
        $this->assertSame(1613000, $this->cents($order->items->toArray()));
        $this->assertEqualsCanonicalizing([$wardrobe->id, $mezz->id], $order->items->pluck('product_id')->all());
        $payload = app(BuildOrderSyncPayloadAction::class)->execute($order);
        $this->assertSame(1613000, $this->cents($payload['products'], 'promoPrice'));
        $this->assertEquals(3100, $payload['deliveryCost']);
        $this->assertEquals(19230, $payload['total']);
        $receipt = app(ReceiptPayload::class)->snapshot($order);
        $this->assertSame(1923000, array_sum(array_column($receipt['lines'], 'total')));
        $this->assertSame(310000, $receipt['lines']['delivery']['total']);
        $this->assertSame(1613000, array_sum(array_column(array_filter($receipt['lines'], fn ($line) => $line['type'] === 1), 'total')));
        foreach ([$wardrobe, $mezz] as $part) { $this->assertEquals(1, $warehouse->productStocks()->where('product_id', $part->id)->first()->reserved_quantity); }
        $this->assertSame([$link->id], $order->items->map(fn ($item) => $item->pricing_snapshot['private_offer_id'])->unique()->values()->all());
        foreach ($order->items as $item) {
            $snapshot = $item->pricing_snapshot;
            $this->assertEquals(16130, $snapshot['private_offer_price']);
            $this->assertTrue($snapshot['private_offer_applied']);
            $this->assertEquals(1, $snapshot['private_offer_quantity']);
            $this->assertEquals($item->price, $snapshot['price']);
            $this->assertEquals(1, $snapshot['bundle_pricing']['bundle_quantity']);
            $this->assertEquals(25840, $snapshot['bundle_pricing']['ordinary_price_per_bundle']);
        }
        $this->assertSame(['private_exact'], $order->items->map(fn ($item) => $item->pricing_snapshot['bundle_pricing']['mode'])->unique()->values()->all());
        // Expiry must not silently submit today's catalogue price under yesterday's offer.
        $this->travel(2)->days();
        $this->postJson('/api/v1/orders', $body)->assertConflict()->assertJsonPath('subtotal', 25840);
        unset($body['expected_subtotal']);
        $this->postJson('/api/v1/orders', $body)->assertConflict()->assertJsonPath('code', 'price_changed');
        $this->assertEquals(16130, $order->fresh()->subtotal);
        $this->assertEquals(19230, $order->fresh()->total);
    }

    public function test_two_odd_kopeck_kits_preserve_split_order_lines_1c_and_receipt_amount(): void
    {
        Queue::fake();
        Http::preventStrayRequests();
        Http::fake(fn ($request) => Http::response([
            'target' => str_ends_with($request->url(), '/region57') ? ['kind' => 'region', 'externalId' => 'region57', 'name' => 'Орловская область']
                : ['kind' => 'building', 'externalId' => 'house', 'name' => '1'],
            'path' => [['kind' => 'region', 'externalId' => 'region57', 'name' => 'Орловская область'], ['kind' => 'locality', 'externalId' => 'orel', 'name' => 'Орёл']],
            'label' => 'Тестовый адрес',
        ]));
        [$root, [$sku, $wardrobe, $mezz]] = $this->virtualKit();
        $warehouse = Warehouse::create(['name' => 'Test warehouse', 'is_active' => true]);
        foreach ([$wardrobe, $mezz] as $part) { $warehouse->productStocks()->create(['product_id' => $part->id, 'quantity' => 20]); }
        $warehouse->deliveryProfiles()->create(['name' => 'Test delivery', 'coverage_type' => 'locations', 'directory_territories' => [['region_id' => 'region57']], 'base_price' => 3100, 'service_tariffs' => []]);
        PaymentMethod::create(['name' => 'Тестовая оплата', 'code' => 'cash', 'gateway' => 'manual', 'is_active' => true, 'is_enabled' => true]);
        $this->activate($sku, 19230.01);
        $preview = $this->postJson('/api/v1/orders/one-click', ['bundle_id' => $root->id, 'primary_sku_id' => $sku->id, 'quantity' => 2])->assertOk()->assertJsonPath('subtotal', 38460.02);
        $body = ['bundle_id' => $root->id, 'primary_sku_id' => $sku->id, 'bundle_quantity' => 2, 'items' => $preview->json('items'),
            'directory_external_id' => 'house', 'delivery_type' => 'delivery', 'warehouse_id' => $warehouse->id,
            'payment_method' => 'cash', 'expected_subtotal' => 38460.02,
            'contact_name' => 'Тест', 'contact_phone' => '+79001234567', 'contact_email' => 'test@example.test', 'accept_offer' => true, 'accept_personal_data' => true];
        $quote = $this->postJson('/api/v1/shipping/quote', $body)->assertOk()->assertJsonPath('subtotal', 38460.02);
        $this->assertSame(3846002, (int) round(array_sum(array_column($quote->json('priced_components'), 'total')) * 100));
        foreach ($quote->json('priced_components') as $component) { $this->assertCount(2, $component['price_allocations']); }
        $created = $this->postJson('/api/v1/orders', $body)->assertCreated();
        $order = Order::findOrFail($created->json('order.id'));
        $this->assertCount(4, $order->items, 'Both component allocations need two distinct unit prices.');
        foreach ([$wardrobe, $mezz] as $part) {
            $lines = $order->items->where('product_id', $part->id);
            $this->assertSame(2, $lines->sum('quantity'));
            $prices = $lines->pluck('price')->map(fn ($price) => (int) round($price * 100))->sort()->values();
            $this->assertSame(1, $prices[1] - $prices[0]);
            $this->assertEquals(2, $warehouse->productStocks()->where('product_id', $part->id)->first()->reserved_quantity);
        }
        $this->assertSame(3846002, $this->cents($order->items->toArray()));
        $this->assertSame(4156002, (int) round($order->getAmount() * 100));
        $payload = app(BuildOrderSyncPayloadAction::class)->execute($order);
        $this->assertSame(3846002, $this->cents($payload['products'], 'promoPrice'));
        $this->assertSame(4156002, (int) round($payload['total'] * 100));
        $receipt = app(ReceiptPayload::class)->snapshot($order);
        $this->assertSame(4156002, array_sum(array_column($receipt['lines'], 'total')));
        $this->assertSame(310000, $receipt['lines']['delivery']['total']);
    }

}
