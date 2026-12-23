<?php

namespace Tests\Feature\Services;

use App\Filament\Resources\Orders\OrderResource;
use App\Livewire\StaffNotificationCenter;
use App\Models\Order\Order;
use App\Models\StaffNotificationEvent;
use App\Models\StaffNotificationPreference;
use App\Services\StaffNotifications\StaffNotificationClock;
use Carbon\CarbonImmutable;
use App\Models\User;
use App\Services\StaffNotifications\NewOrderEvent;
use App\Services\StaffNotifications\StaffNotificationInbox;
use App\Services\StaffNotifications\StaffNotificationSubscriptions;
use App\Services\StaffNotifications\StaffNotifications;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class NewOrderStaffNotificationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'staff_notifications.mail_enabled' => true,
            'staff_notifications.mail_activation_id' => '123e4567-e89b-42d3-a456-426614174000',
        ]);
    }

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
        // Две операции могут попадать в один миллисекундный tick SQLite.
        // Старый сценарий ожидает именно новое событие после подписки.
        $cutoff = StaffNotificationPreference::query()->max('enabled_since');
        if ($cutoff !== null) {
            $limit = hrtime(true) + 2_000_000_000;
            $expression = StaffNotificationClock::databaseTimestamp()->getValue(DB::connection()->getQueryGrammar());
            do {
                $stamp = DB::query()->selectRaw($expression.' as stamp')->first()->stamp;
                if (CarbonImmutable::parse($stamp, 'UTC')->greaterThan(CarbonImmutable::parse($cutoff, 'UTC'))) {
                    break;
                }
            } while (hrtime(true) < $limit);
            $this->assertTrue(CarbonImmutable::parse($stamp, 'UTC')->greaterThan(CarbonImmutable::parse($cutoff, 'UTC')));
        }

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
        $this->assertDatabaseCount('staff_notification_deliveries', 3);
        $this->assertSame(3, \App\Models\StaffNotificationDelivery::query()->where('channel', 'mail')->count());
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

    public function test_cancellation_is_registered_once_and_respects_its_own_subscription(): void
    {
        \Illuminate\Support\Facades\Bus::fake([\App\Jobs\ProcessStaffNotificationEvent::class]);
        \Illuminate\Support\Facades\Event::fake([\App\Events\OrderCancelled::class, \App\Events\OrderStatusChanged::class]);
        $enabled = $this->staff('manager', ['view orders', 'update orders']);
        $disabled = $this->staff('manager', ['view orders', 'update orders']);
        $subscriptions = app(StaffNotificationSubscriptions::class);
        $code = \App\Services\StaffNotifications\OrderCancelledEvent::CODE;
        $subscriptions->setEnabled($disabled, $code, false);
        $this->assertTrue($subscriptions->enabled($disabled, NewOrderEvent::CODE));
        $order = Order::factory()->create(['status' => 'new']);

        $order->changeStatus(\App\Models\Order\OrderStatus::CANCELLED);
        $order->changeStatus(\App\Models\Order\OrderStatus::CANCELLED);

        $event = StaffNotificationEvent::where('type', $code)->sole();
        $this->assertSame(['order_id' => $order->id], $event->payload);
        app(StaffNotifications::class)->processEvent($event->id);
        $this->assertSame(1, app(StaffNotificationInbox::class)->unreadCountFor($enabled));
        $this->assertSame(0, app(StaffNotificationInbox::class)->unreadCountFor($disabled));
    }

    public function test_mail_and_inbox_preferences_are_independent_and_global_opt_out_preserves_history(): void
    {
        $rights = ['view orders', 'update orders'];
        $both = $this->staff('editor', $rights);
        $inboxOnly = $this->staff('manager', $rights);
        $mailOnly = $this->staff('viewer', $rights);
        $neither = $this->staff('manager', $rights);
        $disabled = $this->staff('admin', $rights);
        $subscriptions = app(StaffNotificationSubscriptions::class);
        $subscriptions->setChannelEnabled($inboxOnly, NewOrderEvent::CODE, 'mail', false);
        $subscriptions->setChannelEnabled($mailOnly, NewOrderEvent::CODE, StaffNotificationSubscriptions::INBOX, false);
        $subscriptions->setChannelEnabled($neither, NewOrderEvent::CODE, 'mail', false);
        $subscriptions->setChannelEnabled($neither, NewOrderEvent::CODE, StaffNotificationSubscriptions::INBOX, false);
        $subscriptions->setEnabled($disabled, NewOrderEvent::CODE, false);
        $service = app(StaffNotifications::class);
        $event = $this->register(Order::factory()->create());
        $service->processEvent($event->id);

        $this->assertDatabaseCount('notifications', 3);
        $this->assertDatabaseCount('staff_notification_deliveries', 2);
        $inbox = app(StaffNotificationInbox::class);
        foreach ([$both, $inboxOnly, $mailOnly] as $recipient) {
            $notification = $recipient->notifications()->sole();
            $this->assertSame($recipient->is($both) || $recipient->is($inboxOnly), $notification->data['staff_inbox_visible']);
            $this->assertSame($recipient->is($inboxOnly) ? 0 : 1,
                \App\Models\StaffNotificationDelivery::query()->where('notification_id', $notification->id)->where('channel', 'mail')->count());
        }
        $this->assertSame(1, $inbox->unreadCountFor($both));
        $this->assertSame(1, $inbox->unreadCountFor($inboxOnly));
        $this->assertSame(0, $inbox->unreadCountFor($mailOnly));
        $this->assertSame(0, $neither->notifications()->count());
        $this->assertSame(0, $disabled->notifications()->count());

        $subscriptions->setEnabled($inboxOnly, NewOrderEvent::CODE, false);
        $subscriptions->setEnabled($mailOnly, NewOrderEvent::CODE, false);
        $skippedEvent = $this->register(Order::factory()->create());
        $service->processEvent($skippedEvent->id);
        $this->assertSame(1, $inboxOnly->notifications()->count());
        $this->assertSame(1, $mailOnly->notifications()->count());
        $this->assertSame(2, $both->notifications()->count());

        $subscriptions->setEnabled($inboxOnly, NewOrderEvent::CODE, true);
        $subscriptions->setEnabled($mailOnly, NewOrderEvent::CODE, true);
        $subscriptions->setEnabled($disabled, NewOrderEvent::CODE, true);
        $service->processEvent($event->id);
        $service->processEvent($skippedEvent->id);
        $this->assertSame(0, $disabled->notifications()->count());
        $this->assertSame(1, $inboxOnly->notifications()->count());
        $this->assertSame(1, $mailOnly->notifications()->count());
        $next = $this->register(Order::factory()->create());
        $service->processEvent($next->id);
        $this->assertSame(2, $inboxOnly->notifications()->count());
        $this->assertSame(2, $mailOnly->notifications()->count());
        $this->assertSame(3, $both->notifications()->count());
        $this->assertSame(1, $disabled->notifications()->count());
        $this->assertSame(2, $inbox->unreadCountFor($inboxOnly));
        $this->assertSame(0, $inbox->unreadCountFor($mailOnly));
        $this->assertSame(6, \App\Models\StaffNotificationDelivery::count());
    }

    public function test_invalid_staff_email_does_not_remove_inbox_notification(): void
    {
        $user = $this->staff('editor', ['view orders', 'update orders']);
        $user->update(['email' => 'not-a-deliverable-address']);
        $event = $this->register(Order::factory()->create());
        app(StaffNotifications::class)->processEvent($event->id);
        $this->assertSame(1, $user->notifications()->count());
        $this->assertSame(1, app(StaffNotificationInbox::class)->unreadCountFor($user));
        $this->assertDatabaseCount('staff_notification_deliveries', 0);
    }

    public function test_candidate_query_matches_panel_contract_for_roles_and_individual_grants(): void
    {
        $panel = Filament::getPanel('admin_sv');
        $both = ['view orders', 'update orders'];
        $candidates = [];
        foreach (User::STAFF_ROLES as $role) {
            $candidates[] = $this->staff($role, $both);
        }
        // Новая роль и индивидуальные разрешения сами по себе не предоставляют
        // доступ к admin_sv: это действующий контракт панели, а не фильтр N03.
        $individualOnly = $this->staff(null, $both);
        $customRole = $this->staff('new_operator', $both);
        $managerWithoutUpdate = $this->staff('manager', ['view orders']);
        $all = [...$candidates, $individualOnly, $customRole, $managerWithoutUpdate];
        $candidateIds = User::query()->staffCandidates()->whereKey(collect($all)->pluck('id')->all())->pluck('id')->all();
        foreach ($all as $user) {
            $this->assertSame($user->canAccessPanel($panel), in_array($user->id, $candidateIds, true));
        }
        $this->assertFalse($individualOnly->canAccessPanel($panel));
        $this->assertFalse($customRole->canAccessPanel($panel));
        $customRole->assignRole(Role::findOrCreate('viewer', 'web'));
        $this->assertTrue($customRole->canAccessPanel($panel));
        $event = $this->register(Order::factory()->create());
        app(StaffNotifications::class)->processEvent($event->id);
        $this->assertSame(1, $customRole->notifications()->count());
        $this->assertSame(0, $managerWithoutUpdate->notifications()->count());
        $this->assertSame(0, $individualOnly->notifications()->count());
    }

    public function test_resource_scope_and_explicit_recipient_are_shared_by_both_links_and_inbox(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
        $recipient = $this->staff('editor', ['view orders', 'update orders']);
        $foreign = $this->staff('admin', ['view orders']);
        $order = Order::factory()->create();
        $event = $this->register($order);
        app(StaffNotifications::class)->processEvent($event->id);
        $links = app(\App\Services\StaffNotifications\StaffNotificationLinks::class);
        $inbox = app(StaffNotificationInbox::class);
        $relative = OrderResource::getUrl('view', ['record' => $order, 'staff_notification' => 1], isAbsolute: false, panel: 'admin_sv');
        $this->assertSame(Order::query()->toSql(), OrderResource::getEloquentQuery()->toSql());
        $this->assertSame(Order::query()->getBindings(), OrderResource::getEloquentQuery()->getBindings());
        config(['app.url' => 'https://market.example.test']);

        $this->actingAs($foreign, 'web');
        $this->assertNull($links->relativeFor($event, $recipient));
        $this->assertSame('https://market.example.test'.$relative, $links->absoluteFor($event, $recipient));
        $this->assertNull($links->absoluteFor($event, $foreign));
        $this->assertSame($foreign->id, auth('web')->id());
        $this->actingAs($recipient, 'web');
        $this->assertSame($relative, $links->relativeFor($event, $recipient));
        $this->assertSame('https://market.example.test'.$relative, $links->absoluteFor($event, $recipient));
        $this->assertSame(1, $inbox->unreadCountFor($recipient));
        $this->assertNull($links->absoluteFor($event, $foreign));

        // В проекте нет регионального scope OrderResource. Синтетически
        // ограничиваем выборку модели, которая используется самим ресурсом,
        // чтобы подтвердить fail-closed для уже созданной записи и нового события.
        $scopes = Order::getAllGlobalScopes();
        Order::addGlobalScope('n03_resource_scope_test', fn ($query) => $query->where('orders.id', '!=', $order->id));
        try {
            $this->assertFalse(OrderResource::getEloquentQuery()->whereKey($order->id)->exists());
            $this->assertSame(0, $inbox->unreadCountFor($recipient));
            $this->assertNull($links->relativeFor($event, $recipient));
            $this->assertNull($links->absoluteFor($event, $recipient));
            $newEvent = app(StaffNotifications::class)->register(NewOrderEvent::CODE, 'scope-test-'.$order->id, ['order_id' => $order->id]);
            app(StaffNotifications::class)->processEvent($newEvent->id);
            $this->assertSame(0, $recipient->notifications()->where('staff_event_id', $newEvent->id)->count());
            $this->assertSame(1, $recipient->notifications()->where('staff_event_id', $event->id)->count());
        } finally {
            Order::setAllGlobalScopes($scopes);
        }
    }

    public function test_rollback_and_missing_target_leave_no_visible_notification(): void
    {
        $user = $this->staff('admin', ['view orders', 'update orders']);
        DB::beginTransaction();
        $order = Order::factory()->create();
        $this->register($order);
        DB::rollBack();
        $this->assertDatabaseCount('staff_notification_events', 0);
        $this->assertDatabaseCount('staff_notification_deliveries', 0);
        $order = Order::factory()->create();
        $event = $this->register($order);
        // Параметры события остаются неизменными, но связанная запись уже удалена.
        DB::table('orders')->where('id', $order->id)->delete();
        app(StaffNotifications::class)->processEvent($event->id);
        $this->assertSame(0, $user->notifications()->count());
        $this->assertNotNull($event->fresh()->processed_at);
    }

    public function test_batch_order_access_matches_single_event_with_callbacks_and_invalid_payloads(): void
    {
        $staff = $this->staff('manager', ['view orders', 'update orders']);
        $super = $this->staff('super_admin', []);
        $viewer = $this->staff('viewer', ['view orders']);
        $editor = $this->staff('editor', ['update orders']);
        $role = Role::findOrCreate('batch-test-role', 'web');
        $role->givePermissionTo(['view orders', 'update orders']);
        $roleStaff = $this->staff('manager', [])->assignRole($role);
        $first = Order::factory()->create();
        $second = Order::factory()->create();
        $deleted = Order::factory()->create();
        DB::table('orders')->where('id', $deleted->id)->delete();

        $events = collect([
            1 => ['order_id' => $first->id],
            2 => ['order_id' => $second->id],
            3 => ['order_id' => (string) $first->id],
            4 => ['order_id' => [$first->id]],
            5 => ['order_id' => true],
            6 => ['order_id' => $deleted->id],
            7 => [],
        ])->map(fn ($payload) => new StaffNotificationEvent(['payload' => $payload]));
        $type = app(NewOrderEvent::class);

        $assertEquivalent = function () use ($staff, $super, $viewer, $editor, $roleStaff, $events, $type): void {
            foreach ([$staff, $super, $viewer, $editor, $roleStaff] as $user) {
                $user = $user->fresh();
                $expected = $events->filter(fn ($event) => $type->allows($user, $event->payload))->keys()->all();
                $this->assertSame($expected, $type->allowedEventIds($user, $events));
            }
        };

        $assertEquivalent();
        $this->assertSame([1, 2], $type->allowedEventIds($staff->fresh(), $events));

        // Future record-level restrictions and exceptional grants must still run through Gate.
        Gate::before(static function ($user, $ability, $arguments) use ($second, $viewer): ?bool {
            if (($arguments[0] ?? null) instanceof Order && $ability === 'update') {
                if ($arguments[0]->is($second)) {
                    return false;
                }
                if ($user->is($viewer)) {
                    return true;
                }
            }

            return null;
        });
        $afterCalls = 0;
        Gate::after(static function ($user, $ability, $result, $arguments) use (&$afterCalls): void {
            if (($arguments[0] ?? null) instanceof Order) {
                $afterCalls++;
            }
        });
        $assertEquivalent();
        $afterCalls = 0;
        $this->assertSame([1], $type->allowedEventIds($staff->fresh(), $events));
        $this->assertSame(4, $afterCalls);
        $this->assertSame([1], $type->allowedEventIds($viewer->fresh(), $events));

        $staff->revokePermissionTo('update orders');
        $this->assertSame([], $type->allowedEventIds($staff->fresh(), $events));
        $staff->givePermissionTo('update orders');
        $this->assertSame([1], $type->allowedEventIds($staff->fresh(), $events));
    }

    public function test_batch_does_not_reuse_a_grant_after_callbacks_change_user_permissions(): void
    {
        $staff = $this->staff('manager', ['view orders', 'update orders']);
        $orders = Order::factory()->count(3)->create();
        $events = $orders->mapWithKeys(fn ($order) => [$order->id => new StaffNotificationEvent(['payload' => ['order_id' => $order->id]])]);
        Gate::before(static function ($user, $ability, $arguments) use ($orders): ?bool {
            if ($ability === 'update' && ($arguments[0] ?? null) instanceof Order) {
                if ($arguments[0]->is($orders[1])) {
                    $user->revokePermissionTo('update orders');
                } elseif ($arguments[0]->is($orders[2])) {
                    $user->givePermissionTo('update orders');
                }
            }

            return null;
        });

        $this->assertSame([$orders[0]->id, $orders[2]->id], app(NewOrderEvent::class)->allowedEventIds($staff->fresh(), $events));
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
