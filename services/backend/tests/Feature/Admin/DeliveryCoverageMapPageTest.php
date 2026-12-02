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
use App\Filament\Resources\Shipping\Warehouses\RelationManagers\DeliveryProfilesRelationManager;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DeliveryCoverageMapPageTest extends TestCase
{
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
        Livewire::test(DeliveryProfilesRelationManager::class, [
            'ownerRecord' => $warehouse, 'pageClass' => EditWarehouse::class,
        ])->assertSee('Карта покрытия склада');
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

    public function test_map_is_not_accessible_to_unprivileged_user(): void
    {
        Role::findOrCreate('viewer', 'web');
        $user = User::factory()->create();
        $user->assignRole('viewer');
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
        $this->assertFalse(DeliveryCoverageMapPage::canAccess());
        $this->get(DeliveryCoverageMapPage::getUrl(panel: 'admin_sv'))->assertForbidden();
    }
}
