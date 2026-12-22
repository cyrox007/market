<?php

namespace Tests\Feature\Services;

use App\Models\StaffNotificationDelivery;
use App\Models\StaffNotificationEvent;
use App\Models\StaffNotificationPreference;
use App\Models\User;
use App\Services\StaffNotifications\DeliveryChannel;
use App\Services\StaffNotifications\EventType;
use App\Services\StaffNotifications\Registry;
use App\Services\StaffNotifications\RetryableDeliveryFailure;
use App\Services\StaffNotifications\StaffNotifications;
use App\Services\StaffNotifications\StaffNotificationSubscriptions;
use App\Services\StaffNotifications\StaffNotificationAccess;
use App\Services\StaffNotifications\StaffNotificationInbox;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Spatie\Permission\Models\Role;

final class StaffNotificationsTest extends TestCase
{
    private StaffNotifications $service;

    protected function setUp(): void
    {
        parent::setUp();

        // Реальный queue:work должен коммитить lease вне транзакции теста.
        // Не откатываем исторические миграции: пересоздаём только изолированную БД.
        $db = DB::connection();
        $isolated = ($db->getDriverName() === 'sqlite' && $db->getDatabaseName() === ':memory:')
            || ($db->getDriverName() === 'mysql' && $db->getDatabaseName() === 'activity_audit_ci'
                && in_array($db->getConfig('host'), ['localhost', '127.0.0.1'], true));
        if (! app()->environment('testing') || ! $isolated) {
            throw new RuntimeException('Регрессия служебных уведомлений требует изолированную БД.');
        }
        RefreshDatabaseState::$migrated = false;
        $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();

        config(['queue.default' => 'database']);
        StaffFixtureChannel::$fail = false;
        StaffFixtureChannel::$ambiguous = false;
        StaffFixtureChannel::$keys = [];
        StaffFixtureEvent::$fail = false;
        Role::findOrCreate('manager', 'web');
        $registry = new Registry(['test.created' => StaffFixtureEvent::class], ['fixture' => StaffFixtureChannel::class]);
        $this->service = new StaffNotifications($registry);
        $this->app->instance(StaffNotifications::class, $this->service);
    }

    private function manager(): User
    {
        return User::factory()->create(['email_order_notifications' => false])
            ->assignRole(Role::findOrCreate('manager', 'web'));
    }

    public function test_registration_rolls_back_with_outer_transaction_and_is_idempotent(): void
    {
        DB::beginTransaction();
        DB::transaction(fn () => $this->service->register('test.created', '1', ['id' => 1]));
        self::assertSame(1, StaffNotificationEvent::count());
        DB::rollBack();
        self::assertSame(0, StaffNotificationEvent::count());
        $first = $this->service->register('test.created', '1', ['id' => 1, 'secret' => 'omit']);
        $again = $this->service->register('test.created', '1', ['id' => 2]);
        self::assertSame($first->id, $again->id);
        self::assertSame(['id' => 1], $again->payload);
        $this->artisan('staff-notifications:recover')->assertSuccessful();
        self::assertNotNull($first->fresh()->processed_at);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_recovery_delivers_once_with_private_read_state_and_independent_preferences(): void
    {
        $first = $this->manager();
        $second = $this->manager();
        $outsider = User::factory()->create();
        StaffNotificationPreference::create(['user_id' => $second->id, 'event_type' => 'test.created', 'channel' => 'fixture', 'enabled' => false]);
        $this->service->register('test.created', '7', ['id' => 7]);
        self::assertSame(0, StaffNotificationDelivery::count());
        $this->artisan('staff-notifications:recover')->assertSuccessful();
        self::assertSame([], StaffFixtureChannel::$keys);
        self::assertSame(1, Queue::size());
        $this->artisan('staff-notifications:recover')->assertSuccessful();
        self::assertSame(1, Queue::size());
        $this->runDeliveryWorker();
        $this->recoverAndWork();
        $this->assertDatabaseCount('notifications', 2);
        $this->assertDatabaseCount('staff_notification_deliveries', 1);
        self::assertCount(1, StaffFixtureChannel::$keys);
        self::assertNotNull(StaffNotificationDelivery::firstOrFail()->sent_at);
        $notification = $first->notifications()->firstOrFail();
        self::assertSame('filament', $notification->data['format']);
        self::assertSame('persistent', $notification->data['duration']);

        self::assertSame($notification->id, $this->service->findFor($first, $notification->id)?->id);
        self::assertNull($this->service->findFor($second, $notification->id));
        self::assertFalse($this->service->markRead($outsider, $notification->id));
        self::assertNull($notification->fresh()->read_at);
        self::assertTrue($this->service->markRead($first, $notification->id));
        self::assertNotNull($notification->fresh()->read_at);
        self::assertNull($second->notifications()->firstOrFail()->read_at);
    }

    public function test_event_subscription_and_independent_inbox_channel_preserve_history_and_external_delivery(): void
    {
        $inboxOnly = $this->manager();
        $externalOnly = $this->manager();
        $disabled = $this->manager();
        $settings = app(StaffNotificationSubscriptions::class);
        $settings->setChannelEnabled($inboxOnly, 'test.created', 'fixture', false);
        $settings->setChannelEnabled($externalOnly, 'test.created', StaffNotificationSubscriptions::INBOX, false);
        $settings->setEnabled($disabled, 'test.created', false);
        $event = $this->service->register('test.created', '77', ['id' => 77]);
        $this->service->processEvent($event->id);

        $this->assertDatabaseCount('notifications', 2);
        $this->assertDatabaseCount('staff_notification_deliveries', 1);
        $visible = $inboxOnly->notifications()->sole();
        $hidden = $externalOnly->notifications()->sole();
        $this->assertTrue($visible->data['staff_inbox_visible']);
        $this->assertFalse($hidden->data['staff_inbox_visible']);
        $registry = new Registry(['test.created' => StaffFixtureEvent::class], ['fixture' => StaffFixtureChannel::class]);
        $inbox = new StaffNotificationInbox(new StaffNotificationAccess($registry));
        $this->assertSame(1, $inbox->unreadCountFor($inboxOnly));
        $this->assertSame(0, $inbox->unreadCountFor($externalOnly));
        $this->assertTrue($inbox->recentFor($externalOnly)->isEmpty());
        $this->assertSame(0, $inbox->markAllRead($externalOnly));
        $this->assertFalse($this->service->markRead($externalOnly, $hidden->id));

        $this->recoverAndWork();
        $this->assertSame([$hidden->id.':fixture'], StaffFixtureChannel::$keys);
        $this->assertNotNull(StaffNotificationDelivery::sole()->sent_at);
        $settings->setEnabled($externalOnly, 'test.created', false);
        $settings->setEnabled($externalOnly, 'test.created', true);
        $settings->setEnabled($disabled, 'test.created', true);
        $this->service->processEvent($event->id);
        $this->assertSame(0, $disabled->notifications()->count());
        $cutoff = StaffNotificationPreference::query()->max('enabled_since');
        $expression = \App\Services\StaffNotifications\StaffNotificationClock::databaseTimestamp()->getValue(DB::connection()->getQueryGrammar());
        $limit = hrtime(true) + 2_000_000_000;
        do {
            $stamp = DB::query()->selectRaw($expression.' as stamp')->first()->stamp;
            if (\Carbon\CarbonImmutable::parse($stamp, 'UTC')->greaterThan(\Carbon\CarbonImmutable::parse($cutoff, 'UTC'))) {
                break;
            }
        } while (hrtime(true) < $limit);
        $this->assertTrue(\Carbon\CarbonImmutable::parse($stamp, 'UTC')->greaterThan(\Carbon\CarbonImmutable::parse($cutoff, 'UTC')));
        $next = $this->service->register('test.created', '78', ['id' => 78]);
        $this->service->processEvent($next->id);
        $this->assertSame(2, $externalOnly->notifications()->count());
        $this->assertSame(0, $inbox->unreadCountFor($externalOnly));
        $this->assertSame(1, $disabled->notifications()->count());
        $settings->setEnabled($externalOnly, 'test.created', false);
        $this->recoverAndWork();
        $this->assertNotNull(StaffNotificationDelivery::query()->where('notification_id', $externalOnly->notifications()->where('staff_event_id', $next->id)->sole()->id)->sole()->skipped_at);
        $settings->setEnabled($inboxOnly, 'test.created', false);
        $this->assertSame(2, $inbox->unreadCountFor($inboxOnly));
    }

    private function runDeliveryWorker(): void
    {
        for ($count = 0; $count < 20 && Queue::size() > 0; $count++) {
            $this->artisan('queue:work', ['connection' => 'database', '--once' => true])->assertSuccessful();
        }
        self::assertSame(0, Queue::size());
    }

    private function recoverAndWork(): void
    {
        $this->service->recover();
        $this->runDeliveryWorker();
    }

    public function test_exhausted_channel_is_terminal_and_retired_type_fails_closed(): void
    {
        $user = $this->manager();
        $this->service->register('test.created', '12', ['id' => 12]);
        StaffFixtureChannel::$fail = true;
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->recoverAndWork();
            $this->travel(35)->minutes();
        }

        $delivery = StaffNotificationDelivery::firstOrFail();
        self::assertSame(5, $delivery->attempts);
        self::assertNotNull($delivery->failed_at);
        $this->recoverAndWork();
        self::assertCount(5, StaffFixtureChannel::$keys);
        self::assertNotNull($this->service->findFor($user, $delivery->notification_id));

        $withoutType = new StaffNotifications(new Registry([], []));
        self::assertNull($withoutType->findFor($user, $delivery->notification_id));
        self::assertFalse($withoutType->markRead($user, $delivery->notification_id));
        StaffFixtureChannel::$fail = false;
        $this->artisan('staff-notifications:reopen-delivery', ['id' => $delivery->id])->assertSuccessful();
        $this->recoverAndWork();
        self::assertNotNull($delivery->fresh()->sent_at);
        self::assertCount(6, StaffFixtureChannel::$keys);
        $this->artisan('staff-notifications:reopen-delivery', ['id' => $delivery->id])->assertFailed();
    }

    public function test_transient_failures_are_resumable_and_permission_is_rechecked(): void
    {
        $user = $this->manager();
        $event = $this->service->register('test.created', '9', ['id' => 9]);
        StaffFixtureEvent::$fail = true;
        $this->recoverAndWork();
        self::assertSame(1, $event->fresh()->attempts);
        $this->assertDatabaseCount('notifications', 0);
        StaffFixtureEvent::$fail = false;
        StaffFixtureChannel::$fail = true;
        $this->travel(3)->minutes();
        $this->recoverAndWork();
        $this->assertDatabaseCount('notifications', 1);
        $delivery = StaffNotificationDelivery::firstOrFail();
        self::assertSame(1, $delivery->attempts);
        self::assertNull($delivery->sent_at);
        $this->recoverAndWork();
        self::assertCount(1, StaffFixtureChannel::$keys);
        $key = StaffFixtureChannel::$keys[0];
        StaffFixtureChannel::$fail = false;
        $this->travel(3)->minutes();
        $this->recoverAndWork();
        self::assertSame([$key, $key], StaffFixtureChannel::$keys);

        $other = $this->service->register('test.created', '10', ['id' => 10]);
        $this->service->processEvent($other->id);
        $user->removeRole('manager');
        $this->recoverAndWork();
        self::assertCount(2, StaffFixtureChannel::$keys);
        $skipped = StaffNotificationDelivery::query()->whereNotNull('skipped_at')->firstOrFail();
        self::assertNull($this->service->findFor($user, $skipped->notification_id));
    }
    public function test_expired_unstarted_claim_is_recovered_but_started_attempt_is_quarantined(): void
    {
        $this->manager();
        $event = $this->service->register('test.created', '20', ['id' => 20]);
        $this->service->processEvent($event->id);
        $delivery = StaffNotificationDelivery::sole();
        $old = $this->service->claimDelivery($delivery->id);
        self::assertNotNull($old);
        self::assertNull($this->service->claimDelivery($delivery->id));
        $this->travel(91)->seconds();
        $new = $this->service->claimDelivery($delivery->id);
        self::assertNotNull($new);
        self::assertNotSame($old, $new);
        self::assertNull($this->service->beginDelivery($delivery->id, $old));
        self::assertFalse($this->service->finishDelivery($delivery->id, $old, null));
        self::assertNotNull($this->service->beginDelivery($delivery->id, $new));
        self::assertSame(1, $delivery->fresh()->attempts);
        // Обрыв между началом попытки и её фиксацией: исход неизвестен.
        $this->travel(91)->seconds();
        $this->recoverAndWork();
        self::assertNotNull($delivery->fresh()->uncertain_at);
        self::assertFalse($this->service->finishDelivery($delivery->id, $new, null));
        $this->recoverAndWork();
        self::assertSame([], StaffFixtureChannel::$keys);
        $this->artisan('staff-notifications:reopen-delivery', ['id' => $delivery->id])->assertFailed();
        $this->artisan('staff-notifications:reopen-delivery', ['id' => $delivery->id, '--confirmed-not-sent' => true])->assertSuccessful();
        $this->recoverAndWork();
        self::assertSame([$delivery->notification_id.':fixture'], StaffFixtureChannel::$keys);
        self::assertNotNull($delivery->fresh()->sent_at);
    }

    public function test_unavailable_async_queue_preserves_delivery_and_resumes_expired_pre_send_claim(): void
    {
        $this->manager();
        $this->service->register('test.created', '25', ['id' => 25]);
        config(['queue.default' => 'sync']);
        $result = $this->service->recover();
        self::assertSame(['events' => 1, 'deliveries' => 0], $result);
        $delivery = StaffNotificationDelivery::sole();
        self::assertSame([], StaffFixtureChannel::$keys);
        self::assertNotNull($this->service->claimDelivery($delivery->id));
        $this->travel(91)->seconds();

        config(['queue.default' => 'database']);
        $this->recoverAndWork();
        self::assertSame([$delivery->notification_id.':fixture'], StaffFixtureChannel::$keys);
        self::assertNotNull($delivery->fresh()->sent_at);
        self::assertSame(1, $delivery->fresh()->attempts);
    }

    public function test_unknown_transport_failure_is_not_replayed_and_changed_settings_skip_delivery(): void
    {
        $manager = $this->manager();
        $this->service->register('test.created', '30', ['id' => 30]);
        StaffFixtureChannel::$ambiguous = true;
        $this->recoverAndWork();
        self::assertNotNull(StaffNotificationDelivery::sole()->uncertain_at);
        $this->travel(35)->minutes();
        $this->recoverAndWork();
        self::assertCount(1, StaffFixtureChannel::$keys);

        $this->service->register('test.created', '31', ['id' => 31]);
        $this->service->recover();
        StaffNotificationPreference::create(['user_id' => $manager->id, 'event_type' => 'test.created', 'channel' => 'fixture', 'enabled' => false]);
        $this->runDeliveryWorker();
        self::assertCount(1, StaffFixtureChannel::$keys);
        self::assertNotNull(StaffNotificationDelivery::whereNull('uncertain_at')->sole()->skipped_at);
        self::assertSame(2, $manager->notifications()->count());
    }
}

final class StaffFixtureEvent implements EventType
{
    public static bool $fail = false;

    public function code(): string { return 'test.created'; }

    public function definition(): array
    {
        return ['title' => 'Событие', 'description' => 'Тест ядра', 'category' => 'Тест', 'channels' => ['fixture' => true]];
    }

    public function payload(array $input): array
    {
        return ['id' => (int) $input['id']];
    }

    public function recipients(array $payload): iterable
    {
        foreach (User::role('manager')->cursor() as $user) {
            yield $user;
            if (self::$fail) {
                throw new RuntimeException('Имитация сбоя после первой записи.');
            }
            yield $user;
        }
    }

    public function allows(User $user, array $payload): bool { return $user->hasRole('manager'); }

    public function message(array $payload): array
    {
        return ['title' => 'Событие', 'body' => 'Объект '.$payload['id']];
    }
}

final class StaffFixtureChannel implements DeliveryChannel
{
    public static bool $fail = false;

    public static bool $ambiguous = false;

    public static array $keys = [];

    public function name(): string { return 'fixture'; }

    public function send(User $recipient, array $message, string $deliveryKey): void
    {
        self::$keys[] = $deliveryKey;
        if (self::$ambiguous) {
            throw new RuntimeException('Нет подтверждения результата транспорта.');
        }
        if (self::$fail) {
            throw new RetryableDeliveryFailure('Транспорт определённо не принял сообщение.');
        }
    }
}
