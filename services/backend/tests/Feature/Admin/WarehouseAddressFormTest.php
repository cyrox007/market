<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\Shipping\Warehouses\Pages\CreateWarehouse;
use App\Filament\Resources\Shipping\Warehouses\Pages\EditWarehouse;
use App\Models\Inventory\Warehouse;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class WarehouseAddressFormTest extends TestCase
{
    public function test_selecting_building_clears_previous_required_error_only_for_that_field(): void
    {
        Http::fake(['*' => Http::response([])]);
        $form = Livewire::test(CreateWarehouse::class)
            ->fillForm(['name' => 'Test', 'source_type' => 'physical', 'stock_mode' => 'quantity', 'directory_locality' => 'city'])
            ->call('create')
            ->assertHasFormErrors(['address_external_id' => 'required']);
        $form->set('data.address_external_id', '123')
            ->assertHasNoFormErrors(['address_external_id']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Role::findOrCreate('super_admin', 'web');
        $user = User::factory()->create();
        $user->assignRole('super_admin');
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
        Http::preventStrayRequests();
    }

    public function test_operator_can_save_one_kladr_building_and_warehouse_point(): void
    {
        Http::fake(['*' => Http::response([
            'target' => ['kind' => 'building', 'source' => 'kladr', 'externalId' => '123', 'name' => '1,10'],
            'path' => [['kind' => 'locality', 'externalId' => 'city', 'label' => 'Воронеж']],
            'label' => 'Воронеж, ДОМ 1,10',
        ])]);
        Livewire::test(CreateWarehouse::class)->fillForm([
            'name' => 'Воронежский склад', 'source_type' => 'physical', 'stock_mode' => 'quantity',
            'directory_locality' => 'city', 'address_external_id' => '123::10',
            'latitude' => 51.66, 'longitude' => 39.2,
        ])->assertSee('Основное')->assertSee('Адрес')->assertSee('Доставка')
            ->assertDontSee('Подготовка заказа')
            ->call('create')->assertHasNoFormErrors();
        $warehouse = Warehouse::where('name', 'Воронежский склад')->firstOrFail();
        $this->assertSame('123', $warehouse->address_external_id);
        $this->assertSame('Воронеж, ДОМ 10', $warehouse->address);
        $this->assertSame('warehouse_point', $warehouse->coordinate_precision);
    }

    public function test_pending_warehouse_records_stock_only_until_verified_address(): void
    {
        Http::fake(['*' => Http::response([
            'target' => ['kind' => 'building', 'source' => 'kladr', 'externalId' => '123', 'name' => '12'],
            'path' => [['kind' => 'locality', 'externalId' => 'city', 'label' => 'Synthetic city']],
            'label' => 'Synthetic city, ДОМ 12',
        ])]);
        Livewire::test(CreateWarehouse::class)->fillForm([
            'name' => 'Synthetic pending warehouse', 'source_type' => 'physical', 'stock_mode' => 'quantity',
            'external_id' => 'synthetic-pending-stock', 'address_pending' => true, 'pickup_enabled' => false,
        ])->call('create')->assertHasNoFormErrors();
        $warehouse = Warehouse::where('external_id', 'synthetic-pending-stock')->firstOrFail();
        $this->assertTrue($warehouse->addressPending());
        $this->assertNull($warehouse->address);
        $this->assertNull($warehouse->latitude);
        $this->assertFalse($warehouse->pickup_enabled);
        $this->assertFalse(app(\App\Services\Shipping\PickupReadiness::class)->ready($warehouse));
        Livewire::test(EditWarehouse::class, ['record' => $warehouse->getRouteKey()])
            ->assertFormSet(['address_pending' => true])
            ->fillForm(['pickup_enabled' => true])->call('save')->assertHasErrors(['data.address_pending']);
        $this->assertFalse($warehouse->fresh()->pickup_enabled);
        $manager = Livewire::test(\App\Filament\Resources\Shipping\Warehouses\RelationManagers\DeliveryProfilesRelationManager::class, [
            'ownerRecord' => $warehouse, 'pageClass' => EditWarehouse::class,
        ]);
        try {
            $manager->instance()->tariffData(['name' => 'Forbidden delivery']);
            $this->fail('Admin profile mutation must reject a pending warehouse.');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->addToAssertionCount(1);
        }
        try {
            $warehouse->deliveryProfiles()->create(['name' => 'Forbidden direct profile', 'coverage_type' => 'locations',
                'base_price' => 100, 'delivery_days_min' => 1, 'delivery_days_max' => 2]);
            $this->fail('Direct profile creation must reject a pending warehouse.');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->addToAssertionCount(1);
        }
        $this->assertFalse($warehouse->deliveryProfiles()->exists());
        Livewire::test(EditWarehouse::class, ['record' => $warehouse->getRouteKey()])
            ->fillForm(['directory_locality' => 'city', 'address_external_id' => '123::12', 'latitude' => 51.2, 'longitude' => 39.3])
            ->call('save')->assertHasNoFormErrors();
        $this->assertFalse($warehouse->fresh()->addressPending());
        $this->assertSame('Synthetic city, ДОМ 12', $warehouse->fresh()->address);
        $this->assertFalse($warehouse->fresh()->pickup_enabled, 'Pickup requires separate activation.');
    }

    public function test_manual_building_preserves_verified_street_and_can_return_to_directory(): void
    {
        $region = ['kind' => 'region', 'source' => 'kladr', 'externalId' => '9900000000000', 'label' => 'Тестовая область'];
        $city = ['kind' => 'locality', 'source' => 'kladr', 'externalId' => '9900100000000', 'label' => 'Тестовый город'];
        $street = ['kind' => 'street', 'source' => 'kladr', 'externalId' => '99001000000000100', 'label' => 'ул. Тестовая'];
        $building = ['kind' => 'building', 'source' => 'kladr', 'externalId' => '9900100000000010001', 'name' => '12'];
        Http::fake([
            '*/hierarchy/99001000000000100' => Http::response(['target' => $street, 'path' => [$region, $city], 'label' => 'Тестовая область, Тестовый город, ул. Тестовая']),
            '*/hierarchy/9900100000000010001' => Http::response(['target' => $building, 'path' => [$region, $city, $street], 'label' => 'Тестовая область, Тестовый город, ул. Тестовая, д. 12']),
            '*' => Http::response([]),
        ]);
        Livewire::test(CreateWarehouse::class)->fillForm([
            'name' => 'Synthetic manual warehouse', 'source_type' => 'physical', 'stock_mode' => 'quantity',
            'directory_region' => $region['externalId'], 'directory_locality' => $city['externalId'],
            'directory_street' => $street['externalId'],
            'manual_address' => ['number' => '14Б', 'latitude' => 51.1234567, 'longitude' => 39.7654321, 'confirmed' => true],
        ])->set('data.address_external_id', null)->set('data.physical_site_id', null)
            ->set('data.directory_street', (int) $street['externalId'])
            ->assertFormSet(['manual_address.number' => '14Б', 'manual_address.confirmed' => true,
                'manual_address.latitude' => 51.1234567, 'manual_address.longitude' => 39.7654321])
            ->call('create')->assertHasNoFormErrors();
        $warehouse = Warehouse::where('name', 'Synthetic manual warehouse')->firstOrFail();
        $pending = Warehouse::create(['name' => 'Pending manual transition', 'source_type' => 'physical',
            'stock_mode' => 'quantity', 'is_active' => true, 'pickup_enabled' => false,
            'meta' => ['address_pending' => true, 'import_note' => 'retain']]);
        $product = \App\Models\Product\Product::factory()->create();
        $pending->productStocks()->create(['product_id' => $product->id, 'quantity' => 3]);
        $input = ['directory_region' => $region['externalId'], 'directory_locality' => $city['externalId'],
            'directory_street' => $street['externalId'],
            'manual_address' => ['number' => '14Б', 'latitude' => 51.1234567, 'longitude' => 39.7654321, 'confirmed' => true]];
        $invalid = $input;
        $invalid['manual_address']['confirmed'] = false;
        Livewire::test(EditWarehouse::class, ['record' => $pending->getRouteKey()])
            ->fillForm($invalid)->call('save')->assertHasErrors(['data.manual_address.number']);
        $this->assertTrue($pending->fresh()->addressPending());
        Livewire::test(EditWarehouse::class, ['record' => $pending->getRouteKey()])
            ->assertFormSet(['address_pending' => true])->fillForm($input)
            ->call('save')->assertHasNoFormErrors();
        $pending->refresh();
        $this->assertFalse($pending->addressPending());
        $this->assertFalse($pending->pickup_enabled);
        $this->assertSame('retain', $pending->meta['import_note']);
        $this->assertSame($warehouse->address, $pending->address);
        $this->assertEquals(3, $pending->productStocks()->first()->quantity);
        $this->assertSame('Тестовая область, Тестовый город, ул. Тестовая, д. 14Б', $warehouse->address);
        $this->assertNull($warehouse->address_external_id);
        $this->assertNull($warehouse->gar_guid);
        $this->assertNull($warehouse->kladr_code);
        $snapshot = app(\App\Services\Address\FulfillmentAddress::class)->snapshot($warehouse->address_snapshot);
        $this->assertSame(51.1234567, $snapshot['latitude']);
        $this->assertSame('manual_building', $snapshot['source']);
        $this->assertSame([
            'addressGarGuid' => null, 'addressBuildingKladrCode' => null,
            'addressKladrCode' => $street['externalId'], 'addressKladrLevel' => 'street',
        ], app(\App\Services\Address\FulfillmentAddress::class)->integrationCodes($snapshot));
        $reordered = $warehouse->address_snapshot;
        $reordered['manualSelection'] = array_reverse($reordered['manualSelection'], true);
        $warehouse->update(['address_snapshot' => $reordered]);
        $hours = [['day' => 1, 'is_closed' => false, 'intervals' => [['opens' => '09:00', 'closes' => '17:30']]]];
        Livewire::test(EditWarehouse::class, ['record' => $warehouse->getRouteKey()])
            ->assertFormSet(['manual_address.number' => '14Б', 'directory_street' => $street['externalId'], 'manual_address.confirmed' => false])
            ->fillForm(['name' => 'Renamed manual warehouse', 'pickup_enabled' => true, 'pickup_opening_hours' => $hours])
            ->call('save')->assertHasNoFormErrors();
        $warehouse->refresh();
        $this->assertSame('Тестовая область, Тестовый город, ул. Тестовая, д. 14Б', $warehouse->address);
        $this->assertSame($reordered, $warehouse->address_snapshot);
        $this->assertTrue($warehouse->pickup_enabled);
        $this->assertSame($hours, $warehouse->pickup_opening_hours);
        Livewire::test(EditWarehouse::class, ['record' => $warehouse->getRouteKey()])
            ->fillForm(['manual_address.number' => null, 'address_external_id' => $building['externalId'].'::12',
                'latitude' => 51.2234567, 'longitude' => 39.8654321])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame($building['externalId'], $warehouse->fresh()->address_external_id);
        $this->assertSame($building['externalId'], $warehouse->fresh()->kladr_code);
    }

    public function test_operator_can_configure_warehouse_pickup_schedule_in_existing_form(): void
    {
        Http::fake(['*' => Http::response([
            'target'=>['kind'=>'building','source'=>'kladr','externalId'=>'123','name'=>'1,10'],
            'path'=>[['kind'=>'locality','externalId'=>'city','label'=>'Synthetic city']],
            'label'=>'Synthetic city, ДОМ 1,10',
        ])]);
        $hours=[['day'=>1,'is_closed'=>false,'intervals'=>[['opens'=>'09:00','closes'=>'18:00']]],
            ['day'=>6,'is_closed'=>true,'intervals'=>[]],['day'=>7,'is_closed'=>true,'intervals'=>[]]];
        $exceptions=[['date'=>'2027-01-01','is_closed'=>true,'intervals'=>[]],
            ['date'=>'2027-01-02','is_closed'=>false,'intervals'=>[['opens'=>'10:00','closes'=>'14:00']]]];
        Livewire::test(CreateWarehouse::class)->fillForm([
            'name'=>'Synthetic pickup warehouse','source_type'=>'physical','stock_mode'=>'quantity',
            'directory_locality'=>'city','address_external_id'=>'123::10','latitude'=>51.66,'longitude'=>39.2,
            'pickup_enabled'=>true,'pickup_timezone'=>'Europe/Moscow','pickup_opening_hours'=>$hours,'pickup_opening_exceptions'=>$exceptions,
        ])->assertSee('График самовывоза склада')->assertSee('Праздничные и особые дни')->call('create')->assertHasNoFormErrors();
        $warehouse=Warehouse::where('name','Synthetic pickup warehouse')->firstOrFail();
        $this->assertSame('Europe/Moscow',$warehouse->pickup_timezone);
        $this->assertEquals($hours,$warehouse->pickup_opening_hours);
        $this->assertEquals($exceptions,$warehouse->pickup_opening_exceptions);
        $this->assertTrue($warehouse->pickup_enabled);
    }

    public function test_weekly_schedule_is_visible_as_fixed_days_with_bulk_actions(): void
    {
        Http::fake(['*' => Http::response([])]);
        $component = Livewire::test(CreateWarehouse::class)
            ->assertSee('Пн–Пт рабочие, Сб–Вс выходные')->assertSee('Всю неделю');
        foreach (['Понедельник','Вторник','Среда','Четверг','Пятница','Суббота','Воскресенье'] as $day) {
            $component->assertSee($day);
        }
        $this->assertEmpty($component->get('data.pickup_opening_hours'));
    }

    public function test_saved_address_hydrates_without_hierarchy_request(): void
    {
        Http::fake(['*/directory/*' => Http::response([])]);
        $warehouse = Warehouse::create([
            'name' => 'Склад', 'address_external_id' => '123', 'address' => 'Воронеж, ДОМ 10',
            'address_snapshot' => ['selectionId' => '123::10', 'path' => [
                ['kind' => 'region', 'externalId' => 'region', 'label' => 'Воронежская область'],
                ['kind' => 'locality', 'externalId' => 'city', 'label' => 'Воронеж'],
                ['kind' => 'street', 'externalId' => 'street', 'label' => 'Московский'],
            ]],
        ]);
        Livewire::test(EditWarehouse::class, ['record' => $warehouse->getRouteKey()])
            ->assertSee('Условия доставки пока не настроены')
            ->assertFormSet(['directory_region' => 'region', 'directory_locality' => 'city', 'directory_street' => 'street', 'address_external_id' => '123::10']);
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/hierarchy/'));
    }

    public function test_editing_profile_only_uses_profile_tariffs(): void
    {
        Http::fake(['*' => Http::response([])]);
        $location = \App\Models\Shipping\ShippingLocation::factory()->create(['is_active' => true]);
        $warehouse = Warehouse::create(['name' => 'Склад']);
        $profile = $warehouse->deliveryProfiles()->create([
            'name' => 'Legacy', 'coverage_type' => 'radius', 'radius_km' => 10,
            'services_location_id' => $location->id, 'base_price' => 100,
            'delivery_days_min' => 1, 'delivery_days_max' => 2, 'priority' => 100, 'is_active' => true,
        ]);
        $manager = Livewire::test(\App\Filament\Resources\Shipping\Warehouses\RelationManagers\DeliveryProfilesRelationManager::class, [
            'ownerRecord' => $warehouse, 'pageClass' => EditWarehouse::class,
        ]);
        $manager->callTableAction('edit', $profile, data: ['name' => 'Renamed'])->assertHasNoTableActionErrors();
        $this->assertIsArray($profile->fresh()->service_tariffs);
        $this->assertNull($profile->fresh()->services_location_id);

        $profile->update(['service_tariffs' => ['assembly_price' => 650]]);
        $manager->callTableAction('edit', $profile->fresh(), data: ['name' => 'New tariffs'])->assertHasNoTableActionErrors();
        $this->assertSame(650, (int) $profile->fresh()->service_tariffs['assembly_price']);
        $manager->callTableAction('edit', $profile->fresh(), data: ['use_profile_tariffs' => false])->assertHasNoTableActionErrors();
        $this->assertIsArray($profile->fresh()->service_tariffs);
        $this->assertNull($profile->fresh()->services_location_id);
    }

    public function test_operator_can_create_a_directory_delivery_profile(): void
    {
        Http::fake(['*/address/regions*' => Http::response([
            ['externalId' => 'region48', 'name' => 'Липецкая область', 'label' => 'Липецкая область'],
        ]), '*/address/localities*' => Http::response([
            ['externalId' => 'city48', 'name' => 'Липецк', 'label' => 'Липецкая область, г. Липецк'],
        ]), '*' => Http::response([
            'target' => ['kind' => 'region', 'externalId' => 'region48', 'name' => 'Липецкая область'],
            'path' => [], 'label' => 'Липецкая область',
        ])]);
        $warehouse = Warehouse::create(['name' => 'Склад']);
        Livewire::test(\App\Filament\Resources\Shipping\Warehouses\RelationManagers\DeliveryProfilesRelationManager::class, [
            'ownerRecord' => $warehouse, 'pageClass' => EditWarehouse::class,
        ])->callTableAction('create', data: [
            'name' => 'Липецкое направление', 'coverage_type' => 'locations',
            'directory_territories' => [['region_id' => 'region48', 'locality_id' => null]],
            'base_price' => 1500, 'delivery_days_min' => 2, 'delivery_days_max' => 4,
            'priority' => 100, 'is_active' => true, 'price_per_km' => 0,
            'use_profile_tariffs' => true,
            'service_tariffs' => ['requires_assembly' => true, 'assembly_price' => 450, 'assembly_days' => 2],
        ])->assertHasNoTableActionErrors();
        $profile = $warehouse->deliveryProfiles()->firstOrFail();
        $this->assertSame('region48', $profile->directory_territories[0]['externalId']);
        $this->assertSame('1500.00', $profile->base_price);
        $this->assertSame(450, (int) $profile->service_tariffs['assembly_price']);
        $this->assertTrue((bool) $profile->service_tariffs['requires_assembly']);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/address/localities')
            && $request['parentExternalId'] === 'region48');
    }

    public function test_operator_saves_handling_formulas_in_existing_delivery_profile(): void
    {
        Http::fake(['*' => Http::response([])]);
        $warehouse = Warehouse::create(['name' => 'Склад']);
        $manual = \App\Models\Shipping\DeliveryHandlingType::factory()->create(['requires_floor' => true, 'requires_elevator' => false, 'max_floor' => 20]);
        $lift = \App\Models\Shipping\DeliveryHandlingType::factory()->create(['requires_floor' => false, 'requires_elevator' => true]);
        $profile = $warehouse->deliveryProfiles()->create([
            'name' => 'Тариф', 'coverage_type' => 'radius', 'radius_km' => 10,
            'base_price' => 100, 'delivery_days_min' => 1, 'delivery_days_max' => 2,
        ]);
        $manager = Livewire::test(\App\Filament\Resources\Shipping\Warehouses\RelationManagers\DeliveryProfilesRelationManager::class, [
            'ownerRecord' => $warehouse, 'pageClass' => EditWarehouse::class,
        ]);
        $manager->callTableAction('edit', $profile, data: ['service_tariffs' => ['handling' => [
            ['id' => $manual->id, 'first_floor_price' => 300, 'next_floor_price' => 200],
            ['id' => $lift->id, 'weight_limit_kg' => 50, 'weight_up_to_price' => 300, 'weight_over_price' => 500],
        ]]])->assertHasNoTableActionErrors();
        $tariffs = $profile->fresh()->service_tariffs['handling'];
        $this->assertEquals(200, $tariffs[0]['next_floor_price']);
        $this->assertEquals(50, $tariffs[1]['weight_limit_kg']);
        $this->assertEquals(500, $tariffs[1]['weight_over_price']);
        $manager->callTableAction('edit', $profile->fresh(), data: ['name' => 'Новый тариф'])->assertHasNoTableActionErrors();
        $this->assertEquals($tariffs, $profile->fresh()->service_tariffs['handling']);
    }

    public function test_operator_uploads_a_map_and_picks_zones_for_the_profile(): void
    {
        $square = fn (float $shift) => [[[39.5 + $shift, 52.5], [39.7 + $shift, 52.5], [39.7 + $shift, 52.7], [39.5 + $shift, 52.7], [39.5 + $shift, 52.5]]];
        $map = json_encode(['type' => 'FeatureCollection', 'features' => [
            ['type' => 'Feature', 'properties' => ['description' => 'Город'], 'geometry' => ['type' => 'Polygon', 'coordinates' => $square(0)]],
            ['type' => 'Feature', 'properties' => ['description' => 'Пригород'], 'geometry' => ['type' => 'Polygon', 'coordinates' => $square(1)]],
        ]]);
        $warehouse = Warehouse::create(['name' => 'Склад', 'latitude' => 52.6, 'longitude' => 39.6]);
        $manager = Livewire::test(\App\Filament\Resources\Shipping\Warehouses\RelationManagers\DeliveryProfilesRelationManager::class, [
            'ownerRecord' => $warehouse, 'pageClass' => EditWarehouse::class,
        ]);
        $manager->mountTableAction('create')
            ->setTableActionData(['coverage_type' => 'zone'])
            ->setTableActionData(['map_file' => \Illuminate\Http\UploadedFile::fake()->createWithContent('zones.geojson', $map)])
            ->setTableActionData(['name' => 'Пригород', 'map_selected' => ['1'], 'base_price' => 900,
                'delivery_days_min' => 1, 'delivery_days_max' => 2, 'priority' => 100, 'is_active' => true, 'price_per_km' => 0])
            ->callMountedTableAction()->assertHasNoTableActionErrors();
        $profile = $warehouse->deliveryProfiles()->firstOrFail();
        $this->assertSame('zone', $profile->coverage_type);
        $this->assertSame(['Пригород'], array_column($profile->map_zones, 'name'));
        $manager->callTableAction('edit', $profile, data: ['name' => 'Ближний пригород'])->assertHasNoTableActionErrors();
        $this->assertSame(['Пригород'], array_column($profile->fresh()->map_zones, 'name'));

        $html = view('filament.forms.delivery-zones-map', [
            'getStatePath' => fn () => 'mountedActions.0.data._zones_map', 'warehousePoint' => ['latitude' => 52.6, 'longitude' => 39.6],
        ])->render();
        $this->assertStringContainsString("entangle('mountedActions.0.data.map_candidates')", $html);
        $this->assertStringContainsString("entangle('mountedActions.0.data.map_selected')", $html);
    }
}
