<?php

namespace Tests\Feature\Api;

use App\Models\Inventory\Warehouse;
use App\Models\Order\OneClickLead;
use App\Models\Pricing\PricingRule;
use App\Models\Product\Category;
use App\Models\Product\Product;
use App\Models\Product\ProductCollection;
use App\Models\Product\ProductRegionRule;
use App\Models\Settings\ProductStockSettings;
use App\Models\Shipping\AdditionalService;
use App\Models\Shipping\ShippingLocation;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FulfillmentFrontContractTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Http::fake(function ($request) {
            $id = rawurldecode(basename(parse_url($request->url(), PHP_URL_PATH)));
            $region = ['kind' => 'region', 'externalId' => 'region48', 'name' => 'Липецкая область', 'kladrCode' => '4800000000000'];
            $city = ['kind' => 'locality', 'externalId' => 'city48', 'name' => 'Липецк', 'kladrCode' => '4800000100000'];
            $target = match ($id) {
                'region48' => $region, 'city48' => $city,
                default => ['kind' => 'building', 'externalId' => $id, 'source' => 'gar', 'name' => '10', 'latitude' => 52.6, 'longitude' => 39.6, 'coordinatePrecision' => 'address_point']
            };

            return Http::response(['target' => $target, 'path' => [$region, $city, $target], 'label' => 'Липецк, дом 10']);
        });
    }

    private function warehouse(Product $sku, array $attributes = [], array $profile = [], float $quantity = 5): Warehouse
    {
        $warehouse = Warehouse::create(array_merge(['address_snapshot' => ['path' => [['kind' => 'region', 'externalId' => 'region48']]], 'name' => 'Склад', 'address' => 'Липецк, дом 10', 'source_type' => 'physical', 'stock_mode' => 'quantity', 'latitude' => 52.6, 'longitude' => 39.6], $attributes));
        $warehouse->productStocks()->create(['product_id' => $sku->id, 'quantity' => $quantity]);
        $warehouse->deliveryProfiles()->create(array_merge(['name' => 'Город', 'base_price' => 1000, 'coverage_type' => 'locations', 'delivery_days_min' => 1, 'delivery_days_max' => 2,
            'directory_territories' => [['region_id' => 'region48', 'locality_id' => 'city48']]], $profile));

        return $warehouse;
    }

    public function test_price_facets_and_cards_exclude_inactive_variants(): void
    {
        $category = Category::factory()->create();
        $simple = Product::factory()->create(['price' => 24990]);
        $variable = Product::factory()->create(['is_variable' => true, 'price' => 34990]);
        $simple->taxons()->attach($category);
        $variable->taxons()->attach($category);
        Product::factory()->create(['parent_product_id' => $variable->id, 'price' => 34990, 'state' => 'active']);
        Product::factory()->create(['parent_product_id' => $variable->id, 'price' => 9990, 'state' => 'inactive']);
        $response = $this->getJson('/api/v1/products?category_slug='.$category->slug)->assertOk()
            ->assertJsonPath('meta.filters.price.min', 24990)->assertJsonPath('meta.filters.price.max', 34990);
        $this->assertEqualsCanonicalizing([24990, 34990], array_column($response->json('data'), 'price'));
    }

    public function test_price_policies_drive_range_filter_count_and_sort_without_legacy_overrides(): void
    {
        $category = Category::factory()->create();
        $parent = ShippingLocation::factory()->create();
        $city = ShippingLocation::factory()->create(['parent_id' => $parent->id]);
        $a = Product::factory()->create(['price' => 1000, 'original_price' => 1100]);
        $b = Product::factory()->create(['price' => 700]);
        $a->taxons()->attach($category);
        $b->taxons()->attach($category);
        // Archived regional values must not become a pricing base.
        foreach ([[$parent, 900], [$city, 2200]] as [$place, $price]) {
            ProductRegionRule::create(['product_id' => $a->id, 'shipping_location_id' => $place->id, 'price_override' => $price, 'is_active' => true]);
        }
        PricingRule::create([
            'name' => 'Городская акция', 'target_type' => 'products',
            'product_ids' => [$a->id], 'audience_type' => 'all',
            'location_ids' => [$city->id], 'adjustment_type' => 'discount_percent',
            'amount' => 50, 'priority' => 0, 'is_active' => true,
        ]);
        $query = '?category_slug='.$category->slug.'&region_id='.$city->id;
        $this->getJson('/api/v1/products'.$query.'&sort_by=price&sort_order=asc')->assertOk()
            ->assertJsonPath('data.0.id', $a->id)->assertJsonPath('data.0.price', 500)
            ->assertJsonPath('meta.filters.price.min', 500)->assertJsonPath('meta.filters.price.max', 700)->assertJsonPath('meta.filters.has_sale', true);
        $this->getJson('/api/v1/products/count'.$query.'&price_max=600')->assertOk()->assertExactJson(['total' => 1]);
        $this->getJson('/api/v1/products'.$query.'&price_max=600')->assertOk()->assertJsonPath('meta.total', 1);
    }

    public function test_regional_stock_never_falls_back_and_disabled_profiles_remove_coverage(): void
    {
        ProductStockSettings::getInstance()->update(['warehouse_accounting_enabled' => true, 'fallback_to_first_warehouse' => true]);
        $sku = Product::factory()->create(['stock' => 99]);
        $active = $this->warehouse($sku, quantity: 7);
        $this->warehouse($sku, ['is_active' => false], quantity: 100);
        $this->getJson('/api/v1/products?directory_external_id=house')->assertOk()->assertJsonPath('data.0.stock', 7);
        $active->deliveryProfiles()->first()->update(['is_active' => false]);
        $this->getJson('/api/v1/products?directory_external_id=house')->assertOk()->assertJsonPath('data.0.stock', 0)->assertJsonPath('data.0.in_stock', false);
    }

    public function test_catalog_card_reuses_live_eligible_stocks_without_requerying_for_backorder(): void
    {
        $sku = Product::factory()->create(['stock' => 999, 'backorder' => true]);
        $warehouse = $this->warehouse($sku, quantity: 7);
        $this->warehouse($sku, ['is_active' => false], quantity: 100);

        $this->partialMock(\App\Services\Inventory\WarehouseStockResolver::class)
            ->shouldReceive('eligibleStocks')->twice()->passthru();

        $url = '/api/v1/products?directory_external_id=house';
        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.0.id', $sku->id)
            ->assertJsonPath('data.0.stock', 7)
            ->assertJsonPath('data.0.stocks.0.quantity', 7)
            ->assertJsonPath('data.0.available_to_order', true)
            ->assertJsonCount(1, 'data.0.stocks');

        // Update the live order reserve between requests; the cached card
        // must never reuse the previous request's available quantity.
        $warehouse->productStocks()->where('product_id', $sku->id)->update(['reserved_quantity' => 3]);
        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.0.stock', 4)
            ->assertJsonPath('data.0.stocks.0.quantity', 4)
            ->assertJsonPath('data.0.available_to_order', true);
    }

    public function test_distance_sort_is_before_pagination_with_unknown_last(): void
    {
        $unknown = Product::factory()->create();
        $far = Product::factory()->create();
        $near = Product::factory()->create();
        $this->warehouse($unknown, ['latitude' => null, 'longitude' => null]);
        $this->warehouse($far, ['latitude' => 53.6]);
        $this->warehouse($near, ['latitude' => 52.601]);
        foreach ([1 => $near, 2 => $far, 3 => $unknown] as $page => $sku) {
            $response = $this->getJson('/api/v1/products?directory_external_id=house&sort_by=distance&per_page=1&page='.$page)->assertOk()->assertJsonPath('data.0.id', $sku->id);
            if ($page === 3) {
                $response->assertJsonPath('data.0.nearest_distance_km', null);
            }
        }
    }

    public function test_card_quote_does_not_change_cart_and_pickup_has_calendar_dates(): void
    {
        $sku = Product::factory()->create();
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-27 12:00:00', 'Europe/Moscow'));
        $this->warehouse($sku, ['pickup_enabled' => true, 'pickup_timezone' => 'Europe/Moscow',
            'pickup_opening_hours' => $this->pickupHours(false)]);
        $response = $this->postJson('/api/v1/shipping/quote', ['directory_external_id' => 'house', 'items' => [['product_id' => $sku->id, 'quantity' => 2]]])
            ->assertOk()->assertJsonPath('selected.delivery.day_type', 'calendar')->assertJsonPath('pickup.0.ready.days_min', 0)
            ->assertJsonPath('pickup.0.ready.label', 'Сегодня')->assertJsonPath('pickup.0.items.0.available_quantity', 5);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $response->json('selected.delivery.date_min'));
        $this->assertSame(0, \Vanilo\Cart\Facades\Cart::itemCount());
        $this->postJson('/api/v1/shipping/quote', ['directory_external_id' => 'city48', 'items' => [['product_id' => $sku->id, 'quantity' => 2]]])->assertOk()->assertJsonPath('estimate', true);
    }

    public function test_pickup_calendar_respects_configured_closed_weekend(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-27 12:00:00', 'Europe/Moscow'));
        $sku = Product::factory()->create();
        $site = \App\Models\Inventory\PhysicalSite::create(['name' => 'Synthetic site', 'address' => 'Synthetic address']);
        $warehouse = $this->warehouse($sku, ['pickup_enabled' => true, 'physical_site_id' => $site->id]);
        $hours = array_map(fn ($day) => ['day' => $day, 'is_closed' => $day >= 6,
            'intervals' => $day >= 6 ? [] : [['opens' => '09:00', 'closes' => '18:00']]], range(1, 7));
        $warehouse->update(['pickup_opening_hours'=>$hours, 'pickup_timezone'=>'Europe/Moscow']);
        $store = \App\Models\Page\Store::create(['name'=>'Synthetic pickup store', 'slug'=>'synthetic-pickup-store',
            'phone'=>'123', 'address'=>'Synthetic address', 'city'=>'Synthetic city', 'physical_site_id'=>$site->id,
            'warehouse_id'=>$warehouse->id, 'is_active'=>true, 'pickup_enabled'=>true, 'timezone'=>'Europe/Moscow', 'opening_hours'=>$hours]);
        $response = $this->postJson('/api/v1/shipping/pickup-options', ['directory_external_id'=>'house',
            'items'=>[['product_id'=>$sku->id, 'quantity'=>1]]])->assertOk()
            ->assertJsonPath('pickup.0.store_id', $store->id);
        $response->assertJsonPath('pickup.0.ready.date_min', '2026-12-28')->assertJsonPath('pickup.0.ready.label', 'Завтра');
        $this->assertSame(0, \Vanilo\Cart\Facades\Cart::itemCount());
    }

    public function test_linked_pickup_inherits_warehouse_without_saving_duplicate_store_hours(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-27 12:00:00', 'Europe/Moscow'));
        $sku = Product::factory()->create(['stock'=>5,'price'=>1000]);
        $site = \App\Models\Inventory\PhysicalSite::create(['name'=>'Synthetic site','address'=>'Synthetic address']);
        $warehouse = $this->warehouse($sku, ['pickup_enabled'=>true,'physical_site_id'=>$site->id,
            'pickup_timezone'=>'Europe/Moscow','pickup_opening_hours'=>$this->pickupHours(true)]);
        $store = \App\Models\Page\Store::create(['name'=>'Synthetic pickup store','slug'=>'inherited-pickup-store',
            'phone'=>'123','address'=>'Synthetic address','city'=>'Synthetic city','physical_site_id'=>$site->id,
            'warehouse_id'=>$warehouse->id,'is_active'=>true,'pickup_enabled'=>true,'timezone'=>'Europe/Moscow','opening_hours'=>[]]);
        $data = ['directory_external_id'=>'house','items'=>[['product_id'=>$sku->id,'quantity'=>1]]];
        $first = $this->postJson('/api/v1/shipping/pickup-options',$data)->assertOk()
            ->assertJsonPath('pickup.0.store_id',$store->id)->assertJsonPath('pickup.0.ready.date_min','2026-12-28')
            ->assertJsonPath('pickup.0.hours','09:00–18:00');
        $this->assertSame([], $store->fresh()->opening_hours);
        \App\Models\Payment\PaymentMethod::create(['code'=>'card','name'=>'Карта','is_active'=>true,'is_enabled'=>true,'gateway'=>'manual']);
        $payload=['items'=>$data['items'],'accept_offer'=>true,'accept_personal_data'=>true,'contact_name'=>'Synthetic',
            'contact_phone'=>'+79991234567','contact_email'=>'synthetic-pickup@example.test','payment_method'=>'card','delivery_type'=>'pickup',
            'pickup_directory_external_id'=>'house','warehouse_id'=>$warehouse->id,'store_id'=>$store->id,
            'expected_pickup_signature'=>$first->json('pickup.0.pickup_signature')];
        $store->update(['opening_exceptions'=>[['date'=>'2026-12-28','is_closed'=>false,
            'intervals'=>[['opens'=>'10:00','closes'=>'12:00']]]]]);
        $this->postJson('/api/v1/orders',$payload)->assertConflict()->assertJsonPath('code','pickup_changed');
        $this->assertDatabaseCount('orders',0);
        $this->assertEquals(0,$warehouse->productStocks()->first()->reserved_quantity);
        $fresh = $this->postJson('/api/v1/shipping/pickup-options',$data)->assertOk()
            ->assertJsonPath('pickup.0.ready.date_min','2026-12-28')->assertJsonPath('pickup.0.hours','10:00–12:00')
            ->assertJsonPath('pickup.0.ready.pickup_schedule_kind','shortened');
        $payload['expected_pickup_signature']=$fresh->json('pickup.0.pickup_signature');
        $order=$this->postJson('/api/v1/orders',$payload)->assertCreated()->json('order.id');
        $record=\App\Models\Order\Order::findOrFail($order);
        $this->assertSame('2026-12-28',$record->fulfillment_snapshot['ready']['date_min']);
        $this->assertSame('10:00–12:00',$record->fulfillment_snapshot['hours']);
        $warehouse->update(['pickup_opening_hours'=>$this->pickupHours(false)]);
        $this->assertSame('10:00–12:00',$record->fresh()->fulfillment_snapshot['hours']);
    }

    private function pickupHours(bool $closeWeekend): array
    {
        return array_map(fn ($day) => ['day'=>$day, 'is_closed'=>$closeWeekend && $day >= 6,
            'intervals'=>$closeWeekend && $day >= 6 ? [] : [['opens'=>'09:00', 'closes'=>'18:00']]], range(1,7));
    }

    public function test_direct_pickup_uses_schedule_not_city_name_and_unknown_is_not_a_promise(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-27 12:00:00', 'Europe/Moscow'));
        $sku = Product::factory()->create();
        $warehouse = $this->warehouse($sku, ['name'=>'Липецк (synthetic)', 'pickup_enabled'=>true,
            'pickup_timezone'=>'Europe/Moscow', 'pickup_opening_hours'=>$this->pickupHours(true)]);
        $data = ['directory_external_id'=>'house', 'items'=>[['product_id'=>$sku->id, 'quantity'=>1]]];
        $this->postJson('/api/v1/shipping/quote', $data)->assertOk()
            ->assertJsonPath('pickup.0.ready.date_min','2026-12-28')->assertJsonPath('selected.delivery.days_min',1);
        $warehouse->update(['name'=>'Воронеж (synthetic)', 'pickup_opening_hours'=>$this->pickupHours(false)]);
        $this->postJson('/api/v1/shipping/pickup-options', $data)->assertOk()->assertJsonPath('pickup.0.ready.label','Сегодня');
        $warehouse->update(['pickup_opening_hours'=>null, 'pickup_timezone'=>null]);
        $this->postJson('/api/v1/shipping/pickup-options', $data)->assertOk()->assertJsonCount(1,'pickup')
            ->assertJsonPath('pickup.0.ready.date_min',null)->assertJsonPath('pickup.0.ready.requires_confirmation',true)
            ->assertJsonPath('pickup.0.ready.label','Срок уточняется');
        $this->assertSame(0, \Vanilo\Cart\Facades\Cart::itemCount());
    }

    public function test_pickup_changed_rejects_stale_quote_and_preserves_confirmed_order_snapshot(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-25 17:59:00', 'Europe/Moscow'));
        $sku = Product::factory()->create(['stock'=>5, 'price'=>1000]);
        $warehouse = $this->warehouse($sku,['pickup_enabled'=>true,'pickup_timezone'=>'Europe/Moscow','pickup_opening_hours'=>$this->pickupHours(true)]);
        \App\Models\Payment\PaymentMethod::create(['code'=>'card','name'=>'Карта','is_active'=>true,'is_enabled'=>true,'gateway'=>'manual']);
        $data = ['directory_external_id'=>'house','items'=>[['product_id'=>$sku->id,'quantity'=>1]]];
        $first = $this->postJson('/api/v1/shipping/pickup-options',$data)->assertOk()->assertJsonPath('pickup.0.ready.label','Сегодня');
        $payload=['items'=>$data['items'],'accept_offer'=>true,'accept_personal_data'=>true,'contact_name'=>'Synthetic',
            'contact_phone'=>'+79991234567','contact_email'=>'synthetic-pickup@example.test','payment_method'=>'card','delivery_type'=>'pickup',
            'pickup_directory_external_id'=>'house','warehouse_id'=>$warehouse->id,'expected_pickup_signature'=>$first->json('pickup.0.pickup_signature')];
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-25 18:00:00','Europe/Moscow'));
        $this->postJson('/api/v1/orders',$payload)->assertConflict()->assertJsonPath('code','pickup_changed');
        $this->assertDatabaseCount('orders',0);
        $this->assertEquals(0,$warehouse->productStocks()->first()->reserved_quantity);
        $fresh=$this->postJson('/api/v1/shipping/pickup-options',$data)->assertOk()->assertJsonPath('pickup.0.ready.date_min','2026-12-28');
        $payload['expected_pickup_signature']=$fresh->json('pickup.0.pickup_signature');
        $order=$this->postJson('/api/v1/orders',$payload)->assertCreated()->json('order.id');
        $record=\App\Models\Order\Order::findOrFail($order);
        $this->assertSame('2026-12-28',$record->fulfillment_snapshot['ready']['date_min']);
        $this->assertNull($record->delivery_date);
        $this->assertEquals(1,$warehouse->productStocks()->first()->reserved_quantity);
        $warehouse->update(['pickup_opening_hours'=>$this->pickupHours(false)]);
        $this->assertSame('2026-12-28',$record->fresh()->fulfillment_snapshot['ready']['date_min']);
    }

    public function test_holiday_schedule_revision_requires_new_checkout_confirmation(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2027-01-01 10:00:00', 'Europe/Moscow'));
        $sku = Product::factory()->create(['stock' => 5, 'price' => 1000]);
        $warehouse = $this->warehouse($sku, ['pickup_enabled' => true, 'pickup_timezone' => 'Europe/Moscow', 'pickup_opening_hours' => $this->pickupHours(true)]);
        \App\Models\Payment\PaymentMethod::create(['code'=>'card','name'=>'Карта','is_active'=>true,'is_enabled'=>true,'gateway'=>'manual']);
        $data = ['directory_external_id'=>'house','items'=>[['product_id'=>$sku->id,'quantity'=>1]]];
        $first = $this->postJson('/api/v1/shipping/pickup-options', $data)->assertOk()->assertJsonPath('pickup.0.ready.date_min', '2027-01-01');
        $payload = ['items'=>$data['items'],'accept_offer'=>true,'accept_personal_data'=>true,'contact_name'=>'Synthetic',
            'contact_phone'=>'+79991234567','contact_email'=>'synthetic-holiday@example.test','payment_method'=>'card','delivery_type'=>'pickup',
            'pickup_directory_external_id'=>'house','warehouse_id'=>$warehouse->id,'expected_pickup_signature'=>$first->json('pickup.0.pickup_signature')];
        $warehouse->update(['pickup_opening_exceptions' => [['date'=>'2027-01-01','is_closed'=>true,'intervals'=>[]]]]);
        $this->postJson('/api/v1/orders', $payload)->assertConflict()->assertJsonPath('code', 'pickup_changed');
        $this->assertDatabaseCount('orders', 0);
        $this->assertEquals(0, $warehouse->productStocks()->first()->reserved_quantity);
        $fresh = $this->postJson('/api/v1/shipping/pickup-options', $data)->assertOk()->assertJsonPath('pickup.0.ready.date_min', '2027-01-04');
        $this->postJson('/api/v1/shipping/quote', $data)->assertOk()->assertJsonPath('pickup.0.ready.date_min', '2027-01-04');
        $payload['expected_pickup_signature'] = $fresh->json('pickup.0.pickup_signature');
        $id = $this->postJson('/api/v1/orders', $payload)->assertCreated()->json('order.id');
        $this->assertSame('2027-01-04', \App\Models\Order\Order::findOrFail($id)->fulfillment_snapshot['ready']['date_min']);
        $warehouse->update(['pickup_opening_exceptions' => []]);
        $this->assertSame('2027-01-04', \App\Models\Order\Order::findOrFail($id)->fulfillment_snapshot['ready']['date_min']);
    }

    public function test_pickup_quote_returns_effective_hours_and_rejects_same_date_schedule_change(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2027-01-02 09:00:00', 'Europe/Moscow'));
        $sku = Product::factory()->create(['stock' => 5, 'price' => 1000]);
        $site = \App\Models\Inventory\PhysicalSite::create(['name' => 'Synthetic site', 'address' => 'Synthetic address']);
        $warehouse = $this->warehouse($sku, ['pickup_enabled'=>true, 'physical_site_id'=>$site->id,
            'pickup_timezone'=>'Europe/Moscow','pickup_opening_hours'=>$this->pickupHours(false),
            'pickup_opening_exceptions'=>[['date'=>'2027-01-02','is_closed'=>false,'intervals'=>[['opens'=>'10:00','closes'=>'12:00'],['opens'=>'13:00','closes'=>'15:00']]]]]);
        $store = \App\Models\Page\Store::create(['name'=>'Synthetic pickup store','slug'=>'holiday-pickup-store',
            'phone'=>'123','address'=>'Synthetic address','city'=>'Synthetic city','physical_site_id'=>$site->id,
            'warehouse_id'=>$warehouse->id,'is_active'=>true,'pickup_enabled'=>true,'timezone'=>'Europe/Moscow',
            'hours'=>'09:00–18:00','opening_hours'=>$this->pickupHours(false),
            'opening_exceptions'=>[['date'=>'2027-01-02','is_closed'=>false,'intervals'=>[['opens'=>'11:00','closes'=>'14:00']]]]]);
        \App\Models\Payment\PaymentMethod::create(['code'=>'card','name'=>'Карта','is_active'=>true,'is_enabled'=>true,'gateway'=>'manual']);
        $data=['directory_external_id'=>'house','items'=>[['product_id'=>$sku->id,'quantity'=>1]]];
        $intervals=[['opens'=>'11:00','closes'=>'12:00'],['opens'=>'13:00','closes'=>'14:00']];
        $first=$this->postJson('/api/v1/shipping/pickup-options',$data)->assertOk()->assertJsonPath('pickup.0.ready.date_min','2027-01-02')
            ->assertJsonPath('pickup.0.ready.pickup_intervals',$intervals)->assertJsonPath('pickup.0.ready.pickup_schedule_kind','shortened')
            ->assertJsonPath('pickup.0.hours','11:00–12:00, 13:00–14:00');
        $this->postJson('/api/v1/shipping/quote',$data)->assertOk()->assertJsonPath('pickup.0.ready.pickup_intervals',$intervals);
        $payload=['items'=>$data['items'],'accept_offer'=>true,'accept_personal_data'=>true,'contact_name'=>'Synthetic',
            'contact_phone'=>'+79991234567','contact_email'=>'synthetic-hours@example.test','payment_method'=>'card','delivery_type'=>'pickup',
            'pickup_directory_external_id'=>'house','warehouse_id'=>$warehouse->id,'store_id'=>$store->id,'expected_pickup_signature'=>$first->json('pickup.0.pickup_signature')];
        $store->update(['opening_exceptions'=>[['date'=>'2027-01-02','is_closed'=>false,'intervals'=>[['opens'=>'11:30','closes'=>'14:00']]]]]);
        $this->postJson('/api/v1/orders',$payload)->assertConflict()->assertJsonPath('code','pickup_changed');
        $this->assertDatabaseCount('orders',0);
        $this->assertEquals(0,$warehouse->productStocks()->first()->reserved_quantity);
        $updated=[['opens'=>'11:30','closes'=>'12:00'],['opens'=>'13:00','closes'=>'14:00']];
        $next=$this->postJson('/api/v1/shipping/pickup-options',$data)->assertOk()->assertJsonPath('pickup.0.ready.date_min','2027-01-02')
            ->assertJsonPath('pickup.0.ready.pickup_intervals',$updated);
        $payload['expected_pickup_signature']=$next->json('pickup.0.pickup_signature');
        $id=$this->postJson('/api/v1/orders',$payload)->assertCreated()->json('order.id');
        $store->update(['opening_exceptions'=>[]]);
        $snapshot=\App\Models\Order\Order::findOrFail($id)->fulfillment_snapshot;
        $this->assertSame($updated,$snapshot['ready']['pickup_intervals']);
        $store->update(['opening_hours'=>null]);
        $this->postJson('/api/v1/shipping/pickup-options',$data)->assertOk()->assertJsonPath('pickup.0.ready.requires_confirmation',true)
            ->assertJsonPath('pickup.0.ready.pickup_intervals',null)->assertJsonPath('pickup.0.hours',null);
    }

    public function test_pickup_date_rechecked_inside_order_transaction_before_reserving(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-25 17:59:00', 'Europe/Moscow'));
        $sku=Product::factory()->create(['stock'=>5]);
        $warehouse=$this->warehouse($sku,['pickup_enabled'=>true,'pickup_timezone'=>'Europe/Moscow','pickup_opening_hours'=>$this->pickupHours(true)]);
        \App\Models\Payment\PaymentMethod::create(['code'=>'card','name'=>'Карта','is_active'=>true,'is_enabled'=>true,'gateway'=>'manual']);
        $data=['directory_external_id'=>'house','items'=>[['product_id'=>$sku->id,'quantity'=>1]]];
        $quote=$this->postJson('/api/v1/shipping/pickup-options',$data)->assertOk();
        // Advance the clock after the order controller creates its quote,
        // before reserve acquires the locked point and commits any stock.
        \Illuminate\Support\Facades\Event::listen('eloquent.creating: '.\App\Models\Order\Order::class,
            fn () => $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-25 18:00:00','Europe/Moscow')));
        $this->postJson('/api/v1/orders',['items'=>$data['items'],'accept_offer'=>true,'accept_personal_data'=>true,'contact_name'=>'Synthetic',
            'contact_phone'=>'+79991234567','contact_email'=>'synthetic-clock@example.test','payment_method'=>'card','delivery_type'=>'pickup',
            'pickup_directory_external_id'=>'house','warehouse_id'=>$warehouse->id,'expected_pickup_signature'=>$quote->json('pickup.0.pickup_signature')])
            ->assertConflict()->assertJsonPath('code','pickup_changed');
        $this->assertDatabaseCount('orders',0);
        $this->assertEquals(0,$warehouse->productStocks()->first()->reserved_quantity);
    }

    public function test_fixed_services_are_server_priced_and_client_prices_rejected(): void
    {
        $sku = Product::factory()->create();
        $service = AdditionalService::create(['name' => 'Упаковка', 'slug' => 'packing', 'code' => 'packing', 'price_type' => 'fixed', 'base_price' => 200, 'is_active' => true]);
        $this->warehouse($sku, profile: ['service_tariffs' => ['assembly_price' => 400, 'additional' => [['id' => $service->id, 'price' => 300]]]]);
        $data = ['directory_external_id' => 'house', 'items' => [['product_id' => $sku->id, 'quantity' => 1]], 'requires_assembly' => true, 'additional_services' => [['id' => $service->id]]];
        $this->postJson('/api/v1/shipping/quote', $data)->assertOk()->assertJsonPath('selected.assembly_cost', 400)->assertJsonPath('selected.additional_services_cost', 300)->assertJsonPath('selected.total_fulfillment_cost', 1700)
            ->assertJsonPath('selected.service_options.assembly.price', 400)->assertJsonPath('selected.service_options.additional.0.price', 300);
        $data['additional_services'][0]['price'] = 1;
        $this->postJson('/api/v1/shipping/quote', $data)->assertUnprocessable()->assertJsonValidationErrors('additional_services.0.price');
    }

    public function test_weighted_lift_is_recalculated_from_actual_quantity_and_reconfirmed_on_change(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $sku = Product::factory()->create(['stock' => 5, 'weight' => 25]);
        $lift = \App\Models\Shipping\DeliveryHandlingType::factory()->create(['requires_floor' => false, 'requires_elevator' => true, 'code' => 'LIFT']);
        $warehouse = $this->warehouse($sku, profile: ['service_tariffs' => ['handling' => [
            ['id' => $lift->id, 'weight_limit_kg' => 50, 'weight_up_to_price' => 300, 'weight_over_price' => 500],
        ]]]);
        \App\Models\Payment\PaymentMethod::create(['code'=>'card','name'=>'Карта','is_active'=>true,'is_enabled'=>true,'gateway'=>'manual']);
        $this->postJson('/api/v1/cart', ['product_id' => $sku->id, 'quantity' => 2])->assertCreated();
        $selection = ['directory_external_id' => 'house', 'warehouse_id' => $warehouse->id, 'delivery_handling_type_id' => $lift->id];
        $quote = $this->postJson('/api/v1/shipping/quote', $selection)->assertOk()
            ->assertJsonPath('selected.handling_cost', 300)->assertJsonPath('selected.service_options.handling.0.base_price', 300);
        $order = [...$selection, 'contact_name' => 'Synthetic', 'contact_phone' => '+79991234567', 'contact_email' => 'lift@example.test',
            'payment_method' => 'card', 'delivery_type' => 'delivery', 'accept_offer' => true, 'accept_personal_data' => true,
            'expected_fulfillment_cost' => $quote->json('selected.total_fulfillment_cost')];
        $sku->update(['weight' => 25.0001]);
        $this->postJson('/api/v1/orders', $order)->assertConflict();
        $this->assertDatabaseCount('orders', 0);
        $updated = $this->postJson('/api/v1/shipping/quote', $selection)->assertOk()->assertJsonPath('selected.handling_cost', 500);
        $this->postJson('/api/v1/orders', [...$order, 'expected_fulfillment_cost' => $updated->json('selected.total_fulfillment_cost')])
            ->assertCreated()->assertJsonPath('order.delivery_cost', 1500);
        $this->assertSame(500.0, (float) \App\Models\Order\Order::latest('id')->firstOrFail()->fulfillment_snapshot['handling_cost']);
    }

    public function test_weight_change_after_quote_before_reservation_rejects_order_atomically(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $sku = Product::factory()->create(['stock' => 5, 'weight' => 25]);
        $lift = \App\Models\Shipping\DeliveryHandlingType::factory()->create(['requires_floor' => false, 'requires_elevator' => true]);
        $warehouse = $this->warehouse($sku, profile: ['service_tariffs' => ['handling' => [
            ['id' => $lift->id, 'weight_limit_kg' => 50, 'weight_up_to_price' => 300, 'weight_over_price' => 500],
        ]]]);
        \App\Models\Payment\PaymentMethod::create(['code'=>'card','name'=>'Карта','is_active'=>true,'is_enabled'=>true,'gateway'=>'manual']);
        $this->postJson('/api/v1/cart', ['product_id' => $sku->id, 'quantity' => 2])->assertCreated();
        $selection = ['directory_external_id' => 'house', 'warehouse_id' => $warehouse->id, 'delivery_handling_type_id' => $lift->id];
        $quote = $this->postJson('/api/v1/shipping/quote', $selection)->assertOk()
            ->assertJsonPath('selected.handling_cost', 300)->assertJsonMissingPath('selected._handling_weight_units');
        \Illuminate\Support\Facades\Event::listen('eloquent.creating: '.\App\Models\Order\Order::class,
            fn () => $sku->update(['weight' => 30]));
        $this->postJson('/api/v1/orders', [...$selection, 'contact_name' => 'Synthetic', 'contact_phone' => '+79991234567',
            'contact_email' => 'lift-race@example.test', 'payment_method' => 'card', 'delivery_type' => 'delivery',
            'accept_offer' => true, 'accept_personal_data' => true, 'expected_fulfillment_cost' => $quote->json('selected.total_fulfillment_cost')])
            ->assertConflict()->assertJsonPath('code', 'price_changed');
        $this->assertDatabaseCount('orders', 0);
        $this->assertEquals(0, $warehouse->productStocks()->first()->reserved_quantity);
    }

    public function test_unknown_weight_omits_lift_but_does_not_remove_manual_tariff(): void
    {
        $sku = Product::factory()->create(['stock' => 5, 'weight' => null]);
        $lift = \App\Models\Shipping\DeliveryHandlingType::factory()->create(['requires_floor' => false, 'requires_elevator' => true, 'code' => 'LIFT']);
        $manual = \App\Models\Shipping\DeliveryHandlingType::factory()->create(['requires_floor' => true, 'requires_elevator' => false, 'code' => 'MANUAL', 'max_floor' => 20]);
        $this->warehouse($sku, profile: ['service_tariffs' => ['handling' => [
            ['id' => $lift->id, 'weight_limit_kg' => 50, 'weight_up_to_price' => 300, 'weight_over_price' => 500],
            ['id' => $manual->id, 'first_floor_price' => 300, 'next_floor_price' => 200],
        ]]]);
        $data = ['directory_external_id' => 'house', 'items' => [['product_id' => $sku->id, 'quantity' => 1]]];
        $this->postJson('/api/v1/shipping/quote', $data)->assertOk()
            ->assertJsonPath('selected.service_options.handling_weight_unavailable', true)
            ->assertJsonCount(1, 'selected.service_options.handling')->assertJsonPath('selected.service_options.handling.0.id', $manual->id);
        $this->postJson('/api/v1/shipping/quote', [...$data, 'delivery_handling_type_id' => $lift->id])
            ->assertUnprocessable()->assertJsonValidationErrors('delivery_handling_type_id');
        foreach ([1 => 300, 3 => 700, 20 => 4100] as $floor => $price) {
            $this->postJson('/api/v1/shipping/quote', [...$data, 'delivery_handling_type_id' => $manual->id, 'delivery_floor' => $floor])
                ->assertOk()->assertJsonPath('selected.handling_cost', $price);
        }
    }

    public function test_delivery_order_recalculates_services_and_reserves_the_selected_stock(): void
    {
        $sku = Product::factory()->create(['stock' => 20]);
        $service = AdditionalService::create(['name' => 'Упаковка', 'slug' => 'packing-order', 'code' => 'packing-order', 'price_type' => 'fixed', 'base_price' => 200, 'is_active' => true]);
        $warehouse = $this->warehouse($sku, profile: ['service_tariffs' => ['assembly_price' => 400, 'additional' => [['id' => $service->id, 'price' => 300]]]]);
        \App\Models\Payment\PaymentMethod::create(['code' => 'card', 'name' => 'Карта', 'is_active' => true, 'is_enabled' => true, 'gateway' => 'manual']);
        $this->postJson('/api/v1/cart', ['product_id' => $sku->id, 'quantity' => 2])->assertCreated();
        $this->postJson('/api/v1/orders', ['contact_name' => 'Покупатель', 'contact_phone' => '+79991234567', 'contact_email' => 'delivery-services@example.test',
            'payment_method' => 'card', 'delivery_type' => 'delivery', 'directory_external_id' => 'house', 'warehouse_id' => $warehouse->id,
            'requires_assembly' => true, 'additional_services' => [['id' => $service->id]]])
            ->assertCreated()->assertJsonPath('order.assembly_cost', 400)->assertJsonPath('order.delivery_cost', 1000);
        $this->assertSame(5.0, $warehouse->productStocks()->first()->quantity);
        $this->assertSame(2.0, (float) $warehouse->productStocks()->first()->reserved_quantity);
        $order = \App\Models\Order\Order::latest('id')->firstOrFail();
        $this->assertSame(300.0, (float) $order->additionalServices()->firstOrFail()->pivot->price);
    }

    public function test_one_click_prepares_repeatable_checkout_without_leads(): void
    {
        $sku = Product::factory()->create();
        $data = ['name' => 'Покупатель', 'phone' => '89991234567', 'product_id' => $sku->id, 'quantity' => 1, 'accept_offer' => true, 'accept_personal_data' => true];
        $this->postJson('/api/v1/orders/one-click', $data)->assertOk()->assertJsonPath('mode', 'direct_checkout');
        $this->postJson('/api/v1/orders/one-click', $data)->assertOk();
        $this->assertSame(0, OneClickLead::count());
        $this->assertDatabaseCount('orders', 0);
        $data['quantity'] = 0;
        $this->postJson('/api/v1/orders/one-click', $data)->assertUnprocessable()->assertJsonValidationErrors('quantity');
    }

    public function test_selected_pickup_reserves_only_its_warehouse_without_delivery_services(): void
    {
        $sku = Product::factory()->create(['stock' => 20]);
        $warehouse = $this->warehouse($sku, ['pickup_enabled' => true, 'external_id' => 'warehouse-code', 'address_snapshot' => [
            'label' => 'Адрес точки самовывоза', 'target' => ['externalId' => 'house-guid', 'source' => 'gar', 'objectId' => '123', 'kladrCode' => '480000010000001'],
            'path' => [['kind' => 'region', 'externalId' => 'region48'], ['kind' => 'locality', 'externalId' => 'city48', 'kladrCode' => '4800000100000']],
        ]]);
        \App\Models\Payment\PaymentMethod::create(['code' => 'card', 'name' => 'Карта', 'is_active' => true, 'is_enabled' => true, 'gateway' => 'manual']);
        $this->postJson('/api/v1/cart', ['product_id' => $sku->id, 'quantity' => 2])->assertCreated();
        $response = $this->postJson('/api/v1/orders', ['contact_name' => 'Покупатель', 'contact_phone' => '+79991234567', 'contact_email' => 'pickup@example.test',
            'payment_method' => 'card', 'delivery_type' => 'pickup', 'pickup_directory_external_id' => 'house', 'warehouse_id' => $warehouse->id])->assertCreated()
            ->assertJsonPath('order.fulfillment.mode', 'pickup')->assertJsonPath('order.fulfillment.warehouse_id', $warehouse->id)->assertJsonPath('order.assembly_cost', 0);
        $this->assertSame(5.0, $warehouse->productStocks()->first()->quantity);
        $this->assertSame(2.0, (float) $warehouse->productStocks()->first()->reserved_quantity);
        $order = \App\Models\Order\Order::findOrFail($response->json('order.id'));
        $this->assertSame('house-guid', $response->json('order.address_directory.gar_guid'));
        $warehouse->update(['external_id' => 'changed', 'address_snapshot' => null]);
        $payload = app(\App\Actions\Integration\Integration1C\BuildOrderSyncPayloadAction::class)->execute($order->fresh());
        $this->assertSame('house-guid', $payload['addressExternalId']);
        $this->assertSame('warehouse-code', $payload['warehouseExternalId']);
        $this->assertSame('Адрес точки самовывоза', $payload['address']);
        app(\App\Services\Shipping\WarehouseOrderStock::class)->release($order);
        app(\App\Services\Shipping\WarehouseOrderStock::class)->release($order);
        $this->assertSame(5.0, $warehouse->productStocks()->first()->quantity);
    }

    public function test_pending_stock_warehouse_never_becomes_pickup_or_remote_source(): void
    {
        $sku = Product::factory()->create(['stock' => 20]);
        $pending = Warehouse::create(['name' => 'Synthetic pending stock', 'source_type' => 'physical',
            'stock_mode' => 'quantity', 'is_active' => true, 'pickup_enabled' => false, 'meta' => ['address_pending' => true]]);
        $pending->productStocks()->create(['product_id' => $sku->id, 'quantity' => 20]);
        $this->warehouse($sku, ['pickup_enabled' => true], quantity: 0);
        \App\Models\Payment\PaymentMethod::create(['code' => 'card', 'name' => 'Карта', 'is_active' => true, 'is_enabled' => true, 'gateway' => 'manual']);
        $data = ['directory_external_id' => 'house', 'items' => [['product_id' => $sku->id, 'quantity' => 2]]];
        $this->postJson('/api/v1/shipping/pickup-options', $data)->assertOk()->assertJsonCount(0, 'pickup');
        $this->assertEmpty(app(\App\Services\Shipping\FulfillmentSourceResolver::class)->resolve($sku, ['directory_external_id' => 'house']));
        $this->postJson('/api/v1/orders', ['items' => $data['items'], 'accept_offer' => true, 'accept_personal_data' => true,
            'contact_name' => 'Synthetic', 'contact_phone' => '+79991234567', 'contact_email' => 'pending-stock@example.test',
            'payment_method' => 'card', 'delivery_type' => 'pickup', 'pickup_directory_external_id' => 'house', 'warehouse_id' => $pending->id])
            ->assertUnprocessable();
        $this->postJson('/api/v1/orders', ['items' => $data['items'], 'accept_offer' => true, 'accept_personal_data' => true,
            'contact_name' => 'Synthetic', 'contact_phone' => '+79991234567', 'contact_email' => 'pending-stock@example.test',
            'payment_method' => 'card', 'delivery_type' => 'delivery', 'directory_external_id' => 'house', 'warehouse_id' => $pending->id])
            ->assertUnprocessable();
        $this->assertDatabaseCount('orders', 0);
        $this->assertEquals(20, $pending->productStocks()->first()->quantity);
        $this->assertEquals(0, $pending->productStocks()->first()->reserved_quantity);
    }

    public function test_manual_warehouse_pickup_preserves_actual_address_and_street_level_in_onec(): void
    {
        $sku = Product::factory()->create(['stock' => 20]);
        $address = 'Synthetic region, city, street, д. 14Б';
        $warehouse = $this->warehouse($sku, ['pickup_enabled' => true, 'external_id' => 'synthetic-warehouse',
            'address' => $address, 'latitude' => 51.1234567, 'longitude' => 39.7654321,
            'address_snapshot' => ['source' => 'manual_building', 'label' => $address,
                'target' => ['source' => 'manual_building', 'kind' => 'building', 'name' => '14Б',
                    'latitude' => 51.1234567, 'longitude' => 39.7654321,
                    'coordinateSource' => 'operator', 'coordinatePrecision' => 'warehouse_point'],
                'path' => [['kind' => 'region', 'externalId' => 'region48'], ['kind' => 'locality', 'externalId' => 'city48', 'kladrCode' => '9900100000000'],
                    ['kind' => 'street', 'externalId' => 'street', 'kladrCode' => '99001000000000100']]]]);
        \App\Models\Payment\PaymentMethod::create(['code' => 'card', 'name' => 'Карта', 'is_active' => true, 'is_enabled' => true, 'gateway' => 'manual']);
        $this->postJson('/api/v1/cart', ['product_id' => $sku->id, 'quantity' => 2])->assertCreated();
        $this->postJson('/api/v1/shipping/pickup-options', ['directory_external_id' => 'house', 'items' => [['product_id' => $sku->id, 'quantity' => 2]]])
            ->assertOk()->assertJsonPath('pickup.0.warehouse_id', $warehouse->id)
            ->assertJsonPath('pickup.0.address', $address);
        $response = $this->postJson('/api/v1/orders', ['contact_name' => 'Покупатель', 'contact_phone' => '+79991234567', 'contact_email' => 'manual-pickup@example.test',
            'payment_method' => 'card', 'delivery_type' => 'pickup', 'pickup_directory_external_id' => 'house', 'warehouse_id' => $warehouse->id])
            ->assertCreated()->assertJsonPath('order.fulfillment.warehouse_id', $warehouse->id)
            ->assertJsonPath('order.address_directory.source', 'manual_building')
            ->assertJsonPath('order.address_directory.label', $address)
            ->assertJsonPath('order.address_directory.gar_guid', null)
            ->assertJsonPath('order.address_directory.latitude', 51.1234567);
        $order = \App\Models\Order\Order::findOrFail($response->json('order.id'));
        $warehouse->update(['address' => 'changed', 'address_snapshot' => null]);
        $payload = app(\App\Actions\Integration\Integration1C\BuildOrderSyncPayloadAction::class)->execute($order->fresh());
        $this->assertSame($address, $payload['address']);
        $this->assertNull($payload['addressExternalId']);
        $this->assertNull($payload['addressGarGuid']);
        $this->assertNull($payload['addressBuildingKladrCode']);
        $this->assertSame('99001000000000100', $payload['addressKladrCode']);
        $this->assertSame('street', $payload['addressKladrLevel']);
        $this->assertSame('synthetic-warehouse', $payload['warehouseExternalId']);
        $this->assertSame('manual_building', $payload['addressSource']);
        $this->assertSame(51.1234567, $payload['addressLatitude']);
        $this->assertSame(39.7654321, $payload['addressLongitude']);
        $read = (new \App\Http\Resources\OneCOrderReadResource($order->fresh()))->resolve();
        $pickup = $read['delivery']['pickup']['address'];
        $this->assertSame($address, $pickup['text']);
        $this->assertSame('street', $pickup['kladr_level']);
        $this->assertSame('99001000000000100', $pickup['kladr_code']);
        $this->assertNull($pickup['building_kladr_code']);
        $this->assertNull($pickup['gar_guid']);
        $this->assertSame(51.1234567, $pickup['latitude']);
    }

    public function test_direct_order_uses_only_selected_sku_and_preserves_cart(): void
    {
        $sku = Product::factory()->create(['price' => 1000, 'stock' => 20]);
        $other = Product::factory()->create(['price' => 500, 'stock' => 20]);
        $warehouse = $this->warehouse($sku, ['pickup_enabled' => true]);
        $warehouse->productStocks()->create(['product_id' => $other->id, 'quantity' => 20]);
        \App\Models\Payment\PaymentMethod::create(['code' => 'card', 'name' => 'Карта', 'is_active' => true, 'is_enabled' => true, 'gateway' => 'manual']);
        $this->postJson('/api/v1/cart', ['product_id' => $other->id, 'quantity' => 1])->assertCreated();
        $response = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $sku->id, 'quantity' => 2]],
            'accept_offer' => true, 'accept_personal_data' => true,
            'contact_name' => 'Покупатель', 'contact_phone' => '+79991234567', 'contact_email' => 'direct@example.test',
            'payment_method' => 'card', 'delivery_type' => 'pickup', 'pickup_directory_external_id' => 'house', 'warehouse_id' => $warehouse->id,
        ])->assertCreated();
        $order = \App\Models\Order\Order::findOrFail($response->json('order.id'));
        $this->assertCount(1, $order->items);
        $this->assertSame($sku->id, $order->items->first()->product_id);
        $this->assertEquals(2000, $order->subtotal);
        $this->assertSame(5.0, $warehouse->productStocks()->first()->quantity);
        $this->assertSame(2.0, (float) $warehouse->productStocks()->first()->reserved_quantity);
        $this->assertCount(1, \Vanilo\Cart\Facades\Cart::getItems());
        $this->assertEquals($other->id, \Vanilo\Cart\Facades\Cart::getItems()->first()->product_id);
    }

    public function test_category_city_count_is_explicit_and_becomes_unknown_for_region_coverage(): void
    {
        $category = Category::factory()->create(['regional_text_template' => '{category_name}: {city}, {delivery_cities_count}']);
        $sku = Product::factory()->create();
        $sku->taxons()->attach($category);
        $warehouse = $this->warehouse($sku);
        $request = \Illuminate\Http\Request::create('/', 'GET', ['directory_external_id' => 'house']);
        $text = app(\App\Services\Product\CategoryRegionalText::class)->render($category, $request);
        $this->assertSame(1, $text['delivery_cities_count']);
        $this->assertStringContainsString('Липецк, 1', $text['text']);
        $warehouse->deliveryProfiles()->first()->update(['directory_territories' => [['region_id' => 'region48']]]);
        $text = app(\App\Services\Product\CategoryRegionalText::class)->render($category, $request);
        $this->assertNull($text['delivery_cities_count']);
        $this->assertNull($text['text']);
    }

    public function test_missing_delivery_profiles_do_not_claim_zero_delivery_cities(): void
    {
        $category = Category::factory()->create(['regional_text_template' => 'Доставляем в {delivery_cities_count} городов']);
        $sku = Product::factory()->create();
        $sku->taxons()->attach($category);
        $warehouse = $this->warehouse($sku);
        $warehouse->deliveryProfiles()->delete();
        $text = app(\App\Services\Product\CategoryRegionalText::class)->render($category, \Illuminate\Http\Request::create('/'));
        $this->assertNull($text['delivery_cities_count']);
        $this->assertNull($text['text']);
        $this->assertSame('delivery_not_configured', $text['count_source']);
    }

    public function test_preparation_does_not_use_obsolete_lead_limits(): void
    {
        $sku = Product::factory()->create();
        $data = ['name' => 'Покупатель', 'phone' => '+79990000005', 'product_id' => $sku->id, 'quantity' => 1, 'accept_offer' => true, 'accept_personal_data' => true];
        $this->withHeader('Idempotency-Key', 'conflict-fixture-12345')->postJson('/api/v1/orders/one-click', $data)->assertOk();
        $data['quantity'] = 2;
        $this->postJson('/api/v1/orders/one-click', $data)->assertOk()->assertJsonPath('items.0.quantity', 2);
        $this->withHeader('Idempotency-Key', 'new-key-fixture-12345');
        \Illuminate\Support\Facades\RateLimiter::hit('one-click:phone:'.hash('sha256', $data['phone']), 600);
        for ($i = 0; $i < 4; $i++) {
            \Illuminate\Support\Facades\RateLimiter::hit('one-click:phone:'.hash('sha256', $data['phone']), 600);
        }
        $this->postJson('/api/v1/orders/one-click', $data)->assertOk();
        $this->assertSame(0, OneClickLead::count());
    }

    public function test_regional_products_come_first_under_any_sort_and_across_pages(): void
    {
        $older = Product::factory()->create(['created_at' => now()->subDays(3), 'price' => 300]);
        $regional = Product::factory()->create(['created_at' => now()->subDays(2), 'price' => 200]);
        $newest = Product::factory()->create(['created_at' => now()->subDay(), 'price' => 100]);
        $this->warehouse($regional, ['latitude' => null, 'longitude' => null]);
        $this->warehouse($older, profile: ['is_active' => false]);
        $this->warehouse($newest, quantity: 0);
        foreach ([[$regional, 2], [$older, 4], [$newest, 5]] as [$product, $rating]) {
            $product->reviews()->create(['name' => 'Покупатель', 'rating' => $rating, 'comment' => 'Тестовый отзыв', 'is_approved' => true]);
        }
        foreach (['' => [$regional, $newest, $older], '&sort_by=price&sort_order=desc' => [$regional, $older, $newest],
            '&sort_by=rating&sort_order=desc' => [$regional, $newest, $older],
            '&sort_by=rating&sort_order=asc' => [$regional, $older, $newest]] as $sort => $expected) {
            foreach ($expected as $index => $sku) {
                $this->getJson('/api/v1/products?directory_external_id=house&per_page=1&page='.($index + 1).$sort)->assertOk()
                    ->assertJsonPath('data.0.id', $sku->id)->assertJsonPath('data.0.available_in_region', $sku->is($regional));
            }
        }
        $this->getJson('/api/v1/products')->assertOk()->assertJsonPath('data.*.id', [$newest->id, $regional->id, $older->id])
            ->assertJsonPath('data.0.available_in_region', null);
    }

    public function test_collections_and_home_blocks_put_regional_products_first_keeping_their_order(): void
    {
        $first = Product::factory()->create(['units_sold' => 9, 'created_at' => now()->subDay()]);
        $second = Product::factory()->create(['units_sold' => 5, 'created_at' => now()->subDays(2)]);
        $regional = Product::factory()->create(['units_sold' => 1, 'created_at' => now()->subDays(3)]);
        $this->warehouse($regional);
        $manual = ProductCollection::create(['name' => 'Ручная', 'slug' => 'manual', 'is_active' => true]);
        $manual->products()->attach([$second->id => ['sort_order' => 1], $first->id => ['sort_order' => 2], $regional->id => ['sort_order' => 3]]);
        foreach (['featured', 'new'] as $block) {
            $this->getJson('/api/v1/products/'.$block.'?directory_external_id=house')->assertOk()
                ->assertJsonPath('data.*.id', [$regional->id, $first->id, $second->id])->assertJsonPath('data.0.available_in_region', true);
        }
        $this->getJson('/api/v1/products/collections/manual?directory_external_id=house')->assertOk()
            ->assertJsonPath('data.*.id', [$regional->id, $second->id, $first->id]);
        $this->getJson('/api/v1/products/collections/manual')->assertOk()
            ->assertJsonPath('data.*.id', [$second->id, $first->id, $regional->id])->assertJsonPath('data.0.available_in_region', null);
    }
}
