<?php

namespace Tests\Feature\Services;

use App\Filament\Resources\Orders\OrderResource;
use App\Livewire\StaffNotificationCenter;
use App\Models\Order\Order;
use App\Models\StaffNotificationEvent;
use App\Models\User;
use App\Services\StaffNotifications\NewOrderEvent;
use App\Services\StaffNotifications\StaffNotificationInbox;
use App\Services\StaffNotifications\StaffNotificationSubscriptions;
use App\Services\StaffNotifications\StaffNotifications;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class NewOrderStaffNotificationTest extends TestCase
{
    private function staff(?string $role, array $permissions): User
    {
        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        $user = User::factory()->create();
        if ($role !== null) {
            $user->assignRole(Role::findOrCreate($role, 'web'));
        }

        return $user->givePermissionTo($permissions);
    }

    private function register(Order $order): StaffNotificationEvent
    {
        return app(StaffNotifications::class)->register(NewOrderEvent::CODE, (string) $order->id, ['order_id' => $order->id, 'private' => 'omit']);
    }

    public function test_permissions_and_subscription_instead_of_fixed_role(): void
    {
        $both = ['view orders', 'update orders', 'viewAny orders'];
        $first = $this->staff('manager', $both)->assignRole(Role::findOrCreate('editor', 'web'));
        $second = $this->staff('admin', $both);
        $super = $this->staff('super_admin', []);
        $onlyView = $this->staff('viewer', ['view orders']);
        $onlyUpdate = $this->staff('editor', ['update orders']);
        $outside = $this->staff(null, $both);
        $unsubscribed = $this->staff('manager', $both);
        $subscriptions = app(StaffNotificationSubscriptions::class);
        $subscriptions->setEnabled($unsubscribed, NewOrderEvent::CODE, false);

        $order = Order::factory()->create();
        $event = $this->register($order);
        $this->assertSame($event->id, $this->register($order)->id);
        $this->assertSame(['order_id' => $order->id], $event->payload);
        $service = app(StaffNotifications::class);
        $service->processEvent($event->id);
        $service->processEvent($event->id);
        $this->assertNotNull($event->fresh()->processed_at);
        $this->assertDatabaseCount('notifications', 3);
        $this->assertDatabaseCount('staff_notification_deliveries', 0);
        foreach ([$first, $second, $super] as $recipient) {
            $row = $recipient->notifications()->sole();
            $this->assertStringContainsString($order->number, $row->data['title']);
            $this->assertStringNotContainsString($order->contact_email, json_encode($row->data));
        }
        foreach ([$onlyView, $onlyUpdate, $outside, $unsubscribed] as $recipient) {
            $this->assertSame(0, $recipient->notifications()->count());
        }

        $subscriptions->setEnabled($unsubscribed, NewOrderEvent::CODE, true);
        $next = $this->register(Order::factory()->create());
        $service->processEvent($next->id);
        $this->assertSame(1, $unsubscribed->notifications()->count());
        $this->assertSame(2, $first->notifications()->count());
    }

    public function test_rollback_and_missing_target_leave_no_visible_notification(): void
    {
        $user = $this->staff('admin', ['view orders', 'update orders']);
        DB::beginTransaction();
        $order = Order::factory()->create();
        $this->register($order);
        DB::rollBack();
        $this->assertDatabaseCount('staff_notification_events', 0);
        $order = Order::factory()->create();
        $event = $this->register($order);
        // Параметры события остаются неизменными, но связанная запись уже удалена.
        DB::table('orders')->where('id', $order->id)->delete();
        app(StaffNotifications::class)->processEvent($event->id);
        $this->assertSame(0, $user->notifications()->count());
        $this->assertNotNull($event->fresh()->processed_at);
    }

    public function test_center_uses_current_order_policy_and_self_subscription(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
        $user = $this->staff('admin', ['viewAny orders', 'view orders', 'update orders']);
        $colleague = $this->staff('editor', ['view orders', 'update orders']);
        $order = Order::factory()->create();
        $event = $this->register($order);
        app(StaffNotifications::class)->processEvent($event->id);
        $notification = $user->notifications()->sole();
        $this->actingAs($user, 'web');
        $this->assertSame(1, app(StaffNotificationInbox::class)->unreadCountFor($user));

        $subscriptions = app(StaffNotificationSubscriptions::class);
        $subscriptions->setEnabled($user, NewOrderEvent::CODE, false);
        $this->assertFalse($subscriptions->enabled($user, NewOrderEvent::CODE));
        $this->assertTrue($subscriptions->enabled($colleague, NewOrderEvent::CODE));
        Livewire::test(StaffNotificationCenter::class)->call('openCenter')
            ->assertSee($order->number)->assertSee('Открыть заказ')
            ->call('markRead', $notification->id)->assertSuccessful();
        $this->assertNotNull($notification->fresh()->read_at);
        $expected = OrderResource::getUrl('view', ['record' => $order, 'staff_notification' => 1], isAbsolute: false, panel: 'admin_sv');
        Livewire::test(StaffNotificationCenter::class)->call('openTarget', $notification->id)->assertRedirect($expected);
        auth('web')->logout();
        config(['app.url' => 'https://market.example.test']);
        $this->assertSame('https://market.example.test'.$expected,
            app(\App\Services\StaffNotifications\StaffNotificationLinks::class)->absoluteFor($event, $user));
        $this->actingAs($user, 'web');
        $user->revokePermissionTo('update orders');
        Livewire::test(StaffNotificationCenter::class)->call('openCenter')
            ->assertDontSee($order->number);
        $this->assertNull(app(\App\Services\StaffNotifications\StaffNotificationLinks::class)->absoluteFor($event, $user));
        Livewire::test(StaffNotificationCenter::class)->call('openTarget', $notification->id)->assertStatus(404);
    }
}
