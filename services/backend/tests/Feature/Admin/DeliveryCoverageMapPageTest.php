<?php

namespace Tests\Feature\Admin;

use App\Filament\Pages\DeliveryCoverageMapPage;
use App\Models\User;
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
