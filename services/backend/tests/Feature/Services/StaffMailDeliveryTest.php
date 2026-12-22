<?php

namespace Tests\Feature\Services;

use App\Filament\Resources\Orders\OrderResource;
use App\Jobs\ProcessStaffNotificationEvent;
use App\Models\Order\Order;
use App\Models\StaffNotificationDelivery;
use App\Models\StaffNotificationEvent;
use App\Models\StaffNotificationPreference;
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
    private const ACTIVATION_A = '123e4567-e89b-42d3-a456-426614174000';

    private const ACTIVATION_B = '123e4567-e89b-42d3-a456-426614174001';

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
        $this->activate(self::ACTIVATION_A);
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

    private function activate(?string $generation): void
    {
        config([
            'staff_notifications.mail_enabled' => $generation !== null,
            'staff_notifications.mail_activation_id' => $generation,
        ]);
    }

    private function registerOrder(Order $order): StaffNotificationEvent
    {
        return DB::transaction(fn () => app(StaffNotifications::class)->register(
            NewOrderEvent::CODE, (string) $order->id, ['order_id' => $order->id]
        ));
    }

    private function deliveryFor(User $recipient, Order $order): StaffNotificationDelivery
    {
        $event = StaffNotificationEvent::query()->where('event_key', NewOrderEvent::CODE.':'.$order->id)->sole();
        $notification = $recipient->notifications()->where('staff_event_id', $event->id)->sole();

        return StaffNotificationDelivery::query()->where('notification_id', $notification->id)->where('channel', 'mail')->sole();
    }

    public function test_delayed_events_registered_before_activation_never_generate_mail_and_preferences_survive(): void
    {
        $recipient = $this->recipient();
        $inboxOnly = $this->recipient();
        $globalOff = $this->recipient();
        $settings = app(StaffNotificationSubscriptions::class);
        $settings->setChannelEnabled($inboxOnly, NewOrderEvent::CODE, 'mail', false);
        $settings->setEnabled($globalOff, NewOrderEvent::CODE, false);
        $preferences = StaffNotificationPreference::query()->orderBy('id')->get()->toArray();

        $this->activate(null);
        $delayedOrder = Order::factory()->create();
        $delayed = $this->registerOrder($delayedOrder);
        $this->assertNull($delayed->processed_at);
        $this->assertNull($delayed->mail_activation_id);
        $disabledOrder = $this->enqueueOrder();
        $this->assertNull(StaffNotificationEvent::query()->where('event_key', NewOrderEvent::CODE.':'.$disabledOrder->id)->sole()->mail_activation_id);
        $this->assertDatabaseCount('staff_notification_deliveries', 0);
        $this->assertSame(0, Queue::size());

        // Одного true недостаточно: без корректного идентификатора активации
        // переходное поколение не имеет права на внешнюю отправку.
        foreach ([null, 'not-a-uuid'] as $invalid) {
            config(['staff_notifications.mail_enabled' => true, 'staff_notifications.mail_activation_id' => $invalid]);
            $invalidOrder = $this->enqueueOrder();
            $invalidEvent = StaffNotificationEvent::query()->where('event_key', NewOrderEvent::CODE.':'.$invalidOrder->id)->sole();
            $this->assertNull($invalidEvent->mail_activation_id);
            $this->assertDatabaseCount('staff_notification_deliveries', 0);
        }

        $this->activate(self::ACTIVATION_A);
        // Повторная регистрация сохраняет первоначальный null, не делает
        // отложенное старое событие новым событием активного поколения.
        $same = $this->registerOrder($delayedOrder);
        $this->assertSame($delayed->id, $same->id);
        $this->assertNull($same->mail_activation_id);
        $result = app(StaffNotifications::class)->recover();
        $this->assertSame(['events' => 1, 'deliveries' => 0], $result);
        $this->assertNotNull($delayed->fresh()->processed_at);
        $this->assertSame(0, Queue::size());
        $this->assertDatabaseCount('staff_notification_deliveries', 0);

        $newOrder = $this->enqueueOrder();
        $newEvent = StaffNotificationEvent::query()->where('event_key', NewOrderEvent::CODE.':'.$newOrder->id)->sole();
        $this->assertSame(self::ACTIVATION_A, $newEvent->mail_activation_id);
        $delivery = $this->deliveryFor($recipient, $newOrder);
        $this->mock(MailEventService::class)->shouldReceive('sendStaffNotification')->once()
            ->withArgs(fn (string $code, string $address, array $variables, string $url, string $key) =>
                $address === $recipient->email && $key === $delivery->notification_id.':mail');
        $this->work();
        $this->assertNotNull($delivery->fresh()->sent_at);
        $this->assertDatabaseCount('staff_notification_deliveries', 1);
        $this->assertSame(5, app(StaffNotificationInbox::class)->unreadCountFor($recipient));
        $this->assertSame(5, app(StaffNotificationInbox::class)->unreadCountFor($inboxOnly));
        $this->assertSame(0, $globalOff->notifications()->count());
        $this->assertSame($preferences, StaffNotificationPreference::query()->orderBy('id')->get()->toArray());
    }

    public function test_disabling_system_skips_queued_and_claimed_unstarted_mail_and_recovery_cannot_replay(): void
    {
        $recipient = $this->recipient();
        $queued = $this->deliveryFor($recipient, $this->enqueueOrder());
        $claimed = $this->deliveryFor($recipient, $this->enqueueOrder());
        $service = app(StaffNotifications::class);
        $token = $service->claimDelivery($claimed->id);
        $this->assertNotNull($token);
        $this->assertNull($claimed->fresh()->attempt_started_at);
        $this->assertSame(2, Queue::size());

        // Оставив прежний UUID при отключении, подтверждаем приоритет false.
        config(['staff_notifications.mail_enabled' => false]);
        $this->mock(MailEventService::class)->shouldReceive('sendStaffNotification')->never();
        $this->assertNull($service->beginDelivery($claimed->id, $token));
        $result = $service->recover();
        $this->assertSame(['events' => 0, 'deliveries' => 0], $result);
        $this->work();
        foreach ([$queued, $claimed] as $delivery) {
            $row = $delivery->fresh();
            $this->assertNotNull($row->skipped_at);
            $this->assertNull($row->sent_at);
            $this->assertNull($row->uncertain_at);
            $this->assertNull($row->lease_token);
            $this->assertSame(0, (int) $row->attempts);
        }
        $this->activate(self::ACTIVATION_B);
        $this->recoverAndWork();
        $this->assertFalse($service->reopenDelivery($queued->id));
        $this->assertFalse($service->reopenDelivery($claimed->id));
        $this->assertSame(2, app(StaffNotificationInbox::class)->unreadCountFor($recipient));
    }

    public function test_new_activation_rejects_old_generation_even_if_workers_never_saw_disabled_state(): void
    {
        $recipient = $this->recipient();
        $pending = $this->deliveryFor($recipient, $this->enqueueOrder());
        $claimed = $this->deliveryFor($recipient, $this->enqueueOrder());
        $service = app(StaffNotifications::class);
        $oldToken = $service->claimDelivery($claimed->id);
        $this->assertNotNull($oldToken);
        $delayedOrder = Order::factory()->create();
        $oldEvent = $this->registerOrder($delayedOrder);
        $this->assertSame(self::ACTIVATION_A, $oldEvent->mail_activation_id);
        $unqueuedOrder = Order::factory()->create();
        $unqueuedEvent = $this->registerOrder($unqueuedOrder);
        $service->processEvent($unqueuedEvent->id);
        $unqueued = $this->deliveryFor($recipient, $unqueuedOrder);
        // Старый N04 delivery, у которого после миграции нет эпохи.
        $legacyOrder = Order::factory()->create();
        $legacyEvent = $this->registerOrder($legacyOrder);
        $service->processEvent($legacyEvent->id);
        $legacyEvent->update(['mail_activation_id' => null]);
        $legacy = $this->deliveryFor($recipient, $legacyOrder);
        $this->assertSame(2, Queue::size());

        // Перезапуск работников мог не наблюдать промежуточный false:
        // прежний UUID не должен считаться разрешением новой активации.
        $this->activate(null);
        $this->activate(self::ACTIVATION_B);
        $this->assertNull($service->beginDelivery($claimed->id, $oldToken));
        $this->assertSame(self::ACTIVATION_A, $this->registerOrder($delayedOrder)->mail_activation_id);
        $this->assertSame(0, $service->queueEventDeliveries($unqueuedEvent->id));
        $result = $service->recover();
        $this->assertSame(['events' => 1, 'deliveries' => 0], $result);
        $fresh = $this->deliveryFor($recipient, $this->enqueueOrder());
        $this->mock(MailEventService::class)->shouldReceive('sendStaffNotification')->once()
            ->withArgs(fn (string $code, string $address, array $variables, string $url, string $key) =>
                $key === $fresh->notification_id.':mail');
        $this->work();
        foreach ([$pending, $claimed, $unqueued, $legacy] as $previous) {
            $this->assertNotNull($previous->fresh()->skipped_at);
            $this->assertSame(0, (int) $previous->fresh()->attempts);
        }
        $this->assertNotNull($fresh->fresh()->sent_at);
        $this->assertNotNull($oldEvent->fresh()->processed_at);
        $this->assertDatabaseCount('staff_notification_deliveries', 5);
        $this->assertSame(6, app(StaffNotificationInbox::class)->unreadCountFor($recipient));
    }

    public function test_switch_preserves_sent_and_started_outcomes_and_quarantines_expired_started_attempt(): void
    {
        $recipient = $this->recipient();
        $confirmed = $this->deliveryFor($recipient, $this->enqueueOrder());
        $started = $this->deliveryFor($recipient, $this->enqueueOrder());
        $ambiguous = $this->deliveryFor($recipient, $this->enqueueOrder());
        $failed = $this->deliveryFor($recipient, $this->enqueueOrder());
        $service = app(StaffNotifications::class);
        $confirmedToken = $service->claimDelivery($confirmed->id);
        $startedToken = $service->claimDelivery($started->id);
        $ambiguousToken = $service->claimDelivery($ambiguous->id);
        $failedToken = $service->claimDelivery($failed->id);
        foreach ([$confirmedToken, $startedToken, $ambiguousToken, $failedToken] as $token) {
            $this->assertNotNull($token);
        }
        $this->assertNotNull($service->beginDelivery($confirmed->id, $confirmedToken));
        $this->assertNotNull($service->beginDelivery($started->id, $startedToken));
        $this->assertNotNull($service->beginDelivery($ambiguous->id, $ambiguousToken));
        $this->assertTrue($service->finishDelivery($ambiguous->id, $ambiguousToken, new MailDeliveryException('Результат SMTP неизвестен')));
        $this->assertNotNull($service->beginDelivery($failed->id, $failedToken));
        $this->assertTrue($service->finishDelivery($failed->id, $failedToken, new \App\Services\StaffNotifications\PermanentDeliveryFailure('Локальный отказ')));
        $beforeAmbiguous = $ambiguous->fresh()->toArray();
        $beforeFailed = $failed->fresh()->toArray();

        // SMTP уже начат. Смена конфигурации не стирает lease/результат.
        $this->activate(null);
        $this->mock(MailEventService::class)->shouldReceive('sendStaffNotification')->never();
        $this->recoverAndWork();
        $this->assertNotNull($started->fresh()->attempt_started_at);
        $this->assertSame($startedToken, $started->fresh()->lease_token);
        $this->assertNull($started->fresh()->skipped_at);
        $this->assertSame($beforeAmbiguous, $ambiguous->fresh()->toArray());
        $this->assertTrue($service->finishDelivery($confirmed->id, $confirmedToken, null));
        $confirmedState = $confirmed->fresh()->toArray();
        // По истечении lease уже начатая операция карантинируется даже
        // при отключённой почте, поскольку исход внешней отправки неизвестен.
        $this->travel(91)->seconds();
        $this->recoverAndWork();
        $this->assertNotNull($started->fresh()->uncertain_at);
        $this->assertNotNull($started->fresh()->failed_at);
        $this->assertNull($started->fresh()->skipped_at);
        $this->assertFalse($service->finishDelivery($started->id, $startedToken, null));

        $this->activate(self::ACTIVATION_B);
        $this->recoverAndWork();
        $this->assertFalse($service->reopenDelivery($confirmed->id));
        $this->assertFalse($service->reopenDelivery($started->id, true));
        $this->assertFalse($service->reopenDelivery($ambiguous->id, true));
        $this->assertFalse($service->reopenDelivery($failed->id));
        $this->assertSame($beforeFailed, $failed->fresh()->toArray());
        $this->assertSame($confirmedState, $confirmed->fresh()->toArray());
        $this->assertSame($beforeAmbiguous, $ambiguous->fresh()->toArray());
        $this->assertSame(4, app(StaffNotificationInbox::class)->unreadCountFor($recipient));
    }

    public function test_late_generation_change_after_begin_skips_only_if_transport_was_not_called(): void
    {
        $recipient = $this->recipient();
        $delivery = $this->deliveryFor($recipient, $this->enqueueOrder());
        $this->mock(MailEventService::class)->shouldReceive('sendStaffNotification')->never();
        $service = app(StaffNotifications::class);
        $token = $service->claimDelivery($delivery->id);
        $this->assertNotNull($token);
        $attempt = $service->beginDelivery($delivery->id, $token);
        $this->assertNotNull($attempt);
        $this->activate(self::ACTIVATION_B);

        try {
            $attempt['channel']->send($attempt['recipient'], $attempt['message'], $attempt['key']);
            $this->fail('Старое письмо не должно обращаться к транспорту новой эпохи.');
        } catch (\App\Services\StaffNotifications\SuppressedDelivery $failure) {
            $this->assertTrue($service->finishDelivery($delivery->id, $token, $failure));
        }

        $row = $delivery->fresh();
        $this->assertNotNull($row->skipped_at);
        $this->assertNull($row->failed_at);
        $this->assertNull($row->uncertain_at);
        $this->assertNull($row->sent_at);
        $this->recoverAndWork();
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
