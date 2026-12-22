<?php

namespace Tests\Feature\Services;

use App\Filament\Resources\Orders\OrderResource;
use App\Jobs\ProcessStaffNotificationEvent;
use App\Models\Order\Order;
use App\Models\StaffNotificationDelivery;
use App\Models\User;
use App\Services\Mail\MailDeliveryException;
use App\Services\Mail\MailEventService;
use App\Services\StaffNotifications\NewOrderEvent;
use App\Services\StaffNotifications\RetryableDeliveryFailure;
use App\Services\StaffNotifications\StaffNotificationInbox;
use App\Services\StaffNotifications\StaffNotifications;
use App\Services\StaffNotifications\StaffNotificationSubscriptions;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

final class StaffMailDeliveryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Воркеры должны иметь возможность завершить транзакцию выдачи lease
        // до вызова канала; не допускаем пересоздания рабочей БД.
        $db = DB::connection();
        $isolated = ($db->getDriverName() === 'sqlite' && $db->getDatabaseName() === ':memory:')
            || ($db->getDriverName() === 'mysql' && $db->getDatabaseName() === 'activity_audit_ci'
                && in_array($db->getConfig('host'), ['localhost', '127.0.0.1'], true));
        if (! app()->environment('testing') || ! $isolated) {
            throw new RuntimeException('Регрессия служебной почты требует изолированную БД.');
        }
        RefreshDatabaseState::$migrated = false;
        $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
        config(['queue.default' => 'database', 'app.url' => 'https://market.example.test', 'mail.default' => 'array']);
        foreach (['view orders', 'update orders'] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        Role::findOrCreate('editor', 'web');
    }

    private function recipient(): User
    {
        return User::factory()->create(['email_order_notifications' => false])
            ->assignRole('editor')->givePermissionTo(['view orders', 'update orders']);
    }

    private function enqueueOrder(): Order
    {
        $order = Order::factory()->create();
        $service = app(StaffNotifications::class);
        $event = DB::transaction(fn () => $service->register(NewOrderEvent::CODE, (string) $order->id, ['order_id' => $order->id]));
        (new ProcessStaffNotificationEvent($event->id))->handle($service);
        $this->assertNotNull($event->fresh()->processed_at);

        return $order;
    }

    private function work(): void
    {
        for ($count = 0; $count < 20 && Queue::size() > 0; $count++) {
            $this->artisan('queue:work', ['connection' => 'database', '--once' => true])->assertSuccessful();
        }
        $this->assertSame(0, Queue::size());
    }

    private function recoverAndWork(): void
    {
        $result = app(StaffNotifications::class)->recover();
        $this->assertSame(['events', 'deliveries'], array_keys($result));
        $this->work();
    }

    public function test_confirmed_mail_rejection_is_retried_with_identical_key_but_success_is_never_replayed(): void
    {
        $user = $this->recipient();
        $order = $this->enqueueOrder();
        $delivery = StaffNotificationDelivery::sole();
        $this->assertSame('mail', $delivery->channel);
        $this->assertNull($delivery->sent_at);
        $this->assertSame(1, Queue::size());
        $key = $delivery->notification_id.':mail';
        $path = OrderResource::getUrl('view', ['record' => $order, 'staff_notification' => 1], isAbsolute: false, panel: 'admin_sv');
        $calls = [];
        $this->mock(MailEventService::class)->shouldReceive('sendStaffNotification')->twice()
            ->andReturnUsing(function (string $code, string $address, array $variables, string $url, string $deliveryKey) use (&$calls, $order, $user, $path, $key): void {
                $this->assertSame(0, DB::transactionLevel());
                $this->assertSame('order.created.manager', $code);
                $this->assertSame($user->email, $address);
                $this->assertSame($key, $deliveryKey);
                $this->assertSame('https://market.example.test'.$path, $url);
                $this->assertSame((string) $order->number, (string) $variables['order_number']);
                $this->assertArrayNotHasKey('contact_email', $variables);
                $this->assertArrayNotHasKey('contact_phone', $variables);
                $this->assertArrayNotHasKey('contact_name', $variables);
                $this->assertArrayNotHasKey('order_total', $variables);
                $calls[] = $deliveryKey;
                if (count($calls) === 1) {
                    throw new RetryableDeliveryFailure('Тест: SMTP определённо не принял сообщение.');
                }
            });
        $this->work();
        $this->assertSame([$key], $calls);
        $row = $delivery->fresh();
        $this->assertSame(1, (int) $row->attempts);
        $this->assertNull($row->uncertain_at);
        $this->assertNull($row->failed_at);
        $this->assertNull($row->sent_at);
        $this->assertSame(1, app(StaffNotificationInbox::class)->unreadCountFor($user));
        $this->recoverAndWork();
        $this->assertSame([$key], $calls);
        $this->travel(3)->minutes();
        $this->recoverAndWork();
        $this->assertSame([$key, $key], $calls);
        $this->assertNotNull($delivery->fresh()->sent_at);
        $this->recoverAndWork();
        app(StaffNotifications::class)->processDelivery($delivery->id);
        $this->assertSame([$key, $key], $calls);
        $this->assertDatabaseCount('staff_notification_deliveries', 1);
    }

    public function test_current_acl_preferences_and_email_are_checked_after_queueing(): void
    {
        $noView = $this->recipient();
        $noUpdate = $this->recipient();
        $outside = $this->recipient();
        $invalid = $this->recipient();
        $mailOff = $this->recipient();
        $eventOff = $this->recipient();
        $changed = $this->recipient();
        $this->enqueueOrder();
        $this->assertDatabaseCount('staff_notification_deliveries', 7);
        $this->assertSame(7, Queue::size());
        $noView->revokePermissionTo('view orders');
        $noUpdate->revokePermissionTo('update orders');
        $outside->removeRole('editor');
        $invalid->update(['email' => 'bad-email']);
        app(StaffNotificationSubscriptions::class)->setChannelEnabled($mailOff, NewOrderEvent::CODE, 'mail', false);
        app(StaffNotificationSubscriptions::class)->setEnabled($eventOff, NewOrderEvent::CODE, false);
        $changed->update(['email' => 'new-staff-address@example.test']);
        $this->mock(MailEventService::class)->shouldReceive('sendStaffNotification')->once()
            ->withArgs(fn (string $code, string $address, array $variables, string $url, string $key) =>
                $code === 'order.created.manager' && $address === $changed->email
                && $key === $changed->notifications()->sole()->id.':mail');
        $this->work();
        $this->assertSame(6, StaffNotificationDelivery::query()->whereNotNull('skipped_at')->where('attempts', 0)->count());
        $this->assertSame(1, StaffNotificationDelivery::query()->whereNotNull('sent_at')->count());
        $this->assertDatabaseCount('notifications', 7);
        $this->assertSame(1, app(StaffNotificationInbox::class)->unreadCountFor($mailOff));
        $this->assertSame(1, app(StaffNotificationInbox::class)->unreadCountFor($eventOff));
    }

    public function test_uncertain_smtp_outcome_is_quarantined_and_removed_order_skips_pending_mail(): void
    {
        $user = $this->recipient();
        $this->enqueueOrder();
        $delivery = StaffNotificationDelivery::sole();
        $this->mock(MailEventService::class)->shouldReceive('sendStaffNotification')->once()
            ->andThrow(new MailDeliveryException('Тест: нет подтверждения принятия SMTP.'));
        $this->work();
        $this->assertNotNull($delivery->fresh()->uncertain_at);
        $this->assertNotNull($delivery->fresh()->failed_at);
        $this->assertNull($delivery->fresh()->sent_at);
        $this->assertSame(1, app(StaffNotificationInbox::class)->unreadCountFor($user));
        $this->travel(35)->minutes();
        $this->recoverAndWork();
        $this->assertFalse(app(StaffNotifications::class)->reopenDelivery($delivery->id));
        $removed = $this->enqueueOrder();
        DB::table('orders')->where('id', $removed->id)->delete();
        $this->work();
        $this->assertNotNull(StaffNotificationDelivery::query()->whereNull('uncertain_at')->sole()->skipped_at);
        $this->assertDatabaseCount('staff_notification_deliveries', 2);
    }
    public function test_permanent_local_mail_failure_stops_until_controlled_reopen(): void
    {
        $this->recipient();
        $this->enqueueOrder();
        $delivery = StaffNotificationDelivery::sole();
        $this->mock(MailEventService::class)->shouldReceive('sendStaffNotification')->once()
            ->andThrow(new \App\Services\StaffNotifications\PermanentDeliveryFailure('Локальный отказ'));
        $this->work();
        $row = $delivery->fresh();
        $this->assertSame(1, (int) $row->attempts);
        $this->assertNotNull($row->failed_at);
        $this->assertNull($row->uncertain_at);
        $this->assertNull($row->sent_at);
        $this->travel(2)->hours();
        $this->recoverAndWork();
        $this->assertSame(1, (int) $delivery->fresh()->attempts);
        // Только явное решение после устранения причины.
        $this->assertTrue(app(StaffNotifications::class)->reopenDelivery($delivery->id));
        $this->assertNull($delivery->fresh()->failed_at);
    }

    public function test_prepare_exception_never_calls_transport_and_has_bounded_attempts(): void
    {
        $this->recipient();
        $channel = $this->mock(\App\Services\StaffNotifications\ContextualDeliveryChannel::class);
        $channel->shouldReceive('accepts')->andReturn(true);
        $channel->shouldReceive('prepare')->times(5)->andThrow(new RuntimeException('Синтетический отказ подготовки'));
        $channel->shouldReceive('send')->never();
        config(['staff_notifications.channels.mail' => \App\Services\StaffNotifications\ContextualDeliveryChannel::class]);
        $this->enqueueOrder();
        $delivery = StaffNotificationDelivery::sole();
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->work();
            $row = $delivery->fresh();
            $this->assertSame($attempt, (int) $row->attempts);
            $this->assertNull($row->uncertain_at);
            $this->assertNull($row->sent_at);
            $this->assertSame($attempt === 5, $row->failed_at !== null);
            $this->travel(40)->minutes();
            $result = app(StaffNotifications::class)->recover();
            $this->assertSame(['events' => 0, 'deliveries' => $attempt === 5 ? 0 : 1], $result);
        }
        $this->assertSame(0, Queue::size());
    }

}
