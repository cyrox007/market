<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\OrderController;
use App\Http\Middleware\CheckoutIdempotency;
use App\Models\Inventory\Warehouse;
use App\Models\Order\Order;
use App\Models\Payment\PaymentMethod;
use App\Models\Product\Product;
use App\Models\Shipping\ShippingLocation;
use App\Models\TelegramDialogue;
use App\Services\Order\CheckoutPriceIdentity;
use App\Services\Product\CartFulfillment;
use App\Services\Shipping\WarehouseCoverage;
use App\Services\Shipping\WarehouseDeliveryQuote;
use App\Services\Shipping\WarehousePickup;
use App\Services\Telegram\TelegramFulfillmentIdentity;
use App\Services\Telegram\TelegramLegalTerms;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;
use Vanilo\Cart\Models\CartProxy;

final class TelegramSharedCheckoutTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests(); Queue::fake(); Mail::fake();
        Event::fake([\App\Events\OrderCreated::class]);
        config(['telegram.checkout_enabled' => true, 'telegram.legal_version' => 'synthetic-legal-v1', 'app.frontend_url' => 'https://catalog.example.test', 'address_directory.base_url' => 'https://address.example.test']);
    }

    private function fixture(): array
    {
        $region = ShippingLocation::factory()->create(['type' => 'region', 'code' => '12345', 'is_active' => true]);
        $sku = Product::factory()->create(['name' => 'Synthetic checkout item', 'price' => 1000, 'stock' => 0]);
        $warehouse = Warehouse::create(['name' => 'Synthetic checkout warehouse', 'source_type' => 'physical', 'stock_mode' => 'quantity', 'is_active' => true,
            'address' => 'Synthetic pickup', 'latitude' => 52.6, 'longitude' => 39.6, 'pickup_enabled' => true,
            'address_snapshot' => ['target' => ['kind' => 'building', 'externalId' => 'pickup', 'name' => '1'], 'path' => [['kind' => 'region', 'externalId' => '12345']], 'label' => 'Synthetic pickup'],
            'processing_days_min' => 1, 'processing_days_max' => 2]);
        $warehouse->productStocks()->create(['product_id' => $sku->id, 'quantity' => 6]);
        Http::fake([
            'https://address.example.test/api/v2/address/hierarchy/12345' => Http::response(['target' => ['kind' => 'region', 'externalId' => '12345', 'name' => 'Synthetic region', 'kladrCode' => '12345'], 'path' => [], 'label' => 'Synthetic region']),
            'https://address.example.test/api/v2/address/hierarchy/house' => Http::response(['target' => ['kind' => 'building', 'externalId' => 'house', 'source' => 'gar', 'name' => '10', 'latitude' => 52.6, 'longitude' => 39.6, 'coordinatePrecision' => 'building'], 'path' => [['kind' => 'region', 'externalId' => '12345', 'name' => 'Synthetic region'], ['kind' => 'locality', 'externalId' => 'locality', 'name' => 'Synthetic locality'], ['kind' => 'street', 'externalId' => 'street', 'name' => 'Synthetic street']], 'label' => 'Synthetic address, 10']),
        ]);
        $warehouse->deliveryProfiles()->create(['name' => 'Synthetic delivery', 'coverage_type' => 'locations', 'directory_territories' => [['region_id' => '12345']], 'base_price' => 50, 'service_tariffs' => [], 'delivery_days_min' => 1, 'delivery_days_max' => 3]);
        $cash = PaymentMethod::where('code', 'cash')->first() ?? new PaymentMethod(['code' => 'cash']);
        $cash->fill(['name' => 'Synthetic cash', 'gateway' => 'manual', 'is_active' => true, 'is_enabled' => true, 'is_coming_soon' => false])->save();
        $dialogue = TelegramDialogue::create(['bot_id' => 123456, 'profile' => 'test', 'chat_id' => 234567, 'revision' => 1, 'last_update_id' => 1, 'stage' => 'confirm', 'region_id' => $region->id]);
        DB::transaction(fn () => app(\App\Services\Telegram\TelegramCart::class)->add($dialogue, $sku->id, '1000.00'));
        return [$dialogue->fresh(), CartProxy::findOrFail($dialogue->cart_id), $region, $sku, $warehouse, $cash];
    }

    private function withRequest(TelegramDialogue $dialogue, array $input, callable $call, string $key = 'synthetic-checkout-key-0001'): mixed
    {
        $original = app('request');
        $request = Request::create('/internal/telegram/checkout', 'POST', $input, [], [], ['HTTP_IDEMPOTENCY_KEY' => $key]);
        $request->setUserResolver(fn () => null);
        $request->attributes->set('pricing_customer', null);
        $request->attributes->set('cart_reservation_owner', $dialogue->reservation_owner);
        $request->attributes->set('private_offer_line_hashes', []);
        $request->attributes->set('warehouse_destination', app(WarehouseCoverage::class)->destination(ShippingLocation::findOrFail($dialogue->region_id)));
        app()->instance('request', $request);
        try { return $call($request); }
        finally { app()->instance('request', $original); }
    }

    private function confirmation(TelegramDialogue $dialogue, $cart, $region, $warehouse, string $type = 'delivery'): array
    {
        $selection = ['contact_name' => 'Synthetic Guest', 'contact_phone' => '+79001234567', 'contact_email' => 'guest@example.test', 'accept_offer' => true, 'accept_personal_data' => true,
            'region_id' => $region->id, 'payment_method' => 'cash', 'delivery_type' => $type, 'warehouse_id' => $warehouse->id];
        if ($type === 'pickup') { $selection['pickup_directory_external_id'] = 'house'; }
        else { $selection['directory_external_id'] = 'house'; $selection['delivery_details'] = ['apartment' => '2']; }
        return $this->withRequest($dialogue, $selection, function () use ($cart, $region, $warehouse, $selection, $type): array {
            $lines = app(CartFulfillment::class)->expand($cart->items()->get());
            $priced = app(CartFulfillment::class)->pricedItems($lines, $region);
            $identity = app(CheckoutPriceIdentity::class);
            $sub = $identity->subtotal($priced);
            $quoteSvc = app(WarehouseDeliveryQuote::class);
            if ($type === 'pickup') {
                $picker = app(WarehousePickup::class);
                $selected = $picker->select($warehouse->id, null, $quoteSvc->cartLines($lines), $picker->customerPoint('house'));
            } else {
                $quote = $quoteSvc->calculate('house', $quoteSvc->cartLines($lines), $region, $selection + ['_cart_subtotal' => $sub,
                    'allow_multi_warehouse' => false, 'allow_component_backorder' => false, '_priced_unit_prices' => app(\App\Services\Product\BundlePricing::class)->unitPrices($priced)]);
                self::assertTrue($quote['available']);
                $selected = $quote['selected'];
                $selected['address_directory'] = app(\App\Services\Address\FulfillmentAddress::class)->snapshot($quote['address']['address_snapshot'], $selection['delivery_details']);
            }
            return $selection + ['expected_subtotal' => $sub, 'expected_pricing_signature' => $identity->signature($priced),
                'expected_fulfillment_cost' => round($selected['delivery_cost'] + $selected['assembly_cost'] + ($selected['additional_services_cost'] ?? 0), 2),
                'expected_fulfillment_signature' => TelegramFulfillmentIdentity::signature($selected, $selection)];
        });
    }

    private function consents(): array
    {
        return app(TelegramLegalTerms::class)->current() + ['offer' => true, 'personal_data' => true, 'personal_data_accepted_at' => now()->toIso8601String(), 'accepted_at' => now()->toIso8601String()];
    }

    private function submit($dialogue, $cart, array $input, ?array $consents = null, string $key = 'synthetic-checkout-key-0001')
    {
        return $this->withRequest($dialogue, $input, fn ($request) => DB::transaction(fn () => app(CheckoutIdempotency::class)->handleTelegram($request,
            fn ($r) => app(OrderController::class)->storeForTelegram($r, $dialogue, $cart, $consents ?? $this->consents(), $input['expected_fulfillment_signature']))), $key);
    }

    public function test_shared_delivery_order_has_immutable_source_and_consents_and_safe_idempotent_replay(): void
    {
        [$dialogue, $cart, $region, $sku, $warehouse] = $this->fixture();
        $input = $this->confirmation($dialogue, $cart, $region, $warehouse);
        $consents = $this->consents();
        $before = Order::count();
        $response = $this->submit($dialogue, $cart, $input, $consents);
        self::assertSame(201, $response->getStatusCode(), $response->getContent());
        $data = $response->getData(true);
        self::assertSame(['order', 'message'], array_keys($data));
        self::assertSame(['id', 'number'], array_keys($data['order']));
        $order = Order::findOrFail($data['order']['id']);
        self::assertSame('telegram', $order->source);
        self::assertTrue($order->guest_checkout);
        self::assertNull($order->user_id);
        self::assertNull($order->guest_token_hash);
        self::assertEquals(1000, $order->subtotal);
        self::assertEquals(50, $order->delivery_cost);
        self::assertEquals(1050, $order->total);
        self::assertSame('cash', $order->payment_method);
        self::assertEquals($consents, $order->checkout_snapshot['consents']);
        self::assertSame('telegram', $order->checkout_snapshot['source']);
        self::assertSame(1, $order->items()->count());
        self::assertSame(0, $cart->items()->count());
        self::assertEquals(1, $warehouse->productStocks()->where('product_id', $sku->id)->first()->reserved_quantity);
        self::assertSame(0, DB::table('cart_stock_reservations')->where('owner_hash', $dialogue->reservation_owner)->count());
        self::assertSame($before + 1, Order::count());
        $attempt = DB::table('checkout_attempts')->where('order_id', $order->id)->sole();
        self::assertSame($data, json_decode(Crypt::decryptString($attempt->response), true));
        $replay = $this->submit($dialogue, $cart, $input, $consents);
        self::assertSame(201, $replay->getStatusCode());
        self::assertSame('true', $replay->headers->get('Idempotency-Replayed'));
        self::assertSame($data, $replay->getData(true));
        self::assertSame($before + 1, Order::count());
        $changed = $input; $changed['contact_email'] = 'different@example.test';
        self::assertSame(409, $this->submit($dialogue, $cart, $changed, $consents)->getStatusCode());
        foreach (['source' => 'web', 'checkout_snapshot' => ['consents' => ['version' => 'changed']]] as $field => $value) {
            try {
                $order->fresh()->forceFill([$field => $value])->save(); self::fail('Order evidence must be immutable.');
            } catch (\Illuminate\Validation\ValidationException) { self::assertTrue(true); }
        }
        self::assertSame('telegram', $order->fresh()->source);
        self::assertSame(1, DB::table('customer_notification_events')->where('order_id', $order->id)->where('type', 'order.created')->count());
        self::assertSame(1, DB::table('staff_notification_events')->where('event_key', 'order.created:'.$order->id)->count());
        Mail::assertNothingSent();
        self::assertDatabaseCount('payments', 0);
    }

    public function test_pickup_validation_cash_legal_and_fulfillment_identity_reject_before_order(): void
    {
        [$dialogue, $cart, $region, $sku, $warehouse, $cash] = $this->fixture();
        $input = $this->confirmation($dialogue, $cart, $region, $warehouse, 'pickup');
        $before = Order::count();
        $wrong = $input; $wrong['expected_fulfillment_signature'] = str_repeat('a', 64);
        self::assertSame(409, $this->submit($dialogue, $cart, $wrong)->getStatusCode());
        $wrong = $input; unset($wrong['expected_pricing_signature']);
        self::assertSame(422, $this->submit($dialogue, $cart, $wrong)->getStatusCode());
        $wrong = $input; $wrong['payment_method'] = 'online';
        self::assertSame(422, $this->submit($dialogue, $cart, $wrong)->getStatusCode());
        $wrongConsent = $this->consents(); $wrongConsent['version'] = 'old';
        self::assertSame(409, $this->submit($dialogue, $cart, $input, $wrongConsent)->getStatusCode());
        $cash->update(['is_active' => false]);
        self::assertGreaterThanOrEqual(400, $this->submit($dialogue, $cart, $input)->getStatusCode());
        self::assertSame($before, Order::count());
        self::assertSame(1, $cart->items()->count());
        $cash->update(['is_active' => true]);
        $otherMethod = PaymentMethod::create(['code' => 'synthetic-alternative', 'name' => 'Alternative', 'gateway' => 'manual', 'is_active' => true, 'is_enabled' => true]);
        $region->paymentMethods()->attach($otherMethod->id, ['is_active' => true]);
        self::assertGreaterThanOrEqual(400, $this->submit($dialogue, $cart, $input)->getStatusCode());
        self::assertSame($before, Order::count());
        $region->paymentMethods()->detach($otherMethod->id);
        $foreign = CartProxy::create(['user_id' => null]);
        self::assertSame(422, $this->submit($dialogue, $foreign, $input)->getStatusCode());
        self::assertSame($before, Order::count());
        $response = $this->submit($dialogue, $cart, $input);
        self::assertSame(201, $response->getStatusCode(), $response->getContent());
        $order = Order::findOrFail($response->getData(true)['order']['id']);
        self::assertSame('pickup', $order->delivery_type);
        self::assertEquals(1000, $order->total);
        self::assertEquals(0, $order->delivery_cost);
    }

    public function test_ordinary_web_checkout_and_replay_keep_original_contract_and_ignore_source_input(): void
    {
        [$dialogue, $cart, $region, $sku, $warehouse] = $this->fixture();
        $input = ['contact_name' => 'Synthetic web guest', 'contact_phone' => '+79001234567', 'contact_email' => 'web@example.test', 'accept_offer' => true, 'accept_personal_data' => true,
            'region_id' => $region->id, 'payment_method' => 'cash', 'delivery_type' => 'pickup', 'warehouse_id' => $warehouse->id, 'pickup_directory_external_id' => 'house',
            'items' => [['product_id' => $sku->id, 'quantity' => 1]], 'source' => 'telegram'];
        $headers = ['Idempotency-Key' => 'synthetic-web-ordinary-checkout-1'];
        $response = $this->postJson('/api/v1/orders', $input, $headers)->assertCreated();
        self::assertIsString($response->json('guest_order_token'));
        $order = Order::findOrFail($response->json('order.id'));
        self::assertSame('web', $order->source);
        self::assertArrayNotHasKey('consents', $order->checkout_snapshot);
        self::assertNotNull($order->guest_token_hash);
        $this->postJson('/api/v1/orders', $input, $headers)->assertCreated()->assertHeader('Idempotency-Replayed', 'true')->assertJsonPath('order.id', $order->id);
        self::assertSame(1, $cart->items()->count());
    }

    public function test_fulfillment_identity_ignores_inventory_count_and_date_clock_not_selected_service_or_allocation(): void
    {
        $selected = ['warehouse_id' => 1, 'profile_id' => 2, 'profile_fingerprint' => 'revision-1', 'delivery_cost' => 50,
            'items' => [['product_id' => 5, 'quantity' => 1, 'available_quantity' => 10]], 'additional_services' => [['id' => 3, 'price' => 20]],
            'delivery' => ['date_min' => '2026-12-26'], 'address_directory' => ['external_id' => 'house', 'details' => ['room' => '1']]];
        $identity = TelegramFulfillmentIdentity::signature($selected, ['region_id' => 1]);
        $changed = $selected; $changed['items'][0]['available_quantity'] = 7; $changed['delivery']['date_min'] = '2026-12-27';
        self::assertSame($identity, TelegramFulfillmentIdentity::signature($changed, ['region_id' => '1']));
        foreach (['profile_fingerprint' => 'revision-2', 'warehouse_id' => 2, 'items' => [['product_id' => 6, 'quantity' => 1]], 'additional_services' => [['id' => 4, 'price' => 20]], 'address_directory' => ['external_id' => 'house', 'details' => ['room' => '2']]] as $field => $value) {
            self::assertNotSame($identity, TelegramFulfillmentIdentity::signature(array_replace($selected, [$field => $value]), ['region_id' => 1]));
        }
        self::assertNotSame($identity, TelegramFulfillmentIdentity::signature($selected, ['region_id' => 2]));
    }
}
