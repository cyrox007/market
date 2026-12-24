<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\Order\Order;
use App\Models\User;
use App\Services\Audit\ActivityAudit;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class UserDirectoryTest extends TestCase
{
    public function test_customer_and_staff_tabs_separate_records_and_filter_staff_by_role(): void
    {
        $admin = $this->signIn();
        $customer = User::factory()->create();
        $manager = User::factory()->create()->assignRole(Role::findOrCreate('manager', 'web'));

        Livewire::test(ListUsers::class)
            ->assertCanSeeTableRecords([$customer])
            ->assertCanNotSeeTableRecords([$admin, $manager])
            ->set('activeTab', 'staff')
            ->assertCanSeeTableRecords([$admin, $manager])
            ->assertCanNotSeeTableRecords([$customer])
            ->filterTable('staff_role', 'manager')
            ->assertCanSeeTableRecords([$manager])
            ->assertCanNotSeeTableRecords([$admin])
            ->set('activeTab', 'customers')
            ->assertCanSeeTableRecords([$customer]);
    }

    public function test_staff_card_shows_recorded_actions_and_their_orders(): void
    {
        $this->signIn();
        config(['activity_audit.enabled' => true]);
        $employee = User::factory()->create()->assignRole(Role::findOrCreate('manager', 'web'));
        $order = Order::factory()->create(['user_id' => $employee->id]);
        $createdForCustomer = Order::factory()->create();
        $unrelated = Order::factory()->create();

        $audit = app(ActivityAudit::class);
        $audit->record('order', 'order.created', 'order', $createdForCustomer->id, context: $audit->context($employee));

        Livewire::test(EditUser::class, ['record' => $employee->id])
            ->assertSee(['Последние действия сотрудника', 'Создали заказ', 'Последние заказы сотрудника'])
            ->assertSee([$order->number, $createdForCustomer->number, 'Личный заказ', 'Создан сотрудником'])
            ->assertDontSee($unrelated->number);
    }

    private function signIn(): User
    {
        $role = Role::findOrCreate('super_admin', 'web');
        foreach (['viewAny users', 'view users', 'update users', 'viewAny orders', 'view orders'] as $permission) {
            $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $user = User::factory()->create()->assignRole($role);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));

        return $user;
    }
}
