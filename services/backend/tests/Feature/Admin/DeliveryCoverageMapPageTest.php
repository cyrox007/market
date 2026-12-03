<?php

namespace Tests\Feature\Admin;

use App\Filament\Pages\DeliveryCoverageMapPage;
use App\Models\User;
use App\Models\Inventory\Warehouse;
use App\Filament\Pages\DeliveryDiagnosticsPage;
use App\Filament\Resources\Shipping\DeliveryZones\DeliveryZoneResource;
use App\Filament\Resources\Shipping\DeliveryServiceProfiles\DeliveryServiceProfileResource;
use App\Filament\Resources\Shipping\Warehouses\WarehouseResource;
use App\Filament\Resources\Shipping\Warehouses\Pages\ListWarehouses;
use App\Filament\Resources\Shipping\Warehouses\Pages\EditWarehouse;
use App\Filament\Resources\Shipping\Warehouses\Pages\CreateWarehouse;
use App\Livewire\Shipping\WarehouseDeliveryCoverage;
use App\Services\Shipping\DeliveryMapBulkEditor;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DeliveryCoverageMapPageTest extends TestCase
{
    public function test_coverage_map_exposes_loading_and_recovery_even_without_boundaries(): void
    {
        Role::findOrCreate('super_admin', 'web');
        $user = User::factory()->create();
        $user->assignRole('super_admin');
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
        Http::fake(['*' => Http::response([])]);
        $warehouse = Warehouse::create(['name' => 'Склад', 'is_active' => true]);

        foreach ([
            Livewire::test(DeliveryCoverageMapPage::class),
            Livewire::test(WarehouseDeliveryCoverage::class, ['warehouseId' => $warehouse->id]),
        ] as $component) {
            $component->assertSee('Подготовка карты')
                ->assertSee('Повторить загрузку карты')
                ->assertSee('Не удалось загрузить часть подложки OpenStreetMap')
                ->assertSee('Для региона ещё не загружены сопоставленные границы')
                ->assertSeeHtml('x-ref="canvas"');
        }

        $this->assertDatabaseCount('delivery_territory_boundaries', 0);
    }

    public function test_admin_can_render_map_with_no_imported_boundaries(): void
    {
        Role::findOrCreate('super_admin', 'web');
        $user = User::factory()->create();
        $user->assignRole('super_admin');
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
        Http::fake(['*' => Http::response([['kind' => 'region', 'externalId' => 'region48', 'label' => 'Липецкая область']])]);

        Livewire::test(DeliveryCoverageMapPage::class)
            ->assertSee('Карта логистики')
            ->assertSee('Липецкая область')
            ->assertSee('Покрытие и запреты')
            ->call('coverage', 'region48')
            ->assertHasNoErrors();

        $this->assertDatabaseCount('delivery_territory_boundaries', 0);
    }

    public function test_logistics_tools_are_reachable_from_warehouses_without_sidebar_entries(): void
    {
        Role::findOrCreate('super_admin', 'web');
        $user = User::factory()->create();
        $user->assignRole('super_admin');
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
        Http::fake(['*' => Http::response([])]);

        $this->withoutVite();
        $this->assertTrue(WarehouseResource::shouldRegisterNavigation());
        foreach ([DeliveryZoneResource::class, DeliveryServiceProfileResource::class, DeliveryCoverageMapPage::class, DeliveryDiagnosticsPage::class] as $class) {
            $this->assertFalse($class::shouldRegisterNavigation());
            $this->get($class::getUrl())->assertOk()->assertSee('К списку складов');
        }

        Livewire::test(ListWarehouses::class)
            ->assertSee('Настройки доставки')
            ->assertSee('Общие зоны и приоритеты')
            ->assertSee('Общие тарифы услуг')
            ->assertSee('Общее покрытие складов')
            ->assertSee('Проверить доставку');
        $warehouse = Warehouse::create(['name' => 'Активный склад', 'is_active' => true]);
        Livewire::test(EditWarehouse::class, ['record' => $warehouse->getRouteKey()])
            ->assertSee('Карта покрытия доставки')
            ->assertSee('Условия доставки пока не настроены')
            ->assertDontSee('Карта покрытия склада');
        $inactive = Warehouse::create(['name' => 'Неактивный склад', 'is_active' => false]);
        Livewire::test(EditWarehouse::class, ['record' => $inactive->getRouteKey()])
            ->assertDontSee('Карта покрытия доставки');
        Livewire::test(CreateWarehouse::class)->assertDontSee('Карта покрытия доставки');
    }

    public function test_warehouse_map_context_cannot_be_switched_by_livewire_requests(): void
    {
        Role::findOrCreate('super_admin', 'web');
        $user = User::factory()->create();
        $user->assignRole('super_admin');
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
        Http::fake(['*' => Http::response([])]);
        $first = Warehouse::create(['name' => 'Контекстный склад', 'is_active' => true]);
        $second = Warehouse::create(['name' => 'Посторонний склад', 'is_active' => true]);

        $this->withoutVite();
        $this->get(DeliveryCoverageMapPage::getUrl(['warehouse' => $first->id]))
            ->assertOk()->assertSee('К настройкам склада')->assertSee($first->name)
            ->assertDontSee($second->name);
        Livewire::withQueryParams(['warehouse' => (string) $first->id])
            ->test(DeliveryCoverageMapPage::class)
            ->assertSet('warehouseContext', $first->id)
            ->call('coverage', 'region48', $first->id)
            ->assertHasNoErrors()
            ->call('coverage', 'region48', $second->id)
            ->assertForbidden();
        Livewire::withQueryParams(['warehouse' => (string) $first->id])
            ->test(DeliveryCoverageMapPage::class)
            ->call('previewBulk', ['warehouse' => $second->id])
            ->assertForbidden();
        Livewire::withQueryParams(['warehouse' => (string) $first->id])
            ->test(DeliveryCoverageMapPage::class)
            ->call('applyBulk', ['warehouse' => $second->id], 'invalid')
            ->assertForbidden();
    }

    public function test_embedded_map_uses_current_warehouse_for_coverage_and_bulk_operations(): void
    {
        Role::findOrCreate('super_admin', 'web');
        $user = User::factory()->create();
        $user->assignRole('super_admin');
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
        Http::fake(['*' => Http::response([])]);
        $first = Warehouse::create(['name' => 'Встроенный склад', 'is_active' => true]);
        $second = Warehouse::create(['name' => 'Другой склад', 'is_active' => true]);
        $input = ['warehouse' => $first->id, 'region' => 'region48', 'territories' => ['area48']];
        $this->mock(DeliveryMapBulkEditor::class, function ($mock) use ($input): void {
            $mock->shouldReceive('preview')->once()->with($input)->andReturn(['rows' => [], 'token' => 'test-token']);
            $mock->shouldReceive('apply')->once()->with($input, 'test-token')->andReturn(['count' => 1, 'profile' => 'Профиль']);
        });

        Livewire::test(WarehouseDeliveryCoverage::class, ['warehouseId' => $first->id])
            ->assertSet('warehouseContext', $first->id)
            ->assertSee($first->name)
            ->assertDontSee($second->name)
            ->assertSee('Предварительный просмотр')
            ->call('coverage', 'region48', $first->id)
            ->assertHasNoErrors()
            ->call('profiles', $first->id)
            ->assertHasNoErrors()
            ->call('previewBulk', $input)
            ->assertHasNoErrors()
            ->call('applyBulk', $input, 'test-token')
            ->assertDispatched('warehouse-delivery-overrides-saved', warehouseId: $first->id);

        foreach ([
            ['coverage', ['region48', $second->id]],
            ['profiles', [$second->id]],
            ['previewBulk', [['warehouse' => $second->id]]],
            ['applyBulk', [['warehouse' => $second->id], 'test-token']],
        ] as [$method, $arguments]) {
            Livewire::test(WarehouseDeliveryCoverage::class, ['warehouseId' => $first->id])
                ->call($method, ...$arguments)->assertForbidden();
        }
    }

    public function test_warehouse_diagnostics_is_embedded_only_for_active_saved_warehouse(): void
    {
        Role::findOrCreate('super_admin', 'web');
        $user = User::factory()->create();
        $user->assignRole('super_admin');
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
        Http::fake(['*' => Http::response([])]);
        $first = Warehouse::create(['name' => 'Диагностируемый склад', 'is_active' => true]);
        $inactive = Warehouse::create(['name' => 'Неактивный склад', 'is_active' => false]);
        Livewire::test(EditWarehouse::class, ['record' => $first->getRouteKey()])
            ->assertSee('Проверка условий доставки')->assertSee('Проверяемый склад:');
        Livewire::test(EditWarehouse::class, ['record' => $inactive->getRouteKey()])
            ->assertDontSee('Проверка условий доставки');
        Livewire::test(CreateWarehouse::class)->assertDontSee('Проверка условий доставки');
        Livewire::test(DeliveryDiagnosticsPage::class)->assertSee('Проверка условий доставки')
            ->assertSet('warehouseContext', null)->assertDontSee('Проверяемый склад:');
    }

    public function test_warehouse_diagnostics_context_is_locked(): void
    {
        Role::findOrCreate('super_admin', 'web');
        $user = User::factory()->create();
        $user->assignRole('super_admin');
        $this->actingAs($user);
        $first = Warehouse::create(['name' => 'Первый склад', 'is_active' => true]);
        $second = Warehouse::create(['name' => 'Второй склад', 'is_active' => true]);
        $component = Livewire::test(\App\Livewire\Shipping\WarehouseDeliveryDiagnostics::class, ['warehouseId' => $first->id])
            ->assertSet('warehouseContext', $first->id);
        $this->expectException(\Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException::class);
        $component->set('warehouseContext', $second->id);
    }

    public function test_warehouse_diagnostics_requires_admin_role(): void
    {
        Role::findOrCreate('viewer', 'web');
        $user = User::factory()->create();
        $user->assignRole('viewer');
        $this->actingAs($user);
        $warehouse = Warehouse::create(['name' => 'Склад', 'is_active' => true]);
        Livewire::test(\App\Livewire\Shipping\WarehouseDeliveryDiagnostics::class, ['warehouseId' => $warehouse->id])
            ->assertForbidden();
    }

    public function test_map_is_not_accessible_to_unprivileged_user(): void
    {
        Role::findOrCreate('viewer', 'web');
        $user = User::factory()->create();
        $user->assignRole('viewer');
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
        $this->assertFalse(DeliveryCoverageMapPage::canAccess());
        $warehouse = Warehouse::create(['name' => 'Склад', 'is_active' => true]);
        Livewire::test(WarehouseDeliveryCoverage::class, ['warehouseId' => $warehouse->id])->assertForbidden();
        $this->get(DeliveryCoverageMapPage::getUrl(panel: 'admin_sv'))->assertForbidden();
    }
}
