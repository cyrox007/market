<?php

namespace Tests\Feature\Shipping;

use App\Models\Inventory\PhysicalSite;
use App\Models\Inventory\Warehouse;
use App\Models\Order\Order;
use App\Models\Page\Store;
use App\Models\Payment\PaymentMethod;
use App\Models\Product\Product;
use App\Models\Settings\ProductStockSettings;
use App\Models\Shipping\ShippingLocation;
use App\Services\Inventory\WarehouseStockResolver;
use App\Services\Shipping\WarehouseOrderStock;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class WarehouseOnlyFulfillmentTest extends TestCase
{
    private Product $sku;
    private Warehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(function ($request) {
            $id = rawurldecode(basename(parse_url($request->url(), PHP_URL_PATH)));
            $latitude = ['house' => 52.6, 'near' => 54.9, 'far' => 55.4][$id] ?? null;

            return Http::response([
                'target' => ['kind' => 'building', 'source' => 'gar', 'externalId' => $id, 'name' => '10',
                    ...($latitude ? ['latitude' => $latitude, 'longitude' => 39.6, 'coordinatePrecision' => 'building'] : [])],
                'path' => [['kind' => 'region', 'externalId' => 'region48', 'name' => 'Липецкая область'], ['kind' => 'locality', 'externalId' => 'city48', 'name' => 'Липецк']],
                'label' => 'Липецк, д. 10',
            ]);
        });
        $this->sku = Product::factory()->create(['price' => 1000, 'stock' => 999, 'backorder' => false]);
        $this->warehouse = Warehouse::create(['address_snapshot' => ['path' => [['kind' => 'region', 'externalId' => 'region48']]], 'name' => 'Warehouse', 'address' => 'Confirmed address', 'latitude' => 52.6, 'longitude' => 39.6, 'source_type' => 'physical', 'stock_mode' => 'quantity', 'is_active' => true, 'pickup_enabled' => true]);
        $this->warehouse->productStocks()->create(['product_id' => $this->sku->id, 'quantity' => 5]);
        $this->warehouse->deliveryProfiles()->create(['name' => 'Radius', 'coverage_type' => 'radius', 'radius_km' => 10, 'base_price' => 500, 'service_tariffs' => []]);
        PaymentMethod::create(['name' => 'Cash', 'code' => 'cash', 'gateway' => 'manual', 'is_active' => true, 'is_enabled' => true]);
    }

    private function items(int $quantity = 2): array
    {
        return [['product_id' => $this->sku->id, 'quantity' => $quantity]];
    }

    private function orderData(): array
    {
        return ['contact_name' => 'Test', 'contact_phone' => '+79001234567', 'contact_email' => 'test@example.test', 'payment_method' => 'cash',
            'delivery_type' => 'pickup', 'pickup_directory_external_id' => 'house', 'warehouse_id' => $this->warehouse->id, 'items' => $this->items(), 'accept_offer' => true, 'accept_personal_data' => true];
    }

    public function test_order_stock_fence_prevents_stale_snapshot_before_and_after_consumption(): void
    {
        $this->warehouse->update(['external_id' => 'WH-FENCE']);
        $this->sku->update(['external_id' => 'SKU-FENCE']);
        $service = app(WarehouseOrderStock::class);
        $sync = app(\App\Actions\Inventory\Sync\ApplyOneCStockSnapshotAction::class);
        $stock = fn () => $this->warehouse->productStocks()->where('product_id', $this->sku->id)->firstOrFail();
        $quote = app(\App\Services\Shipping\WarehousePickup::class)->select($this->warehouse->id, null, $this->items(5), ['latitude' => 52.6, 'longitude' => 39.6]);
        $order = Order::factory()->create(['fulfillment_snapshot' => $quote, 'cooling_until' => now()->addHour(), 'status' => 'manager_processing']);
        \Illuminate\Support\Facades\DB::transaction(fn () => $service->reserve($order));
        $this->assertEquals(5, $stock()->quantity);
        $this->assertEquals(5, $stock()->reserved_quantity);
        $this->assertSame(1, $sync->execute($this->sku, [['stockId'=>'WH-FENCE','count'=>0]], 'SKU-FENCE')['blocked_stock_rows']);
        $this->assertEquals(5, $stock()->quantity);
        $order->update(['exported_to_1c' => true, 'integration_sent_at' => now()]);
        $service->consume($order);
        $this->assertEquals(0, $stock()->quantity);
        $this->assertEquals(0, $stock()->reserved_quantity);
        $this->assertSame(1, $sync->execute($this->sku, [['stockId'=>'WH-FENCE','count'=>5]], 'SKU-FENCE')['blocked_stock_rows']);
        $this->assertSame(1, $sync->execute($this->sku, [['stockId'=>'WH-FENCE','count'=>5]])['blocked_stock_rows']);
        $this->assertEquals(0, $stock()->quantity);
        $this->assertDatabaseHas('onec_order_stock_fences', ['order_id'=>$order->id,'warehouse_id'=>$this->warehouse->id,'product_id'=>$this->sku->id,'movement_state'=>'consumed','confirmed_at'=>null]);
    }

    public function test_direct_decrement_and_cancellation_remain_fenced_but_other_source_refreshes(): void
    {
        $this->warehouse->update(['external_id' => 'WH-FENCE']);
        $this->sku->update(['external_id' => 'SKU-FENCE']);
        $other = Warehouse::create(['external_id'=>'WH-OTHER','name'=>'Other','source_type'=>'physical','stock_mode'=>'quantity']);
        $other->productStocks()->create(['product_id'=>$this->sku->id,'quantity'=>2]);
        $quote = app(\App\Services\Shipping\WarehousePickup::class)->select($this->warehouse->id, null, $this->items(5), ['latitude'=>52.6,'longitude'=>39.6]);
        $order = Order::factory()->create(['fulfillment_snapshot'=>$quote, 'cooling_until'=>null]);
        $service = app(WarehouseOrderStock::class);
        \Illuminate\Support\Facades\DB::transaction(fn () => $service->reserve($order));
        $stock = fn () => $this->warehouse->productStocks()->where('product_id',$this->sku->id)->firstOrFail();
        $this->assertEquals(0, $stock()->quantity);
        $this->assertEquals(0, $stock()->reserved_quantity);
        $sync = app(\App\Actions\Inventory\Sync\ApplyOneCStockSnapshotAction::class);
        $this->assertSame(1,$sync->execute($this->sku,[['stockId'=>'WH-FENCE','count'=>5],['stockId'=>'WH-OTHER','count'=>7]],'SKU-FENCE')['blocked_stock_rows']);
        $this->assertEquals(0,$stock()->quantity);
        $this->assertEquals(7,$other->productStocks()->first()->quantity);
        $service->release($order);
        $this->assertEquals(5,$stock()->quantity);
        $sync->execute($this->sku,[['stockId'=>'WH-OTHER','count'=>7]]);
        $this->assertEquals(5,$stock()->quantity);
        $this->assertDatabaseHas('onec_order_stock_fences',['order_id'=>$order->id,'movement_state'=>'released','confirmed_at'=>null]);
        config(['catalog_import.config.svetofor_1c.stock_auto_enabled'=>false,'catalog_import.config.svetofor_1c.legacy_catalog_sync_enabled'=>false]);
        $order->update(['status'=>'cancelled']);
        $this->artisan('inventory:confirm-1c-order-stock',['warehouse'=>$this->warehouse->id,'product'=>$this->sku->id,'--quantity'=>'5','--reference'=>'synthetic reconciliation'])
            ->expectsConfirmation('Confirm all local terminal movements for this exact source and SKU are included in the observed 1C stock, and all prior stock requests are drained?', 'yes')->assertSuccessful();
        $this->assertSame(0,$sync->execute($this->sku,[['stockId'=>'WH-FENCE','count'=>8]],'SKU-FENCE')['blocked_stock_rows']);
        $this->assertEquals(8,$stock()->quantity);
    }

    public function test_all_legacy_shipping_routes_are_absent(): void
    {
        $uris = collect(Route::getRoutes())->map->uri();
        foreach (['regions', 'regions/tree', 'regions/detect', 'shipping/locations', 'shipping/locations/tree', 'shipping/locations/{locationId}',
            'shipping/calculate', 'shipping/carriers', 'shipping/shipping-methods', 'shipping/shipping-methods/calculate', 'shipping/delivery-handling-types', 'shipping/additional-services'] as $uri) {
            $this->assertNotContains('api/v1/'.$uri, $uris);
        }
        $this->assertContains('api/v1/shipping/quote', $uris);
        $this->assertContains('api/v1/shipping/pickup-options', $uris);
    }

    public function test_legacy_admin_resources_have_no_pages_or_access(): void
    {
        foreach ([\App\Filament\Resources\Shipping\ShippingLocations\ShippingLocationResource::class,
            \App\Filament\Resources\Shipping\Carriers\CarrierResource::class,
            \App\Filament\Resources\RegionShippingMethods\RegionShippingMethodResource::class] as $resource) {
            $this->assertSame([], $resource::getPages());
            $this->assertFalse($resource::canAccess());
        }
    }

    public function test_pickup_options_do_not_require_a_delivery_address(): void
    {
        $this->postJson('/api/v1/shipping/pickup-options', ['directory_external_id' => 'house', 'items' => $this->items()])->assertOk()
            ->assertJsonPath('pickup.0.warehouse_id', $this->warehouse->id)->assertJsonPath('pickup.0.items.0.available_quantity', 5);
        $this->postJson('/api/v1/shipping/pickup-options', ['directory_external_id' => 'house', 'items' => $this->items(6)])->assertOk()->assertJsonCount(0, 'pickup');
    }

    public function test_pickup_requires_a_point_within_radius_and_lists_nearest_points(): void
    {
        $this->postJson('/api/v1/shipping/pickup-options', ['directory_external_id' => 'far', 'items' => $this->items()])->assertOk()->assertJsonCount(0, 'pickup');
        $this->postJson('/api/v1/orders', [...$this->orderData(), 'pickup_directory_external_id' => 'far'])
            ->assertUnprocessable()->assertJsonValidationErrors('warehouse_id');
        $this->postJson('/api/v1/shipping/pickup-options', ['directory_external_id' => 'unknown', 'items' => $this->items()])->assertOk()->assertJsonCount(0, 'pickup');

        $near = Warehouse::create(['name' => 'Near', 'address' => 'Near address', 'latitude' => 55.0, 'longitude' => 39.6,
            'source_type' => 'physical', 'stock_mode' => 'quantity', 'is_active' => true, 'pickup_enabled' => true]);
        $near->productStocks()->create(['product_id' => $this->sku->id, 'quantity' => 5]);
        $this->postJson('/api/v1/shipping/pickup-options', ['directory_external_id' => 'near', 'items' => $this->items()])->assertOk()
            ->assertJsonCount(2, 'pickup')->assertJsonPath('pickup.0.warehouse_id', $near->id)->assertJsonPath('pickup.1.warehouse_id', $this->warehouse->id);
        $this->postJson('/api/v1/orders', [...$this->orderData(), 'pickup_directory_external_id' => 'near'])->assertCreated();

        config(['shipping.pickup.limit' => 1]);
        $this->postJson('/api/v1/shipping/pickup-options', ['directory_external_id' => 'near', 'items' => $this->items()])->assertOk()
            ->assertJsonCount(1, 'pickup')->assertJsonPath('pickup.0.warehouse_id', $near->id);
    }

    public function test_pickup_order_reserves_exact_stock_and_release_is_idempotent(): void
    {
        $this->postJson('/api/v1/orders', $this->orderData())->assertCreated();
        $order = Order::latest('id')->firstOrFail();
        $this->assertSame(2000.0, (float) $order->total);
        $this->assertSame(1, $order->items()->count());
        $this->assertSame('reserved', $order->fulfillment_snapshot['stock_state']);
        $this->assertSame(5.0, (float) $this->warehouse->productStocks()->first()->quantity);
        $this->assertSame(2.0, (float) $this->warehouse->productStocks()->first()->reserved_quantity);
        app(WarehouseOrderStock::class)->release($order);
        app(WarehouseOrderStock::class)->release($order);
        $this->assertSame(5.0, (float) $this->warehouse->productStocks()->first()->quantity);
    }

    public function test_cross_warehouse_pickup_reserves_actual_source_and_keeps_destination(): void
    {
        Http::preventStrayRequests();
        $destination = Warehouse::create(['name' => 'Тула', 'address' => 'Тула, склад', 'latitude' => 54.9, 'longitude' => 39.6,
            'source_type' => 'physical', 'stock_mode' => 'quantity', 'is_active' => true, 'pickup_enabled' => true]);
        $quote = $this->postJson('/api/v1/shipping/pickup-options', ['directory_external_id' => 'near', 'items' => $this->items()])->assertOk()
            ->assertJsonPath('pickup.0.warehouse_id', $destination->id)
            ->assertJsonPath('pickup.0.requires_source_confirmation', true)
            ->assertJsonPath('pickup.0.ready.requires_confirmation', true)
            ->assertJsonPath('pickup.0.ready.date_min', null)
            ->assertJsonPath('pickup.0.items.0.available_quantity', 0)
            ->assertJsonPath('pickup.0.items.0.source_available_quantity', 5)->json('pickup.0');
        $data = [...$this->orderData(), 'pickup_directory_external_id' => 'near', 'warehouse_id' => $destination->id];
        $this->postJson('/api/v1/orders', $data)->assertConflict()->assertJsonPath('code','pickup_changed');
        $this->postJson('/api/v1/orders', [...$data, 'expected_pickup_signature' => $quote['pickup_signature']])->assertCreated()
            ->assertJsonPath('order.fulfillment.warehouse_id', $destination->id);
        $order = Order::latest('id')->firstOrFail();
        $this->assertSame($destination->id, $order->fulfillment_snapshot['pickup_destination']['warehouse_id']);
        $this->assertSame($this->warehouse->id, $order->fulfillment_snapshot['warehouse_id']);
        $this->assertSame('Тула, склад', $order->address_snapshot);
        $this->assertSame(2.0, (float) $this->warehouse->productStocks()->first()->reserved_quantity);
        $this->assertSame(0, $destination->productStocks()->count());
        $read = (new \App\Http\Resources\OneCOrderReadResource($order))->toArray(request());
        $this->assertSame($destination->external_id, $read['delivery']['pickup']['warehouse_external_id']);
        $this->assertSame($this->warehouse->external_id, $read['fulfillment']['warehouse_external_id']);
        $this->assertSame($this->warehouse->external_id, $read['fulfillment']['warehouse_allocations'][0]['warehouse_external_id']);
        $push = app(\App\Actions\Integration\Integration1C\BuildOrderSyncPayloadAction::class)->execute($order);
        $this->assertSame($this->warehouse->external_id, $push['warehouseExternalId']);
        $this->assertSame($destination->external_id, $push['pickupWarehouseExternalId']);
        $this->assertSame('Тула, склад', $push['address']);
        $this->travel(61)->minutes();
        app(\App\Services\Order\OrderCooling::class)->advance($order->id);
        $this->assertSame('manager_processing', $order->fresh()->status);
        app(WarehouseOrderStock::class)->release($order);
        app(WarehouseOrderStock::class)->release($order);
        $this->assertSame(0.0, (float) $this->warehouse->productStocks()->first()->reserved_quantity);
    }

    public function test_cross_source_rejects_changed_source_and_never_offers_unavailable_stock(): void
    {
        Http::preventStrayRequests();
        $destination = Warehouse::create(['name'=>'Тула', 'address'=>'Тула, склад','latitude'=>54.9,'longitude'=>39.6,
            'source_type'=>'physical','stock_mode'=>'quantity','is_active'=>true,'pickup_enabled'=>true]);
        $quote = $this->postJson('/api/v1/shipping/pickup-options',['directory_external_id'=>'near','items'=>$this->items()])->assertOk()->json('pickup.0');
        $this->warehouse->productStocks()->first()->update(['quantity'=>0]);
        $newSource = Warehouse::create(['name'=>'Replacement','address'=>'New source','latitude'=>52.6,'longitude'=>39.6,
            'source_type'=>'physical','stock_mode'=>'quantity','is_active'=>true,'pickup_enabled'=>false]);
        $newSource->productStocks()->create(['product_id'=>$this->sku->id,'quantity'=>3]);
        $this->postJson('/api/v1/orders',[...$this->orderData(),'pickup_directory_external_id'=>'near',
            'warehouse_id'=>$destination->id,'expected_pickup_signature'=>$quote['pickup_signature']])->assertConflict();
        $this->assertSame(0,Order::count());
        $newSource->productStocks()->first()->update(['quantity'=>0]);
        $this->postJson('/api/v1/orders',[...$this->orderData(),'pickup_directory_external_id'=>'near',
            'warehouse_id'=>$destination->id,'expected_pickup_signature'=>$quote['pickup_signature']])->assertConflict();
        $this->postJson('/api/v1/shipping/pickup-options',['directory_external_id'=>'near','items'=>$this->items()])->assertOk()->assertJsonCount(0,'pickup');
    }

    public function test_cross_source_pay_on_receipt_cannot_advance_without_operator_confirmation(): void
    {
        Http::preventStrayRequests();
        $destination = Warehouse::create(['name'=>'Тула','address'=>'Тула, склад','latitude'=>54.9,'longitude'=>39.6,
            'source_type'=>'physical','stock_mode'=>'quantity','is_active'=>true,'pickup_enabled'=>true]);
        PaymentMethod::create(['name'=>'Card','code'=>'card','gateway'=>'sberbank_acquiring','is_active'=>false,'is_enabled'=>false]);
        $quote = $this->postJson('/api/v1/shipping/pickup-options',['directory_external_id'=>'near','items'=>$this->items()])->assertOk()->json('pickup.0');
        $data = [...$this->orderData(),'pickup_directory_external_id'=>'near','warehouse_id'=>$destination->id,
            'expected_pickup_signature'=>$quote['pickup_signature']];
        $this->postJson('/api/v1/orders',[...$data,'payment_method'=>'card'])->assertUnprocessable();
        $this->assertSame(0,Order::count());
        $this->assertSame(0.0,(float) $this->warehouse->productStocks()->first()->reserved_quantity);
        $this->postJson('/api/v1/orders',$data)->assertCreated();
        $order=Order::latest('id')->firstOrFail();
        $this->assertSame('manual',$order->getPaymentGateway());
        $this->assertSame('pending',(string) $order->payments()->sole()->getRawOriginal('status'));
        $this->travel(61)->minutes();
        app(\App\Services\Order\OrderCooling::class)->advance($order->id);
        $this->assertSame('manager_processing',$order->fresh()->status);
        try {
            $order->changeStatus(\App\Models\Order\OrderStatus::ASSEMBLING);
            $this->fail('unconfirmed order cannot advance');
        } catch (\Illuminate\Validation\ValidationException $expected) {}
        $manager=\App\Models\User::factory()->create();
        $manager->assignRole(\Spatie\Permission\Models\Role::findOrCreate('super_admin','web'));
        $this->actingAs($manager);
        \Illuminate\Support\Facades\Queue::fake();
        $operator=app(\App\Services\Order\OperatorOrder::class);
        $this->assertSame('assembling',$operator->next($order->fresh())['status']);
        $operator->advance($order->id,'assembling',$manager->id);
        $this->assertSame('assembling',$order->fresh()->status);
        $this->assertTrue($order->fresh()->fulfillment_snapshot['pickup_source_confirmed']);
        $this->assertSame(2.0,(float) $this->warehouse->productStocks()->first()->reserved_quantity);
        // A real stock movement outside this site is not inferred from a
        // lower physical balance; the order cannot silently subtract twice.
        $this->warehouse->productStocks()->first()->update(['quantity'=>0]);
        try {
            app(WarehouseOrderStock::class)->consume($order->fresh());
            $this->fail('missing source balance cannot be consumed');
        } catch (\Illuminate\Validation\ValidationException $expected) {}
        $this->assertSame('reserved',$order->fresh()->fulfillment_snapshot['stock_state']);
        $this->assertSame(0.0,(float) $this->warehouse->productStocks()->first()->quantity);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('onlinePickupCases')]
    public function test_online_pickup_uses_normal_payment_and_stock_lifecycle(bool $crossSource, string $bankOutcome): void
    {
        Http::preventStrayRequests();
        \Illuminate\Support\Facades\Queue::fake();
        config(['local_sber.enabled'=>false, 'services.integration_1c.enabled'=>false]);
        $this->warehouse->update(['external_id'=>'SYNTH-ONLINE-WH']);
        $this->sku->update(['external_id'=>'SYNTH-ONLINE-SKU']);
        $destination = $crossSource ? Warehouse::create(['name'=>'Тула','address'=>'Тула, склад','latitude'=>54.9,'longitude'=>39.6,
            'source_type'=>'physical','stock_mode'=>'quantity','is_active'=>true,'pickup_enabled'=>true]) : $this->warehouse;
        $method = PaymentMethod::create(['name'=>'Card','code'=>'card','gateway'=>'sberbank_acquiring','is_active'=>true,'is_enabled'=>true]);
        $region = ShippingLocation::factory()->create(['type'=>'region','is_active'=>true]);
        $region->paymentMethods()->attach($method->id, ['is_active'=>true]);
        $directory = $crossSource ? 'near' : 'house';
        $quote = $this->postJson('/api/v1/shipping/pickup-options',['directory_external_id'=>$directory,'items'=>$this->items()])->assertOk()->json('pickup.0');
        $data = [...$this->orderData(),'pickup_directory_external_id'=>$directory,'warehouse_id'=>$destination->id,
            'expected_pickup_signature'=>$quote['pickup_signature'], 'region_id'=>$region->id, 'payment_method'=>'card'];

        // An active, but unavailable-in-region method must not bypass checkout.
        if ($crossSource) {
            $this->postJson('/api/v1/orders',[...$data,'payment_method'=>'cash'])->assertUnprocessable();
            $this->assertSame(0,Order::count());
            $this->assertSame(0.0,(float)$this->warehouse->productStocks()->first()->reserved_quantity);
        }

        $bankId='585606d5-9154-4b2b-a68c-42d7d24376f9';
        $client=\Mockery::mock(\App\Services\Payment\SberbankAcquiringClient::class);
        $client->shouldReceive('registerOrder')->once()->andReturn(['ok'=>true,'remote_id'=>$bankId,'form_url'=>'https://bank.test/pay']);
        $client->shouldReceive('getOrderStatusExtended')->once()->andReturnUsing(function () use ($bankOutcome): array {
            return match ($bankOutcome) {
                'paid'=>['errorCode'=>0,'orderStatus'=>2,'amount'=>200000],
                'declined'=>['errorCode'=>0,'orderStatus'=>6,'amount'=>200000],
                default=>[],
            };
        });
        $this->app->instance(\App\Services\Payment\SberbankAcquiringClient::class,$client);
        $headers=['Idempotency-Key'=>'synthetic-cross-online-pickup'];
        $orderId=$this->postJson('/api/v1/orders',$data,$headers)->assertCreated()
            ->assertJsonPath('gateway_client_config.payformUrl','https://bank.test/pay')->json('order.id');
        $this->postJson('/api/v1/orders',$data,$headers)->assertCreated()->assertJsonPath('order.id',$orderId);
        $order=Order::findOrFail($orderId);
        $this->assertSame(1,Order::count());
        $this->assertCount(1,$order->payments()->get());
        $this->assertSame('manager_processing',$order->status);
        $this->assertSame($this->warehouse->id,$order->fulfillment_snapshot['warehouse_id']);
        if ($crossSource) {
            $this->assertSame($destination->id,$order->fulfillment_snapshot['pickup_destination']['warehouse_id']);
            $this->assertSame(0,$destination->productStocks()->count());
        }
        $this->assertSame(2.0,(float)$this->warehouse->productStocks()->first()->reserved_quantity);
        $this->assertSame(5.0,(float)$this->warehouse->productStocks()->first()->quantity);
        $this->assertDatabaseHas('onec_order_stock_fences',['order_id'=>$order->id,
            'warehouse_id'=>$this->warehouse->id,'product_id'=>$this->sku->id,'movement_state'=>'reserved','confirmed_at'=>null]);
        $sync=app(\App\Actions\Inventory\Sync\ApplyOneCStockSnapshotAction::class);
        $this->assertSame(1,$sync->execute($this->sku,[['stockId'=>'SYNTH-ONLINE-WH','count'=>0]],'SYNTH-ONLINE-SKU')['blocked_stock_rows']);
        $this->assertSame(5.0,(float)$this->warehouse->productStocks()->first()->quantity);
        if ($bankOutcome==='paid') {
            // Real verified callback handler; only its external client is mocked.
            $job = new \App\Jobs\ProcessSberbankCallbackJob(['mdOrder'=>$bankId,'orderNumber'=>$order->number]);
            $this->assertTrue($job->reconcile(app(\App\Contracts\Gateway\GatewayLoggerInterface::class)));
            $this->assertTrue(app(\App\Services\Order\OrderCooling::class)->isPaid($order->fresh()));
            $this->assertSame('manager_processing',$order->fresh()->status);
            $this->assertSame(2.0,(float)$this->warehouse->productStocks()->first()->reserved_quantity);
        }
        $this->travel(61)->minutes();
        app(\App\Services\Order\OrderCooling::class)->advance($order->id);
        $order=$order->fresh();
        $expected=match ($bankOutcome) {'declined'=>'cancelled','unknown'=>'manager_processing',default=>$crossSource?'manager_processing':'assembling'};
        $this->assertSame($expected,$order->status);
        $this->assertSame($bankOutcome==='paid',app(\App\Services\Order\OrderCooling::class)->isPaid($order));
        $this->assertSame($bankOutcome==='declined'?0.0:2.0,(float)$this->warehouse->productStocks()->first()->reserved_quantity);
        $this->assertDatabaseHas('onec_order_stock_fences',['order_id'=>$order->id,'warehouse_id'=>$this->warehouse->id,
            'product_id'=>$this->sku->id,'movement_state'=>$bankOutcome==='declined'?'released':'reserved','confirmed_at'=>null]);
        $this->assertSame(1,$sync->execute($this->sku,[['stockId'=>'SYNTH-ONLINE-WH','count'=>9]],'SYNTH-ONLINE-SKU')['blocked_stock_rows']);
        $this->assertSame(5.0,(float)$this->warehouse->productStocks()->first()->quantity);
        if ($crossSource && $bankOutcome==='paid') {
            $this->assertEmpty($order->fulfillment_snapshot['pickup_source_confirmed'] ?? null);
            $manager=\App\Models\User::factory()->create();
            $manager->assignRole(\Spatie\Permission\Models\Role::findOrCreate('super_admin','web'));
            $this->actingAs($manager);
            app(\App\Services\Order\OperatorOrder::class)->advance($order->id,'assembling',$manager->id);
            $this->assertSame('assembling',$order->fresh()->status);
            $this->assertTrue($order->fresh()->fulfillment_snapshot['pickup_source_confirmed']);
            $this->assertSame(2.0,(float)$this->warehouse->productStocks()->first()->reserved_quantity);
        }
    }

    public static function onlinePickupCases(): array
    {
        return [
            'ordinary paid'=>[false,'paid'],
            'ordinary declined'=>[false,'declined'],
            'cross-source paid'=>[true,'paid'],
            'cross-source declined'=>[true,'declined'],
            'cross-source uncertain'=>[true,'unknown'],
        ];
    }

    public function test_cross_source_competing_orders_cannot_overreserve_and_cancel_releases(): void
    {
        Http::preventStrayRequests();
        $destination = Warehouse::create(['name'=>'Тула','address'=>'Тула, склад','latitude'=>54.9,'longitude'=>39.6,
            'source_type'=>'physical','stock_mode'=>'quantity','is_active'=>true,'pickup_enabled'=>true]);
        $quote=$this->postJson('/api/v1/shipping/pickup-options',['directory_external_id'=>'near','items'=>$this->items(3)])
            ->assertOk()->json('pickup.0');
        $data=[...$this->orderData(),'items'=>$this->items(3),'pickup_directory_external_id'=>'near',
            'warehouse_id'=>$destination->id,'expected_pickup_signature'=>$quote['pickup_signature']];
        $this->postJson('/api/v1/orders',$data)->assertCreated();
        $order=Order::latest('id')->firstOrFail();
        $this->postJson('/api/v1/orders',[...$data,'contact_email'=>'second@example.test'])->assertConflict();
        $this->assertSame(1,Order::count());
        $this->assertSame(3.0,(float) $this->warehouse->productStocks()->first()->reserved_quantity);
        $order->changeStatus(\App\Models\Order\OrderStatus::CANCELLED);
        $this->assertSame(0.0,(float) $this->warehouse->productStocks()->first()->reserved_quantity);
        $this->assertSame(5.0,(float) $this->warehouse->productStocks()->first()->quantity);
        $this->assertSame(0,$destination->productStocks()->count());
    }

    public function test_catalog_orderability_for_remote_stock_does_not_claim_local_quantity(): void
    {
        $destination = Warehouse::create(['name'=>'Тула','address'=>'Тула, склад','latitude'=>54.9,'longitude'=>39.6,
            'source_type'=>'physical','stock_mode'=>'quantity','is_active'=>true,'pickup_enabled'=>true]);
        request()->attributes->set('warehouse_destination',['specified'=>true,'point'=>['latitude'=>54.9,'longitude'=>39.6],'path'=>[],'location_ids'=>[]]);
        $resolver=app(WarehouseStockResolver::class);
        $this->assertSame(0.0,$resolver->resolveForProduct($this->sku,null));
        $this->assertTrue($resolver->availableToOrder($this->sku,null));
        request()->attributes->set('warehouse_destination',['specified'=>true,'point'=>['latitude'=>60.0,'longitude'=>39.6],'path'=>[],'location_ids'=>[]]);
        $this->assertSame(0.0,$resolver->resolveForProduct($this->sku,null));
        $this->assertFalse($resolver->availableToOrder($this->sku,null));
    }

    public function test_pickup_requires_warehouse_and_delivery_requires_directory_address(): void
    {
        $data = $this->orderData();
        unset($data['warehouse_id']);
        $this->postJson('/api/v1/orders', $data)->assertUnprocessable()->assertJsonValidationErrors('warehouse_id');
        $data['delivery_type'] = 'delivery';
        $this->postJson('/api/v1/orders', $data)->assertUnprocessable()->assertJsonValidationErrors('directory_external_id');
        $this->assertSame(0, Order::count());
    }

    public function test_client_prices_and_legacy_selection_are_rejected(): void
    {
        foreach (['delivery_cost' => 1, 'assembly_cost' => 1, 'shipping_location_id' => 1, 'shipping_method_id' => 1, 'address' => ['city' => 'Old']] as $field => $value) {
            $this->postJson('/api/v1/orders', [...$this->orderData(), $field => $value])->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $this->assertSame(0, Order::count());
    }

    public function test_unconfigured_delivery_does_not_fall_back_to_legacy_location(): void
    {
        $location = ShippingLocation::factory()->create(['delivery_price' => 1]);
        $this->warehouse->shippingLocations()->attach($location);
        $this->warehouse->deliveryProfiles()->update(['is_active' => false]);
        $data = [...$this->orderData(), 'delivery_type' => 'delivery', 'directory_external_id' => 'house'];
        $this->postJson('/api/v1/orders', $data)->assertUnprocessable();
        $this->assertSame(0, Order::count());
        $this->assertSame(5.0, (float) $this->warehouse->productStocks()->first()->quantity);
    }

    public function test_old_global_stock_and_first_warehouse_switch_cannot_restore_legacy_mode(): void
    {
        ProductStockSettings::getInstance()->update(['warehouse_accounting_enabled' => false, 'fallback_to_first_warehouse' => true]);
        $this->assertTrue(ProductStockSettings::getInstance()->warehouse_accounting_enabled);
        $this->assertFalse(ProductStockSettings::getInstance()->fallback_to_first_warehouse);
        $this->assertSame(5.0, app(WarehouseStockResolver::class)->resolveForProduct($this->sku, null));
        $this->assertSame(0.0, app(WarehouseStockResolver::class)->resolveForProduct($this->sku, null,
            ['specified' => true, 'path' => [['kind' => 'region', 'externalId' => 'region48'], ['kind' => 'locality', 'externalId' => 'outside']], 'point' => null]));
    }

    public function test_blank_shared_address_is_never_a_pickup_point(): void
    {
        $site = PhysicalSite::create(['name' => 'Incomplete', 'address' => '']);
        $this->warehouse->update(['physical_site_id' => $site->id]);
        Store::create(['name' => 'Shop', 'slug' => 'shop', 'phone' => '123', 'address' => '', 'city' => 'City',
            'warehouse_id' => $this->warehouse->id, 'physical_site_id' => $site->id, 'is_active' => true, 'pickup_enabled' => true]);
        $this->postJson('/api/v1/shipping/pickup-options', ['directory_external_id' => 'house', 'items' => $this->items()])->assertOk()->assertJsonCount(0, 'pickup');
        $this->getJson('/api/v1/stores')->assertOk()->assertJsonPath('data.0.pickup_enabled', false);
    }

    public function test_direct_offer_of_an_inactive_parent_is_rejected(): void
    {
        $parent = Product::factory()->create(['state' => 'inactive', 'is_variable' => true]);
        $this->sku->update(['parent_product_id' => $parent->id]);
        $this->postJson('/api/v1/shipping/pickup-options', ['directory_external_id' => 'house', 'items' => $this->items()])->assertUnprocessable();
    }

    public function test_deleted_store_is_not_replaced_by_warehouse_pickup(): void
    {
        $site = PhysicalSite::create(['name' => 'Site', 'address' => 'Confirmed address']);
        $this->warehouse->update(['physical_site_id' => $site->id]);
        $store = Store::create(['name' => 'Shop', 'slug' => 'shop', 'phone' => '123', 'address' => 'Confirmed address', 'city' => 'City',
            'warehouse_id' => $this->warehouse->id, 'physical_site_id' => $site->id, 'is_active' => true, 'pickup_enabled' => true]);
        $quote = app(\App\Services\Shipping\WarehousePickup::class)->select($this->warehouse->id, $store->id, $this->items(), ['latitude' => 52.6, 'longitude' => 39.6]);
        $order = Order::factory()->create(['fulfillment_snapshot' => $quote]);
        $store->delete();
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        \Illuminate\Support\Facades\DB::transaction(fn () => app(WarehouseOrderStock::class)->reserve($order));
    }

    public function test_store_changes_invalidate_selected_pickup_conditions(): void
    {
        $site = PhysicalSite::create(['name' => 'Site', 'address' => 'Confirmed address']);
        $this->warehouse->update(['physical_site_id' => $site->id]);
        $store = Store::create(['name' => 'Shop', 'slug' => 'shop', 'phone' => '123', 'address' => 'Confirmed address', 'city' => 'City',
            'warehouse_id' => $this->warehouse->id, 'physical_site_id' => $site->id, 'is_active' => true, 'pickup_enabled' => true]);
        $quote = app(\App\Services\Shipping\WarehousePickup::class)->select($this->warehouse->id, $store->id, $this->items(), ['latitude' => 52.6, 'longitude' => 39.6]);
        $order = Order::factory()->create(['fulfillment_snapshot' => $quote]);
        $store->update(['hours' => 'Closed']);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        \Illuminate\Support\Facades\DB::transaction(fn () => app(WarehouseOrderStock::class)->reserve($order));
    }

    public function test_null_legacy_tariffs_are_not_interpreted_as_free_services(): void
    {
        $profile = $this->warehouse->deliveryProfiles()->first();
        $profile->update(['service_tariffs' => null]);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(\App\Services\Shipping\WarehouseServices::class)->calculate($profile, []);
    }

    public function test_pickup_never_combines_insufficient_stocks_from_different_warehouses(): void
    {
        $this->warehouse->productStocks()->first()->update(['quantity' => 1]);
        $other = Warehouse::create(['name' => 'Other', 'address' => 'Other address', 'is_active' => true, 'pickup_enabled' => true]);
        $other->productStocks()->create(['product_id' => $this->sku->id, 'quantity' => 1]);
        $this->postJson('/api/v1/shipping/pickup-options', ['directory_external_id' => 'house', 'items' => $this->items(2)])->assertOk()->assertJsonCount(0, 'pickup');
        $this->postJson('/api/v1/orders', $this->orderData())->assertUnprocessable();
        $this->assertSame(0, Order::count());
    }

    public function test_inactive_warehouse_is_never_offered_for_pickup(): void
    {
        $this->warehouse->update(['is_active' => false]);
        $this->postJson('/api/v1/shipping/pickup-options', ['directory_external_id' => 'house', 'items' => $this->items()])->assertOk()->assertJsonCount(0, 'pickup');
        $this->postJson('/api/v1/orders', $this->orderData())->assertUnprocessable();
    }
}
