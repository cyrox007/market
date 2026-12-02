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
            'processing_days_min' => 1, 'processing_days_max' => 3,
        ])->assertSee('Основное')->assertSee('Адрес')->assertSee('Доставка')
            ->call('create')->assertHasNoFormErrors();
        $warehouse = Warehouse::where('name', 'Воронежский склад')->firstOrFail();
        $this->assertSame('123', $warehouse->address_external_id);
        $this->assertSame('Воронеж, ДОМ 10', $warehouse->address);
        $this->assertSame('warehouse_point', $warehouse->coordinate_precision);
        // Новый физический склад не настраивает срок подготовки в форме.
        $this->assertSame(0, $warehouse->processing_days_min);
        $this->assertSame(0, $warehouse->processing_days_max);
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
        $manager->callTableAction('edit', $profile, data: ['name' => 'Renamed'])->assertHasNoTableActionErrors()
            ->assertDispatched('warehouse-delivery-profiles-changed', warehouseId: $warehouse->id);
        $this->assertIsArray($profile->fresh()->service_tariffs);
        $this->assertNull($profile->fresh()->services_location_id);

        $profile->update(['service_tariffs' => ['assembly_price' => 650]]);
        $manager->callTableAction('edit', $profile->fresh(), data: ['name' => 'New tariffs'])->assertHasNoTableActionErrors();
        $this->assertSame(650, (int) $profile->fresh()->service_tariffs['assembly_price']);
        $manager->callTableAction('edit', $profile->fresh(), data: ['use_profile_tariffs' => false])->assertHasNoTableActionErrors();
        $this->assertIsArray($profile->fresh()->service_tariffs);
        $this->assertNull($profile->fresh()->services_location_id);
    }

    public function test_operator_can_manage_shared_zone_inside_delivery_profile(): void
    {
        Http::fake(['*/address/regions*' => Http::response([
            ['externalId' => 'region48', 'name' => 'Липецкая область', 'label' => 'Липецкая область'],
        ]), '*' => Http::response([
            'target' => ['kind' => 'region', 'externalId' => 'region48', 'name' => 'Липецкая область'],
            'path' => [], 'label' => 'Липецкая область',
        ])]);
        $warehouse = Warehouse::create(['name' => 'Склад']);
        $manager = Livewire::test(\App\Filament\Resources\Shipping\Warehouses\RelationManagers\DeliveryProfilesRelationManager::class, [
            'ownerRecord' => $warehouse, 'pageClass' => EditWarehouse::class,
        ])->mountTableAction('create')->fillForm([
            'name' => 'Липецкое направление', 'coverage_type' => 'locations',
            'base_price' => 1500, 'delivery_days_min' => 2, 'delivery_days_max' => 4,
            'priority' => 100, 'is_active' => true, 'price_per_km' => 0,
        ]);
        $manager->callAction(\Filament\Actions\Testing\TestAction::make('createOption')->schemaComponent('delivery_zone_id'), data: [
            'name' => 'Общая зона', 'priority' => 100,
            'directory_territories' => [['region_id' => 'region48']],
            'warehouse_priorities' => [['warehouse_id' => $warehouse->id]],
        ])->assertHasNoErrors();
        $zone = \App\Models\Shipping\DeliveryZone::where('name', 'Общая зона')->firstOrFail();
        $this->assertFalse($zone->is_active);
        $this->assertSame('region48', $zone->directory_territories[0]['externalId']);
        $manager->assertSchemaStateSet(['delivery_zone_id' => $zone->id])
            ->callAction(\Filament\Actions\Testing\TestAction::make('editOption')->schemaComponent('delivery_zone_id'), data: [
                'name' => 'Обновлённая зона',
            ])->assertHasNoErrors();
        $this->assertSame('Обновлённая зона', $zone->fresh()->name);
        $this->assertSame('region48', $zone->fresh()->directory_territories[0]['externalId']);
        $manager->assertSchemaStateSet(['delivery_zone_id' => $zone->id])
            ->callMountedAction()->assertHasNoErrors();
        $profile = $warehouse->deliveryProfiles()->firstOrFail();
        $this->assertSame($zone->id, $profile->delivery_zone_id);
        $this->assertSame('1500.00', $profile->base_price);
        $this->assertSame(1, \App\Models\Shipping\DeliveryZone::query()->count());
    }

    public function test_inline_zone_actions_respect_shared_zone_policy(): void
    {
        Http::fake(['*' => Http::response([])]);
        $warehouse = Warehouse::create(['name' => 'Склад']);
        \Illuminate\Support\Facades\Gate::before(fn ($user, $ability, $arguments) =>
            $ability === 'create' && ($arguments[0] ?? null) === \App\Models\Shipping\DeliveryZone::class ? false : null);
        $manager = Livewire::test(\App\Filament\Resources\Shipping\Warehouses\RelationManagers\DeliveryProfilesRelationManager::class, [
            'ownerRecord' => $warehouse, 'pageClass' => EditWarehouse::class,
        ])->mountTableAction('create');
        $manager->assertActionHidden(\Filament\Actions\Testing\TestAction::make('createOption')->schemaComponent('delivery_zone_id'));
        $this->assertDatabaseCount('delivery_zones', 0);
    }

    public function test_operator_can_manage_shared_service_profile_inside_delivery_direction(): void
    {
        Http::fake(['*' => Http::response([])]);
        $warehouse = Warehouse::create(['name' => 'Склад']);
        $manager = Livewire::test(\App\Filament\Resources\Shipping\Warehouses\RelationManagers\DeliveryProfilesRelationManager::class, [
            'ownerRecord' => $warehouse, 'pageClass' => EditWarehouse::class,
        ])->mountTableAction('create')->fillForm([
            'name' => 'Направление', 'coverage_type' => 'radius', 'radius_km' => 15,
            'base_price' => 1500, 'delivery_days_min' => 2, 'delivery_days_max' => 4,
            'priority' => 100, 'is_active' => true, 'price_per_km' => 0,
            'service_tariffs' => ['assembly_price' => 900],
        ]);
        $manager->callAction(\Filament\Actions\Testing\TestAction::make('createOption')->schemaComponent('delivery_service_profile_id'), data: [
            'name' => 'Общие услуги',
            'service_tariffs' => ['assembly_price' => 450, 'requires_assembly' => true, 'assembly_days' => 2],
        ])->assertHasNoErrors();
        $shared = \App\Models\Shipping\DeliveryServiceProfile::where('name', 'Общие услуги')->firstOrFail();
        $this->assertFalse($shared->is_active);
        $this->assertSame(450, (int) $shared->service_tariffs['assembly_price']);
        $manager->assertSchemaStateSet(['delivery_service_profile_id' => $shared->id])
            ->callAction(\Filament\Actions\Testing\TestAction::make('editOption')->schemaComponent('delivery_service_profile_id'), data: [
                'name' => 'Обновлённые услуги', 'is_active' => true,
                'service_tariffs' => ['assembly_price' => 650, 'requires_assembly' => true, 'assembly_days' => 2],
            ])->assertHasNoErrors();
        $this->assertSame('Обновлённые услуги', $shared->fresh()->name);
        $this->assertTrue($shared->fresh()->is_active);
        $manager->assertSchemaStateSet(['delivery_service_profile_id' => $shared->id])
            ->callMountedAction()->assertHasNoErrors();
        $direction = $warehouse->deliveryProfiles()->firstOrFail();
        $this->assertSame($shared->id, $direction->delivery_service_profile_id);
        $this->assertSame('1500.00', $direction->base_price);
        $this->assertSame(650, (int) $direction->effectiveServiceTariffs()['assembly_price']);
        $this->assertSame(1, \App\Models\Shipping\DeliveryServiceProfile::query()->count());

        $other = Warehouse::create(['name' => 'Другой склад'])->deliveryProfiles()->create([
            'name' => 'Другой профиль', 'coverage_type' => 'radius', 'radius_km' => 15,
            'base_price' => 2000, 'delivery_days_min' => 1, 'delivery_days_max' => 2,
            'priority' => 100, 'is_active' => true, 'delivery_service_profile_id' => $shared->id,
        ]);
        $this->assertSame(650, (int) $other->effectiveServiceTariffs()['assembly_price']);
        $manager->mountTableAction('edit', $direction)
            ->callAction(\Filament\Actions\Testing\TestAction::make('editOption')->schemaComponent('delivery_service_profile_id'), data: [
                'is_active' => false,
            ])->assertHasNoErrors();
        $this->assertNull($direction->fresh()->effectiveServiceTariffs());
        $this->assertNull($other->fresh()->effectiveServiceTariffs());
    }

    public function test_inline_shared_service_actions_respect_policy_for_non_super_admin(): void
    {
        Http::fake(['*' => Http::response([])]);
        Role::findOrCreate('admin', 'web');
        $user = User::factory()->create();
        $user->assignRole('admin');
        $this->actingAs($user);
        $warehouse = Warehouse::create(['name' => 'Склад']);
        $shared = \App\Models\Shipping\DeliveryServiceProfile::create(['name' => 'Закрытый профиль']);
        \Illuminate\Support\Facades\Gate::before(fn ($user, $ability, $arguments) =>
            ($ability === 'create' && ($arguments[0] ?? null) === \App\Models\Shipping\DeliveryServiceProfile::class)
            || ($ability === 'update' && ($arguments[0] ?? null) instanceof \App\Models\Shipping\DeliveryServiceProfile) ? false : null);
        $this->assertFalse(\Illuminate\Support\Facades\Gate::allows('create', \App\Models\Shipping\DeliveryServiceProfile::class));
        $this->assertFalse(\Illuminate\Support\Facades\Gate::allows('update', $shared));
        Livewire::test(\App\Filament\Resources\Shipping\Warehouses\RelationManagers\DeliveryProfilesRelationManager::class, [
            'ownerRecord' => $warehouse, 'pageClass' => EditWarehouse::class,
        ])->mountTableAction('create')->fillForm(['delivery_service_profile_id' => $shared->id])
            ->assertActionHidden(\Filament\Actions\Testing\TestAction::make('createOption')->schemaComponent('delivery_service_profile_id'))
            ->assertActionHidden(\Filament\Actions\Testing\TestAction::make('editOption')->schemaComponent('delivery_service_profile_id'));
        $this->assertDatabaseCount('delivery_service_profiles', 1);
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
}
