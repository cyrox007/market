<?php

namespace Tests\Feature\Shipping;

use App\Models\Address\Address;
use App\Models\Inventory\Warehouse;
use App\Models\Order\Order;
use App\Models\Payment\PaymentMethod;
use App\Models\Product\Product;
use App\Models\User;
use App\Services\Shipping\WarehouseDeliveryQuote;
use App\Services\Shipping\WarehouseOrderStock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WarehouseDeliveryQuoteTest extends TestCase
{
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->product = Product::factory()->create(['price' => 1000, 'stock' => 20]);
        Http::fake(function ($request) {
            $id = rawurldecode(basename(parse_url($request->url(), PHP_URL_PATH)));
            $region = ['kind' => 'region', 'externalId' => 'region48', 'name' => 'Липецкая область', 'kladrCode' => '4800000000000'];
            $city = ['kind' => 'locality', 'externalId' => 'city48', 'name' => 'Липецк', 'kladrCode' => '4800000100000'];
            $area = ['kind' => 'area', 'externalId' => 'area48', 'name' => 'Муниципальный район'];
            $village = ['kind' => 'locality', 'externalId' => 'village48', 'name' => 'Село'];
            $area2 = ['kind' => 'area', 'externalId' => 'area49', 'name' => 'Другой район'];
            $area3 = ['kind' => 'area', 'externalId' => 'area50', 'name' => 'Третий район'];
            $municipality = ['kind' => 'area', 'externalId' => 'mun48', 'name' => 'Муниципальный округ'];
            $municipalCity = ['kind' => 'locality', 'externalId' => 'mun-city48', 'name' => 'Город округа'];
            $target = match ($id) {
                'mun48' => $municipality, 'mun-city48' => $municipalCity,
                'region48' => $region, 'city48' => $city,
                'area48' => $area, 'village48' => $village, 'area49' => $area2, 'area50' => $area3,
                default => ['kind' => 'building', 'source' => 'gar', 'externalId' => $id, 'name' => '10',
                    'latitude' => 52.6, 'longitude' => 39.6, 'coordinatePrecision' => 'building', 'coordinateSource' => 'osm'],
            };

            $path = match ($id) {
                'outside' => [['kind' => 'locality', 'externalId' => 'other', 'name' => 'Другой']],
                'mun48' => [$region, $municipality],
                'mun-city48', 'mun-house', 'mun-unknown-house' => [$region, $area, $municipalCity],
                'area48' => [$region, $area],
                'area49' => [$region, $area2],
                'area49-house' => [$region, $area2, ['kind' => 'locality', 'externalId' => 'village-area49', 'name' => 'Село района 49']],
                'area50' => [$region, $area3],
                'area50-house' => [$region, $area3, ['kind' => 'locality', 'externalId' => 'village-area50', 'name' => 'Село района 50']],
                'village48', 'district-house' => [$region, $area, $village],
                'other-village-house' => [$region, $area, ['kind' => 'locality', 'externalId' => 'village49', 'name' => 'Другое село']],
                default => [$region, $city],
            };

            $municipalPath = null;
            if (in_array($id, ['mun48', 'mun-city48', 'mun-house'], true)) {
                $municipalPath = [
                    [...$region, 'parentExternalId' => null],
                    [...$municipality, 'kind' => 'municipality', 'parentExternalId' => 'region48', 'oktmoCode' => '01234567'],
                ];
                if ($id !== 'mun48') {
                    $municipalPath[] = [...$municipalCity, 'parentExternalId' => 'mun48'];
                }
                if ($id === 'mun-house') {
                    $municipalPath[] = [...$target, 'parentExternalId' => 'mun-city48'];
                }
            }

            return Http::response(['target' => $target, 'path' => $path, 'label' => 'Липецкая область, Липецк, д. 10',
                'municipalPath' => $municipalPath]);
        });
    }

    private function warehouse(array $profile = [], float $quantity = 5, array $attributes = []): Warehouse
    {
        $warehouse = Warehouse::create(array_merge(['name' => 'Склад', 'stock_mode' => 'quantity',
            'latitude' => 52.6, 'longitude' => 39.6, 'processing_days_min' => 1, 'processing_days_max' => 2], $attributes));
        $warehouse->productStocks()->create(['product_id' => $this->product->id, 'quantity' => $quantity]);
        $warehouse->deliveryProfiles()->create(array_merge([
            'name' => 'Область', 'coverage_type' => 'locations', 'base_price' => 1500,
            'delivery_days_min' => 2, 'delivery_days_max' => 4,
            'directory_territories' => [['region_id' => 'region48']],
        ], $profile));

        return $warehouse;
    }

    private function quote(string $id = 'house', int $quantity = 2): array
    {
        return app(WarehouseDeliveryQuote::class)->calculate($id, [['product_id' => $this->product->id, 'quantity' => $quantity]]);
    }

    public function test_embedded_diagnostics_calculates_only_current_warehouse_without_reserving(): void
    {
        \Spatie\Permission\Models\Role::findOrCreate('super_admin', 'web');
        $user = User::factory()->create();
        $user->assignRole('super_admin');
        $this->actingAs($user);
        $expensive = $this->warehouse(['base_price' => 2500], 3, ['name' => 'Проверяемый склад']);
        $cheap = $this->warehouse(['base_price' => 500], 10, ['name' => 'Дешёвый склад']);
        $orders = Order::count();
        $holds = \Illuminate\Support\Facades\DB::table('cart_stock_reservations')->count();
        $stocks = \Illuminate\Support\Facades\DB::table('product_warehouse_stocks')->orderBy('id')->get()->toArray();

        $this->assertSame($cheap->id, $this->quote()['selected']['warehouse_id']);
        $component = \Livewire\Livewire::test(\App\Livewire\Shipping\WarehouseDeliveryDiagnostics::class, ['warehouseId' => $expensive->id])
            ->assertSet('warehouseContext', $expensive->id)
            ->set('productId', (string) $this->product->id)
            ->set('destinationId', 'house')
            ->set('quantity', 2)
            ->call('calculate')->assertHasNoErrors()
            ->assertSet('result.selected', 'Проверяемый склад')
            ->assertSet('result.options.0.price', 2500.0)
            ->assertSet('result.options.0.min', 3)
            ->assertSet('result.options.0.max', 6)
            ->assertSee('Проверяемый склад')
            ->assertDontSee('Дешёвый склад');

        $component->set('quantity', 4)->assertSet('result', [])
            ->call('calculate')->assertHasNoErrors()
            ->assertSet('result.selected', null)->assertSet('result.options', [])
            ->assertSee('Этот склад не обеспечивает');
        $this->assertSame($cheap->id, $this->quote(quantity: 4)['selected']['warehouse_id']);
        $this->assertSame($orders, Order::count());
        $this->assertSame($holds, \Illuminate\Support\Facades\DB::table('cart_stock_reservations')->count());
        $this->assertEquals($stocks, \Illuminate\Support\Facades\DB::table('product_warehouse_stocks')->orderBy('id')->get()->toArray());
    }

    public function test_warehouse_diagnostic_respects_exclusions_and_individual_confirmation(): void
    {
        $blocked = $this->warehouse(['territory_overrides' => [
            ['mode' => 'disabled', 'territories' => [['region_id' => 'region48', 'municipality_id' => 'area48']]],
        ]], 5);
        $other = $this->warehouse(['base_price' => 500], 10);
        $service = app(WarehouseDeliveryQuote::class);
        $lines = [['product_id' => $this->product->id, 'quantity' => 2]];
        $quote = $service->calculate('district-house', $lines, selection: ['preview' => true, 'allow_multi_warehouse' => true], diagnosticWarehouseId: $blocked->id);
        $this->assertFalse($quote['available']);
        $this->assertSame('Доставка с этого склада запрещена настройками.', $quote['reason']);
        $this->assertSame($other->id, $this->quote('district-house')['selected']['warehouse_id']);
        $remote = $service->calculate('outside', $lines, selection: ['preview' => true], diagnosticWarehouseId: $blocked->id);
        $this->assertSame($blocked->id, $remote['selected']['warehouse_id']);
        $this->assertSame('other_region', $remote['selected']['mode']);
        $this->assertNull($remote['selected']['total_fulfillment_cost']);
        $this->assertNull($remote['selected']['delivery_days_min']);
        $this->assertSame([], $remote['pickup']);
        $this->expectException(\InvalidArgumentException::class);
        $service->calculate('house', $lines, diagnosticWarehouseId: $blocked->id);
    }

    public function test_regional_priority_falls_back_to_central_and_ignores_physical_preparation(): void
    {
        $near = $this->warehouse(['base_price' => 4000], 3, ['name' => 'Ближний склад']);
        $central = $this->warehouse(['base_price' => 1000], 10, ['name' => 'ЦС']);
        $zone = \App\Models\Shipping\DeliveryZone::create([
            'name' => 'Регион', 'is_active' => true,
            'directory_territories' => [['region_id' => 'region48']],
            'warehouse_priorities' => [['warehouse_id' => $near->id], ['warehouse_id' => $central->id]],
        ]);
        foreach ([$near, $central] as $warehouse) {
            $warehouse->deliveryProfiles()->first()->update(['delivery_zone_id' => $zone->id]);
        }

        $quote = $this->quote()['selected'];
        $this->assertSame($near->id, $quote['warehouse_id']);
        $this->assertSame(2, $quote['delivery_days_min']);
        $this->assertSame(4, $quote['delivery_days_max']);
        $this->assertSame(0, $quote['processing_days_min']);
        $this->assertSame($central->id, $this->quote(quantity: 5)['selected']['warehouse_id']);

        $destination = app(\App\Services\Shipping\WarehouseCoverage::class)->destination(null, [
            'path' => [['kind' => 'region', 'externalId' => 'region48']],
        ]);
        $sources = app(\App\Services\Shipping\FulfillmentSourceResolver::class)->resolve($this->product, $destination);
        $this->assertSame($near->id, $sources->first()['warehouse_id']);
        // Резерв заказа меняется складским сервисом, не через массовое заполнение модели.
        $stock = $near->productStocks()->firstOrFail();
        $stock->forceFill(['reserved_quantity' => 3])->save();
        $this->assertSame(3, (int) $stock->fresh()->reserved_quantity);
        $this->assertSame($central->id, $this->quote()['selected']['warehouse_id']);
        $this->assertSame($central->id, app(\App\Services\Shipping\FulfillmentSourceResolver::class)->resolve($this->product, $destination)->first()['warehouse_id']);
    }

    public function test_city_direction_overrides_region_and_inherits_source_priority(): void
    {
        $warehouse = $this->warehouse();
        $region = \App\Models\Shipping\DeliveryZone::create([
            'name' => 'Область', 'is_active' => true, 'priority' => 1,
            'directory_territories' => [['region_id' => 'region48']],
            'warehouse_priorities' => [['warehouse_id' => $warehouse->id]],
        ]);
        $city = \App\Models\Shipping\DeliveryZone::create([
            'name' => 'Город', 'is_active' => true, 'priority' => 999,
            'directory_territories' => [['region_id' => 'region48', 'locality_id' => 'city48']],
            'warehouse_priorities' => [],
        ]);
        $warehouse->deliveryProfiles()->first()->update(['delivery_zone_id' => $region->id, 'priority' => 1]);
        $profile = $warehouse->deliveryProfiles()->create([
            'name' => 'Городской тариф', 'coverage_type' => 'locations', 'delivery_zone_id' => $city->id,
            'priority' => 999, 'base_price' => 600, 'delivery_days_min' => 1, 'delivery_days_max' => 2,
        ]);
        $quote = $this->quote()['selected'];
        $this->assertSame($profile->id, $quote['profile_id']);
        $this->assertSame(600.0, $quote['delivery_cost']);
        $fingerprint = $quote['profile_fingerprint'];
        $city->update(['is_active' => false]);
        $this->assertNotSame($fingerprint, app(\App\Services\Shipping\DeliveryProfileFingerprint::class)->make($profile->fresh()));
        $this->assertSame(1500.0, $this->quote()['selected']['delivery_cost']);
    }

    public function test_shared_service_profile_and_factory_lead_time_are_used(): void
    {
        $warehouse = $this->warehouse(attributes: ['source_type' => 'manufacturer', 'stock_mode' => 'availability']);
        $warehouse->productAvailabilities()->create([
            'product_id' => $this->product->id, 'available_to_order' => true,
            'processing_days_min' => 10, 'processing_days_max' => 14,
        ]);
        $zone = \App\Models\Shipping\DeliveryZone::create([
            'name' => 'Область', 'is_active' => true,
            'directory_territories' => [['region_id' => 'region48']],
            'warehouse_priorities' => [['warehouse_id' => $warehouse->id]],
        ]);
        $services = \App\Models\Shipping\DeliveryServiceProfile::create([
            'name' => 'Сборка', 'is_active' => true,
            'service_tariffs' => ['assembly_price' => 500, 'requires_assembly' => true],
        ]);
        $profile = $warehouse->deliveryProfiles()->first();
        $profile->update(['delivery_zone_id' => $zone->id, 'delivery_service_profile_id' => $services->id]);
        $quote = $this->quote()['selected'];
        $this->assertSame(12, $quote['delivery_days_min']);
        $this->assertSame(18, $quote['delivery_days_max']);
        $this->assertSame(500.0, $quote['assembly_cost']);
        $services->update(['service_tariffs' => ['assembly_price' => 800, 'requires_assembly' => true]]);
        $this->assertNotSame($quote['profile_fingerprint'], app(\App\Services\Shipping\DeliveryProfileFingerprint::class)->make($profile->fresh()));
        $this->assertSame(800.0, $this->quote()['selected']['assembly_cost']);
        $services->update(['is_active' => false]);
        $this->assertFalse($this->quote()['available']);
    }

    public function test_changed_shared_conditions_reject_reservation_without_stock_changes(): void
    {
        $warehouse = $this->warehouse();
        $zone = \App\Models\Shipping\DeliveryZone::create([
            'name' => 'Область', 'is_active' => true,
            'directory_territories' => [['region_id' => 'region48']],
            'warehouse_priorities' => [['warehouse_id' => $warehouse->id]],
        ]);
        $services = \App\Models\Shipping\DeliveryServiceProfile::create([
            'name' => 'Услуги', 'is_active' => true, 'service_tariffs' => ['assembly_price' => 500],
        ]);
        $warehouse->deliveryProfiles()->firstOrFail()->update([
            'delivery_zone_id' => $zone->id, 'delivery_service_profile_id' => $services->id,
        ]);

        foreach ([$zone, $services] as $setting) {
            $selected = $this->quote()['selected'];
            $order = Order::factory()->create(['fulfillment_snapshot' => $selected]);
            $setting->update(['name' => $setting->name.' (обновлено)']);
            try {
                \Illuminate\Support\Facades\DB::transaction(fn () => app(WarehouseOrderStock::class)->reserve($order));
                $this->fail('Изменение общих условий должно потребовать пересчёта.');
            } catch (\Illuminate\Validation\ValidationException $error) {
                $this->assertArrayHasKey('delivery', $error->errors());
            }
            $stock = $warehouse->productStocks()->firstOrFail();
            $this->assertSame(5.0, $stock->quantity);
            $this->assertSame(0, (int) $stock->reserved_quantity);
            $this->assertArrayNotHasKey('stock_state', $order->fresh()->fulfillment_snapshot);
        }
    }

    public function test_municipal_and_locality_rules_override_only_set_fields(): void
    {
        $warehouse = $this->warehouse();
        $profile = $warehouse->deliveryProfiles()->firstOrFail();
        $profile->update(['territory_overrides' => [
            ['mode' => 'override', 'territories' => [['region_id' => 'region48', 'municipality_id' => 'area48']], 'base_price' => 0],
            ['mode' => 'override', 'territories' => [['region_id' => 'region48', 'municipality_id' => 'area48', 'locality_id' => 'village48']],
                'delivery_days_min' => 5, 'delivery_days_max' => 7],
        ]]);
        $selected = $this->quote('district-house')['selected'];
        $this->assertSame(0.0, $selected['transport_cost']);
        $this->assertSame(5, $selected['transit_days_min']);
        $this->assertSame(7, $selected['transit_days_max']);
        $otherVillage = $this->quote('other-village-house')['selected'];
        $this->assertSame(0.0, $otherVillage['transport_cost']);
        $this->assertSame(2, $otherVillage['transit_days_min']);
        $this->assertSame(4, $otherVillage['transit_days_max']);
        $this->assertSame(1500.0, $this->quote()['selected']['transport_cost']);
        $this->assertSame(2, $this->quote()['selected']['transit_days_min']);
        $this->assertSame($selected['profile_fingerprint'], app(\App\Services\Shipping\DeliveryProfileFingerprint::class)->make($profile->fresh()));
        $destination = app(\App\Services\Shipping\WarehouseCoverage::class)->destination(null,
            app(\App\Services\Address\AddressDirectoryClient::class)->hierarchy('district-house'));
        $source = app(\App\Services\Shipping\FulfillmentSourceResolver::class)->resolve($this->product, $destination)->first();
        $this->assertSame(0.0, $source['base_price']);
        $this->assertSame(5, $source['delivery_days_min']);
        $this->assertSame(1500.0, (float) $profile->fresh()->base_price);

        $order = Order::factory()->create(['fulfillment_snapshot' => $selected]);
        $rules = $profile->territory_overrides;
        $rules[0]['base_price'] = 999;
        $profile->update(['territory_overrides' => $rules]);
        try {
            \Illuminate\Support\Facades\DB::transaction(fn () => app(WarehouseOrderStock::class)->reserve($order));
            $this->fail('Изменение исключения должно отменить старый расчёт.');
        } catch (\Illuminate\Validation\ValidationException $error) {
            $this->assertArrayHasKey('delivery', $error->errors());
        }
        $this->assertSame(5.0, $warehouse->productStocks()->firstOrFail()->quantity);
    }

    public function test_direction_exclusion_cannot_fall_back_to_another_profile_or_remote_delivery_from_same_warehouse(): void
    {
        $warehouse = $this->warehouse();
        $profile = $warehouse->deliveryProfiles()->firstOrFail();
        $profile->update(['territory_overrides' => [
            ['mode' => 'disabled', 'territories' => [['region_id' => 'region48', 'municipality_id' => 'area48']]],
        ]]);
        $warehouse->deliveryProfiles()->create([
            'name' => 'Другое направление', 'coverage_type' => 'locations', 'base_price' => 100,
            'delivery_days_min' => 1, 'delivery_days_max' => 2,
            'directory_territories' => [['region_id' => 'region48']],
        ]);
        $this->assertFalse($this->quote('district-house')['available']);
        $this->assertTrue($this->quote()['available']);
        $alternative = $this->warehouse(['base_price' => 5000], 5, ['name' => 'Другой склад']);
        $this->assertSame($alternative->id, $this->quote('district-house')['selected']['warehouse_id']);
    }

    public function test_global_exclusion_blocks_all_warehouses_and_rejects_stale_order_reservation(): void
    {
        $warehouse = $this->warehouse();
        $this->warehouse(['base_price' => 2000], 5, ['name' => 'Резерв']);
        $quote = $this->quote('district-house');
        $selected = $quote['selected'];
        $selected['address_directory'] = app(\App\Services\Address\FulfillmentAddress::class)->snapshot($quote['address']['address_snapshot']);
        $order = Order::factory()->create(['fulfillment_snapshot' => $selected]);
        $zone = \App\Models\Shipping\DeliveryZone::create([
            'name' => 'Глобальный запрет', 'is_active' => true, 'blocks_delivery' => true,
            'directory_territories' => [['region_id' => 'region48', 'municipality_id' => 'area48']],
        ]);
        $this->assertFalse($this->quote('district-house')['available']);
        $this->assertTrue($this->quote()['available']);
        try {
            \Illuminate\Support\Facades\DB::transaction(fn () => app(WarehouseOrderStock::class)->reserve($order));
            $this->fail('Глобальный запрет не должен обходиться старым расчётом.');
        } catch (\Illuminate\Validation\ValidationException $error) {
            $this->assertArrayHasKey('delivery', $error->errors());
        }
        $this->assertSame(5.0, $warehouse->productStocks()->firstOrFail()->quantity);
        $zone->update(['is_active' => false]);
        $this->assertTrue($this->quote('district-house')['available']);
    }

    public function test_inherited_range_is_validated_when_saving_overrides(): void
    {
        $profile = $this->warehouse()->deliveryProfiles()->firstOrFail();
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $profile->update(['territory_overrides' => [
            ['mode' => 'override', 'territories' => [['region_id' => 'region48', 'municipality_id' => 'area48']],
                'delivery_days_min' => 10],
        ]]);
    }

    private function boundaryCollection(string $id = 'area48'): array
    {
        return [
            'type' => 'FeatureCollection', 'features' => [[
                'type' => 'Feature', 'properties' => ['externalId' => $id],
                'geometry' => ['type' => 'Polygon', 'coordinates' => [[[39, 52], [40, 52], [40, 53], [39, 52]]]],
            ]],
        ];
    }

    public function test_boundary_preview_does_not_write_and_import_is_scoped_to_region(): void
    {
        $directory = app(\App\Services\Shipping\DeliveryBoundaryDirectory::class);
        $date = now()->toDateString();
        $result = $directory->import('region48', $this->boundaryCollection(), 'Тестовый набор', $date);
        $this->assertTrue($result['preview']);
        $this->assertDatabaseCount('delivery_territory_boundaries', 0);
        $directory->import('region48', $this->boundaryCollection(), 'Тестовый набор', $date, false);
        $this->assertDatabaseHas('delivery_territory_boundaries', ['external_id' => 'area48', 'region_external_id' => 'region48']);
        $this->assertArrayHasKey('area48', $directory->options('region48'));
        $this->assertSame([], $directory->options('other-region'));
        $this->assertSame([], app(\App\Services\Shipping\DeliveryCoverageMap::class)->region('other-region')['features']);
        try {
            $directory->import('region48', $this->boundaryCollection('city48'), 'Тестовый набор', $date, false);
            $this->fail('Населённый пункт нельзя выдавать за муниципальную границу.');
        } catch (\Illuminate\Validation\ValidationException $error) {
            $this->assertArrayHasKey('geometry', $error->errors());
        }
        $this->assertDatabaseHas('delivery_territory_boundaries', ['external_id' => 'area48']);
    }

    public function test_invalid_boundary_geometry_does_not_replace_snapshot(): void
    {
        $directory = app(\App\Services\Shipping\DeliveryBoundaryDirectory::class);
        $date = now()->toDateString();
        $directory->import('region48', $this->boundaryCollection(), 'Тестовый набор', $date, false);
        $bad = $this->boundaryCollection();
        $bad['features'][0]['geometry']['coordinates'][0][1] = [181, 52];
        try {
            $directory->import('region48', $bad, 'Другой набор', $date, false);
            $this->fail('Координаты вне WGS84 должны быть отклонены.');
        } catch (\Illuminate\Validation\ValidationException $error) {
            $this->assertArrayHasKey('geometry', $error->errors());
        }
        $this->assertDatabaseHas('delivery_territory_boundaries', ['external_id' => 'area48', 'source' => 'Тестовый набор']);
    }

    public function test_map_uses_same_territorial_rules_as_delivery_quote(): void
    {
        $warehouse = $this->warehouse();
        $profile = $warehouse->deliveryProfiles()->firstOrFail();
        $profile->update(['territory_overrides' => [
            ['mode' => 'override', 'territories' => [['region_id' => 'region48', 'municipality_id' => 'area48']], 'base_price' => 2100, 'delivery_days_min' => 3],
        ]]);
        app(\App\Services\Shipping\DeliveryBoundaryDirectory::class)->import(
            'region48', $this->boundaryCollection(), 'Тестовый набор', now()->toDateString(), false
        );
        $map = app(\App\Services\Shipping\DeliveryCoverageMap::class);
        $properties = $map->region('region48', $warehouse->id)['features'][0]['properties'];
        $this->assertSame('configured', $properties['status']);
        $this->assertSame($this->quote('district-house')['selected']['transport_cost'], $properties['selected']['price']);
        $this->assertSame(3, $properties['selected']['days_min']);
        $this->assertContains('base_price', $properties['selected']['override_fields']);
        $this->assertStringStartsWith('Исключение:', $properties['selected']['rule_sources']['base_price']);
        $this->assertStringStartsWith('Базовый профиль:', $properties['selected']['rule_sources']['delivery_days_max']);
        $this->assertSame('no_priority', $map->region('region48')['features'][0]['properties']['status']);
        \App\Models\Shipping\DeliveryZone::create([
            'name' => 'Приоритет района', 'is_active' => true,
            'directory_territories' => [['region_id' => 'region48', 'municipality_id' => 'area48']],
            'warehouse_priorities' => [['warehouse_id' => $warehouse->id]],
        ]);
        $this->assertSame($warehouse->id, $map->region('region48')['features'][0]['properties']['selected']['warehouse_id']);
        $profile->update(['territory_overrides' => [
            ['mode' => 'disabled', 'territories' => [['region_id' => 'region48', 'municipality_id' => 'area48']]],
        ]]);
        $this->assertSame('blocked', $map->region('region48', $warehouse->id)['features'][0]['properties']['status']);
        $this->assertFalse($this->quote('district-house')['available']);
        $profile->update(['territory_overrides' => []]);
        \App\Models\Shipping\DeliveryZone::create([
            'name' => 'Глобальный запрет', 'is_active' => true, 'blocks_delivery' => true,
            'directory_territories' => [['region_id' => 'region48', 'municipality_id' => 'area48']],
        ]);
        $properties = $map->region('region48')['features'][0]['properties'];
        $this->assertTrue($properties['global_block']);
        $this->assertSame('blocked', $properties['status']);
    }

    private function prepareBulkMap(): array
    {
        $warehouse = $this->warehouse();
        $profile = $warehouse->deliveryProfiles()->firstOrFail();
        $collection = $this->boundaryCollection();
        foreach (['area49', 'area50'] as $id) {
            $collection['features'][] = $this->boundaryCollection($id)['features'][0];
        }
        app(\App\Services\Shipping\DeliveryBoundaryDirectory::class)->import(
            'region48', $collection, 'Тестовые границы', now()->toDateString(), false
        );

        return [$warehouse, $profile, [
            'region' => 'region48', 'warehouse' => $warehouse->id, 'profile' => $profile->id,
            'territories' => ['area48', 'area49'], 'mode' => 'override', 'base_price' => 0,
        ]];
    }

    public function test_bulk_map_preview_and_apply_preserve_unselected_and_unspecified_fields(): void
    {
        [$warehouse, $profile, $input] = $this->prepareBulkMap();
        $profile->update(['territory_overrides' => [[
            'mode' => 'override', 'base_price' => 1800, 'delivery_days_min' => 3,
            'territories' => array_map(fn ($id) => ['region_id' => 'region48', 'municipality_id' => $id], ['area48', 'area50']),
        ]]]);
        $original = $profile->fresh()->territory_overrides;
        $editor = app(\App\Services\Shipping\DeliveryMapBulkEditor::class);
        $plan = $editor->preview($input);
        $this->assertSame($original, $profile->fresh()->territory_overrides);
        $this->assertSame(1800.0, $plan['rows'][0]['before']['price']);
        $this->assertSame(0.0, $plan['rows'][0]['after']['price']);
        $this->assertSame(3, $plan['rows'][0]['after']['days_min']);
        $this->assertSame(2, $plan['rows'][1]['after']['days_min']);
        $this->assertSame(2, $editor->apply($input, $plan['token'])['count']);
        $this->assertSame(0.0, $this->quote('district-house')['selected']['transport_cost']);
        $this->assertSame(0.0, $this->quote('area49-house')['selected']['transport_cost']);
        $this->assertSame(1800.0, $this->quote('area50-house')['selected']['transport_cost']);
        $this->assertSame(1500.0, $this->quote()['selected']['transport_cost']);
        $this->assertSame(3, $this->quote('district-house')['selected']['transit_days_min']);
    }

    public function test_bulk_map_disable_and_inherit_are_scoped_to_selected_territories(): void
    {
        [$warehouse, $profile, $input] = $this->prepareBulkMap();
        $editor = app(\App\Services\Shipping\DeliveryMapBulkEditor::class);
        $input['mode'] = 'disabled';
        $plan = $editor->preview($input);
        $this->assertSame('blocked', $plan['rows'][0]['after']['status']);
        $editor->apply($input, $plan['token']);
        $this->assertFalse($this->quote('district-house')['available']);
        $this->assertFalse($this->quote('area49-house')['available']);
        $this->assertTrue($this->quote('area50-house')['available']);
        $input['mode'] = 'inherit';
        $input['territories'] = ['area48'];
        $plan = $editor->preview($input);
        $editor->apply($input, $plan['token']);
        $this->assertTrue($this->quote('district-house')['available']);
        $this->assertFalse($this->quote('area49-house')['available']);
    }

    public function test_bulk_map_rejects_stale_preview_and_modified_input(): void
    {
        [$warehouse, $profile, $input] = $this->prepareBulkMap();
        $editor = app(\App\Services\Shipping\DeliveryMapBulkEditor::class);
        $plan = $editor->preview($input);
        foreach ([['base_price' => 100], ['territories' => ['area50']]] as $change) {
            try {
                $editor->apply(array_replace($input, $change), $plan['token']);
                $this->fail('Изменённый запрос требует нового предпросмотра.');
            } catch (\Illuminate\Validation\ValidationException $error) {
                $this->assertArrayHasKey('territories', $error->errors());
            }
        }
        $profile->update(['base_price' => 2200]);
        try {
            $editor->apply($input, $plan['token']);
            $this->fail('Устаревший предпросмотр не должен сохраняться.');
        } catch (\Illuminate\Validation\ValidationException $error) {
            $this->assertArrayHasKey('territories', $error->errors());
        }
        $this->assertEmpty($profile->fresh()->territory_overrides);
        $this->assertSame(2200.0, (float) $profile->fresh()->base_price);
    }

    public function test_bulk_map_rejects_unimported_territory_and_conflicting_inherited_days(): void
    {
        [$warehouse, $profile, $input] = $this->prepareBulkMap();
        $editor = app(\App\Services\Shipping\DeliveryMapBulkEditor::class);
        foreach ([['territories' => ['area48', 'city48']], ['delivery_days_min' => 10]] as $change) {
            try {
                $editor->preview(array_replace($input, $change));
                $this->fail('Некорректное массовое изменение должно быть отклонено.');
            } catch (\Illuminate\Validation\ValidationException $error) {
                $this->assertNotEmpty($error->errors());
            }
        }
        $this->assertEmpty($profile->fresh()->territory_overrides);
    }

    public function test_independent_municipal_path_applies_rule_without_administrative_membership(): void
    {
        $warehouse = $this->warehouse();
        $profile = $warehouse->deliveryProfiles()->firstOrFail();
        $profile->update(['territory_overrides' => [
            ['mode' => 'override', 'territories' => [['region_id' => 'region48', 'municipality_id' => 'mun48']], 'base_price' => 2100],
            ['mode' => 'override', 'territories' => [['region_id' => 'region48', 'municipality_id' => 'mun48', 'locality_id' => 'mun-city48']], 'delivery_days_min' => 3],
        ]]);
        $this->assertSame('municipality', $profile->fresh()->territory_overrides[0]['territories'][0]['kind']);
        $selected = $this->quote('mun-house')['selected'];
        $this->assertSame(2100.0, $selected['transport_cost']);
        $this->assertSame(3, $selected['transit_days_min']);
        $snapshot = app(\App\Services\Address\AddressDirectoryClient::class)->hierarchy('mun-house');
        $this->assertNotContains('mun48', array_column($snapshot['path'], 'externalId'));
        $saved = app(\App\Services\Address\FulfillmentAddress::class)->snapshot($snapshot);
        $this->assertContains('mun48', array_column($saved['municipalPath'], 'externalId'));
        $destination = app(\App\Services\Shipping\WarehouseCoverage::class)->destination(null, $saved);
        $coverage = app(\App\Services\Shipping\DirectoryCoverage::class);
        $this->assertTrue($coverage->matches($profile->fresh()->territory_overrides[0]['territories'], $destination));
        $this->assertGreaterThan(
            $coverage->specificity($profile->fresh()->territory_overrides[0]['territories'], $destination),
            $coverage->specificity($profile->fresh()->territory_overrides[1]['territories'], $destination)
        );
    }

    public function test_municipal_exclusion_cannot_be_bypassed_by_missing_independent_path(): void
    {
        $this->warehouse();
        \App\Models\Shipping\DeliveryZone::create([
            'name' => 'Запрет округа', 'is_active' => true, 'blocks_delivery' => true,
            'directory_territories' => [['region_id' => 'region48', 'municipality_id' => 'mun48']],
        ]);
        $this->assertFalse($this->quote('mun-house')['available']);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $this->expectExceptionMessage('Не удалось подтвердить муниципальную принадлежность адреса.');
        $this->quote('mun-unknown-house');
    }

    public function test_municipal_path_rejects_broken_parent_and_does_not_infer_membership(): void
    {
        $snapshot = app(\App\Services\Address\AddressDirectoryClient::class)->hierarchy('mun-house');
        $snapshot['municipalPath'][1]['parentExternalId'] = 'incorrect';
        $this->assertNull(\App\Services\Address\AddressHierarchy::municipalPath($snapshot));
        $this->assertArrayNotHasKey('municipalPath', app(\App\Services\Address\FulfillmentAddress::class)->snapshot($snapshot));
        $destination = app(\App\Services\Shipping\WarehouseCoverage::class)->destination(null, $snapshot);
        $this->assertNull($destination['municipalPath']);
    }

    public function test_municipal_oktmo_is_metadata_not_a_delivery_matching_key(): void
    {
        $snapshot = app(\App\Services\Address\AddressDirectoryClient::class)->hierarchy('mun48');
        $this->assertSame('01234567', \App\Services\Address\AddressHierarchy::territoryTarget($snapshot)['oktmoCode']);
        $coverage = app(\App\Services\Shipping\DirectoryCoverage::class);
        $territories = $coverage->verify([['region_id' => 'region48', 'municipality_id' => 'mun48', 'oktmoCode' => '99999999']]);
        $this->assertSame('01234567', $territories[0]['oktmoCode']);
        $house = app(\App\Services\Address\AddressDirectoryClient::class)->hierarchy('mun-house');
        $saved = app(\App\Services\Address\FulfillmentAddress::class)->snapshot($house);
        $this->assertSame('01234567', $saved['municipalPath'][1]['oktmoCode']);
        $destination = app(\App\Services\Shipping\WarehouseCoverage::class)->destination(null, $saved);
        $this->assertTrue($coverage->matches($territories, $destination));
        $this->assertFalse($coverage->matches([[...$territories[0], 'externalId' => 'different-municipality']], $destination));
        foreach ([null, 12345678, '12345678901', '00000000', 'invalid'] as $invalid) {
            $house['municipalPath'][1]['oktmoCode'] = $invalid;
            $this->assertNull(\App\Services\Address\AddressHierarchy::municipalPath($house)[1]['oktmoCode']);
        }
        $house['municipalPath'][1]['oktmoCode'] = '01234567';
        $house['municipalPath'][2]['kind'] = 'settlement';
        $house['municipalPath'][2]['oktmoCode'] = '01234567';
        $normalized = \App\Services\Address\AddressHierarchy::municipalPath($house);
        $this->assertNull($normalized[1]['oktmoCode']);
        $this->assertNull($normalized[2]['oktmoCode']);
    }

    public function test_region_inheritance_price_and_total_days(): void
    {
        $this->warehouse();
        $quote = $this->quote();
        $this->assertTrue($quote['available']);
        $this->assertSame(1500.0, $quote['selected']['delivery_cost']);
        $this->assertSame(3, $quote['selected']['delivery_days_min']);
        $this->assertSame(6, $quote['selected']['delivery_days_max']);
        $this->assertSame(2000.0, $quote['subtotal']);
        $this->assertSame('other_region', $this->quote('outside')['selected']['mode']);
    }

    public function test_quote_is_only_delivery_estimate_and_does_not_offer_bookable_slots(): void
    {
        $this->warehouse();
        $response = $this->postJson('/api/v1/shipping/quote', [
            'directory_external_id' => 'house',
            'items' => [['product_id' => $this->product->id, 'quantity' => 1]],
        ])->assertOk()
            ->assertJsonPath('selected.delivery_schedule.status', 'estimate_only')
            ->assertJsonPath('selected.delivery_schedule.date_selection_enabled', false)
            ->assertJsonPath('selected.delivery_schedule.time_selection_enabled', false)
            ->assertJsonPath('selected.delivery_schedule.confirmation_required', true);

        $this->assertArrayNotHasKey('slots', $response->json('selected'));
        $this->assertSame(3, $response->json('selected.delivery_days_min'));
        $this->assertSame(6, $response->json('selected.delivery_days_max'));
    }

    public function test_quantity_duplicate_lines_and_cheapest_eligible_warehouse(): void
    {
        $this->warehouse(['base_price' => 1], 1);
        $expensive = $this->warehouse(['base_price' => 2000]);
        $cheap = $this->warehouse(['base_price' => 1000]);
        $this->assertSame($cheap->id, $this->quote()['selected']['warehouse_id']);
        $this->assertFalse($this->quote(quantity: 10)['available']);
        $this->assertCount(2, $this->quote()['options']);
        $duplicate = app(WarehouseDeliveryQuote::class)->calculate('house', [
            ['product_id' => $this->product->id, 'quantity' => 3], ['product_id' => $this->product->id, 'quantity' => 3],
        ]);
        $this->assertFalse($duplicate['available']);
    }

    public function test_radius_hybrid_kilometre_price_and_free_threshold(): void
    {
        $warehouse = $this->warehouse(['coverage_type' => 'hybrid', 'radius_km' => 10, 'price_per_km' => 50]);
        $this->assertSame(1500.0, $this->quote()['selected']['delivery_cost']);
        $warehouse->update(['latitude' => 53.6]);
        $this->assertSame('other_region', $this->quote()['selected']['mode']);
        $warehouse->update(['latitude' => 52.61]);
        $this->assertGreaterThan(1500, $this->quote()['selected']['delivery_cost']);
        $warehouse->deliveryProfiles()->first()->update(['free_delivery_threshold' => 2000]);
        $this->assertSame(0.0, $this->quote()['selected']['delivery_cost']);
        $warehouse->update(['latitude' => null, 'longitude' => null]);
        $this->assertSame('other_region', $this->quote()['selected']['mode']);
    }

    public function test_no_silent_split_of_a_cart_between_warehouses(): void
    {
        $first = $this->warehouse();
        $other = Product::factory()->create();
        $second = Warehouse::create(['name' => 'Второй']);
        $second->productStocks()->create(['product_id' => $other->id, 'quantity' => 5]);
        $second->deliveryProfiles()->create(['name' => 'Регион', 'base_price' => 100,
            'delivery_days_min' => 1, 'delivery_days_max' => 2, 'directory_territories' => [['region_id' => 'region48']]]);
        $result = app(WarehouseDeliveryQuote::class)->calculate('house', [
            ['product_id' => $this->product->id, 'quantity' => 1], ['product_id' => $other->id, 'quantity' => 1],
        ]);
        $this->assertFalse($result['available']);
    }

    public function test_checkout_recalculates_cost_reserves_exact_warehouse_and_returns_it_on_cancel_once(): void
    {
        $warehouse = $this->warehouse();
        PaymentMethod::create(['code' => 'card', 'name' => 'Карта', 'is_active' => true, 'is_enabled' => true, 'gateway' => 'manual']);
        $this->postJson('/api/v1/cart', ['product_id' => $this->product->id, 'quantity' => 2])->assertCreated();
        $this->postJson('/api/v1/shipping/quote', ['directory_external_id' => 'house'])->assertOk()
            ->assertJsonPath('selected.warehouse_id', $warehouse->id);
        $response = $this->postJson('/api/v1/orders', [
            'contact_name' => 'Покупатель', 'contact_phone' => '+79991234567', 'contact_email' => 'buyer@example.test',
            'payment_method' => 'card', 'delivery_type' => 'delivery', 'directory_external_id' => 'house',
            'delivery_details' => ['apartment' => '12'],
        ])->assertCreated()->assertJsonPath('order.delivery_cost', 1500)
            ->assertJsonPath('order.fulfillment.warehouse_id', $warehouse->id);
        $order = Order::findOrFail($response->json('order.id'));
        $this->assertSame(5.0, $warehouse->productStocks()->first()->quantity);
        $this->assertSame(2.0, (float) $warehouse->productStocks()->first()->reserved_quantity);
        $this->assertSame('house', $order->address->directory_external_id);
        $this->assertSame('12', $order->address->apartment);
        $this->assertSame(3, $order->delivery_days_min);
        $order->changeStatus(\App\Models\Order\OrderStatus::CANCELLED, 'Проверка возврата');
        app(WarehouseOrderStock::class)->release($order);
        $this->assertSame(5.0, $warehouse->productStocks()->first()->quantity);
    }

    public function test_other_region_warehouse_is_offered_only_without_regional_stock(): void
    {
        $local = $this->warehouse();
        $this->assertNull($this->quote()['selected']['mode'] ?? null);
        $this->getJson('/api/v1/products?directory_external_id=house')->assertJsonPath('data.0.available_to_order', false);
        $local->productStocks()->update(['quantity' => 0]);
        foreach (['Дальний' => 56.0, 'Ближний' => 53.0, 'Без остатка' => 52.7] as $name => $latitude) {
            Warehouse::create(['name' => $name, 'stock_mode' => 'quantity', 'latitude' => $latitude, 'longitude' => 39.6])
                ->productStocks()->create(['product_id' => $this->product->id, 'quantity' => $name === 'Без остатка' ? 1 : 5]);
        }
        $selected = $this->quote()['selected'];
        $this->assertSame(['other_region', 'Ближний', null, null], [$selected['mode'], $selected['warehouse_name'], $selected['delivery_cost'], $selected['delivery_days_min']]);
        $this->assertSame('Срок поставки уточняется', $selected['delivery']['label']);
        $this->getJson('/api/v1/products?directory_external_id=house')
            ->assertJsonPath('data.0.in_stock', false)->assertJsonPath('data.0.available_to_order', true);
    }

    public function test_other_region_order_cannot_be_paid_online(): void
    {
        $warehouse = $this->warehouse(['is_active' => false]);
        PaymentMethod::create(['code' => 'online', 'name' => 'Онлайн', 'is_active' => true, 'is_enabled' => true, 'gateway' => 'raiffeisen_ecom']);
        $this->postJson('/api/v1/cart', ['product_id' => $this->product->id, 'quantity' => 2])->assertCreated();
        $this->postJson('/api/v1/orders', [
            'contact_name' => 'Покупатель', 'contact_phone' => '+79991234567', 'contact_email' => 'buyer@example.test',
            'payment_method' => 'online', 'delivery_type' => 'delivery', 'directory_external_id' => 'house',
        ])->assertUnprocessable()->assertJsonPath('message', 'Онлайн-оплата будет доступна после согласования.');
        $this->assertSame(0, Order::count());
        $this->assertSame(0.0, (float) $warehouse->productStocks()->first()->reserved_quantity);
    }

    public function test_order_is_split_with_outside_warehouse_only_when_multi_warehouse_is_enabled(): void
    {
        $local = $this->warehouse();
        $other = Product::factory()->create(['price' => 500, 'stock' => 20]);
        $remote = Warehouse::create(['name' => 'Чужой', 'stock_mode' => 'quantity', 'latitude' => 53.0, 'longitude' => 39.6]);
        $remote->productStocks()->create(['product_id' => $other->id, 'quantity' => 5]);
        $lines = [['product_id' => $this->product->id, 'quantity' => 1], ['product_id' => $other->id, 'quantity' => 1]];
        $this->assertFalse(app(WarehouseDeliveryQuote::class)->calculate('house', $lines)['available']);

        config(['bundles.multi_warehouse_enabled' => true]);
        $selected = app(WarehouseDeliveryQuote::class)->calculate('house', $lines)['selected'];
        $this->assertSame(['other_region', 'multi', null], [$selected['mode'], $selected['stock_mode'], $selected['total_fulfillment_cost']]);
        $this->assertSame([$local->id, $remote->id], array_column($selected['warehouse_allocations'], 'warehouse_id'));

        PaymentMethod::create(['code' => 'online', 'name' => 'Онлайн', 'is_active' => true, 'is_enabled' => true, 'gateway' => 'raiffeisen_ecom']);
        PaymentMethod::create(['code' => 'cash', 'name' => 'Наличные', 'is_active' => true, 'is_enabled' => true, 'gateway' => 'manual']);
        foreach ($lines as $line) {
            $this->postJson('/api/v1/cart', $line)->assertCreated();
        }
        $order = ['contact_name' => 'Покупатель', 'contact_phone' => '+79991234567', 'contact_email' => 'buyer@example.test',
            'payment_method' => 'online', 'delivery_type' => 'delivery', 'directory_external_id' => 'house'];
        $this->postJson('/api/v1/orders', $order)->assertUnprocessable();
        $this->postJson('/api/v1/orders', [...$order, 'payment_method' => 'cash'])->assertCreated();
        $this->assertSame(0.0, (float) Order::firstOrFail()->delivery_cost);
        $this->assertSame([1.0, 1.0], [(float) $local->productStocks()->first()->reserved_quantity, (float) $remote->productStocks()->first()->reserved_quantity]);
    }

    public function test_quote_does_not_allow_another_users_address(): void
    {
        $owner = User::factory()->create();
        $address = Address::factory()->create(['user_id' => $owner->id, 'directory_external_id' => 'house']);
        $this->actingAs(User::factory()->create())->postJson('/api/v1/shipping/quote', ['address_id' => $address->id])->assertNotFound();
    }

    public function test_fixed_territory_tariff_works_without_coordinates_but_radius_does_not(): void
    {
        $this->mock(\App\Services\Address\BuildingCoordinates::class)->shouldReceive('find')->andReturnNull();
        $warehouse = $this->warehouse();
        $this->assertTrue($this->quote()['available']);
        $warehouse->deliveryProfiles()->first()->update(['coverage_type' => 'radius', 'radius_km' => 100]);
        $this->assertSame('other_region', $this->quote()['selected']['mode']);
    }

    public function test_locality_tariff_priority_and_factory_preparation(): void
    {
        $warehouse = $this->warehouse(['priority' => 200], attributes: ['source_type' => 'manufacturer', 'stock_mode' => 'availability']);
        $warehouse->productAvailabilities()->create(['product_id' => $this->product->id, 'available_to_order' => true,
            'processing_days_min' => 10, 'processing_days_max' => 14]);
        $warehouse->deliveryProfiles()->create(['name' => 'Город', 'priority' => 10, 'base_price' => 500,
            'delivery_days_min' => 1, 'delivery_days_max' => 2,
            'directory_territories' => [['region_id' => 'region48', 'locality_id' => 'city48']]]);
        $result = $this->quote()['selected'];
        $this->assertSame('Город', $result['profile_name']);
        $this->assertSame(500.0, $result['delivery_cost']);
        $this->assertSame(11, $result['delivery_days_min']);
        $this->assertSame(16, $result['delivery_days_max']);
    }

    public function test_inactive_sources_and_profiles_are_not_eligible(): void
    {
        $warehouse = $this->warehouse(attributes: ['is_active' => false]);
        $this->assertFalse($this->quote()['available']);
        $warehouse->update(['is_active' => true]);
        $warehouse->deliveryProfiles()->first()->update(['is_active' => false]);
        $this->assertSame('other_region', $this->quote()['selected']['mode']);
    }

    public function test_changed_stock_cannot_be_reserved_and_transaction_rolls_back(): void
    {
        $warehouse = $this->warehouse();
        $selected = $this->quote()['selected'];
        $order = Order::factory()->create(['fulfillment_snapshot' => $selected]);
        $warehouse->productStocks()->first()->update(['quantity' => 1]);
        try {
            \Illuminate\Support\Facades\DB::transaction(fn () => app(WarehouseOrderStock::class)->reserve($order));
            $this->fail('Insufficient stock must reject reservation.');
        } catch (\Illuminate\Validation\ValidationException $error) {
            $this->assertArrayHasKey('cart', $error->errors());
        }
        $this->assertSame(1.0, $warehouse->productStocks()->first()->quantity);
        $this->assertArrayNotHasKey('stock_state', $order->fresh()->fulfillment_snapshot);
    }

    public function test_changed_tariff_requires_recalculation_before_reservation(): void
    {
        $warehouse = $this->warehouse();
        $selected = $this->quote()['selected'];
        $order = Order::factory()->create(['fulfillment_snapshot' => $selected]);
        $warehouse->deliveryProfiles()->first()->update(['base_price' => 9999]);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        \Illuminate\Support\Facades\DB::transaction(fn () => app(WarehouseOrderStock::class)->reserve($order));
    }

    public function test_classifier_compatibility_matches_codes_not_similar_names(): void
    {
        $coverage = app(\App\Services\Shipping\DirectoryCoverage::class);
        $territories = [['kind' => 'locality', 'externalId' => 'gar-city', 'kladrCode' => '4800000100000']];
        $this->assertTrue($coverage->matches($territories, ['path' => [['kind' => 'locality', 'externalId' => '480000010000000']]]));
        $this->assertFalse($coverage->matches($territories, ['path' => [['kind' => 'locality', 'name' => 'Липецк', 'externalId' => 'other']]]));
    }

    public function test_address_service_outage_is_not_reported_as_no_coverage(): void
    {
        $this->warehouse();
        $this->postJson('/api/v1/cart', ['product_id' => $this->product->id, 'quantity' => 1])->assertCreated();
        Cache::flush();
        Http::swap((new \Illuminate\Http\Client\Factory)->fake(['*' => Http::response([], 503)]));
        $this->postJson('/api/v1/shipping/quote', ['directory_external_id' => 'house'])->assertStatus(503);
    }
}
