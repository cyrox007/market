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
use Spatie\Permission\Models\Permission;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use PHPUnit\Framework\Attributes\Group;
use Spatie\Permission\Models\Role;

final class StaffNotificationsTest extends TestCase
{
    private StaffNotifications $service;

    private User $operator;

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
        config(['activity_audit.enabled' => true]);
        // Отдельный оператор не является получателем fixture manager events.
        $this->operator = User::factory()->create()->assignRole(Role::findOrCreate('viewer', 'web'));
        foreach (['recover staff_notifications', 'viewQuarantine staff_notifications'] as $name) {
            $this->operator->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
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
        $this->artisan('staff-notifications:recover', ['--actor' => $this->operator->id])->assertSuccessful();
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
        $this->artisan('staff-notifications:recover', ['--actor' => $this->operator->id])->assertSuccessful();
        self::assertSame([], StaffFixtureChannel::$keys);
        self::assertSame(1, Queue::size());
        $this->artisan('staff-notifications:recover', ['--actor' => $this->operator->id])->assertSuccessful();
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
        $this->artisan('staff-notifications:reopen-delivery', ['id' => $delivery->id, '--actor' => $this->operator->id])->assertSuccessful();
        $this->recoverAndWork();
        self::assertNotNull($delivery->fresh()->sent_at);
        self::assertCount(6, StaffFixtureChannel::$keys);
        $this->artisan('staff-notifications:reopen-delivery', ['id' => $delivery->id, '--actor' => $this->operator->id])->assertFailed();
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
        $this->artisan('staff-notifications:reopen-delivery', ['id' => $delivery->id, '--actor' => $this->operator->id])->assertFailed();
        $this->artisan('staff-notifications:reopen-delivery', ['id' => $delivery->id, '--actor' => $this->operator->id,
            '--confirmed-not-sent' => true, '--worker-stopped' => true])->assertSuccessful();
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
        self::assertSame(['events' => 1, 'deliveries' => 0], array_intersect_key($result, array_flip(['events', 'deliveries'])));
        self::assertSame('partial', $result['status']);
        self::assertSame('queue_driver_unavailable', $result['reason_code']);
        self::assertSame(1, $result['deferred']);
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

    #[Group('n06')]
    public function test_manual_recovery_requires_an_authorized_staff_actor_and_enabled_audit(): void
    {
        $event = $this->service->register('test.created', 'n06-audit', ['id' => 113, 'secret' => 'N06_PRIVATE_CANARY']);
        $buyer = User::factory()->create();
        $buyer->givePermissionTo(Permission::findOrCreate('recover staff_notifications', 'web'));
        $this->artisan('staff-notifications:recover')->assertFailed();
        $this->artisan('staff-notifications:recover', ['--actor' => $buyer->id])->assertFailed();
        config(['activity_audit.enabled' => false]);
        $this->artisan('staff-notifications:recover', ['--actor' => $this->operator->id])->assertFailed();
        self::assertNull($event->fresh()->processed_at);
        config(['activity_audit.enabled' => true]);
        $this->artisan('staff-notifications:recover', ['--actor' => $this->operator->id, '--limit' => 999])->assertSuccessful();
        self::assertNotNull($event->fresh()->processed_at);
        $audit = DB::table('activity_audit_events')->where('actor_id', $this->operator->id)
            ->whereIn('event_type', ['staff_notifications.recover_started', 'staff_notifications.recover_completed'])
            ->orderBy('id')->get();
        self::assertCount(2, $audit);
        self::assertSame(['staff_notifications.recover_started', 'staff_notifications.recover_completed'], $audit->pluck('event_type')->all());
        $details = json_decode($audit[1]->details, true);
        $expected = ['limit' => 500, 'events' => 1, 'deliveries' => 0,
            'events_selected' => 1, 'deliveries_selected' => 0, 'dispatch_initiated' => 0,
            'dispatch_errors' => 0, 'skipped' => 0, 'quarantined' => 0, 'deferred' => 0,
            'status' => 'completed'];
        ksort($expected);
        ksort($details);
        self::assertSame($expected, $details);
        self::assertStringNotContainsString('N06_PRIVATE_CANARY', json_encode($audit));
        $status = app(\App\Services\StaffNotifications\StaffNotificationRecoveryStatus::class)->latest();
        self::assertSame('completed', $status['result']);
        self::assertSame(1, $status['events']);
        // Внутренний scheduled путь не подменяет manual actor.
        $this->artisan('staff-notifications:recover', ['--scheduled' => true])->assertFailed();
        config(['staff_notifications.recovery_enabled' => true]);
        $this->artisan('staff-notifications:recover', ['--scheduled' => true, '--actor' => $this->operator->id])->assertFailed();
        $this->artisan('staff-notifications:recover', ['--scheduled' => true])->assertSuccessful();
        self::assertSame(2, DB::table('activity_audit_events')->where('actor_id', $this->operator->id)
            ->whereIn('event_type', ['staff_notifications.recover_started', 'staff_notifications.recover_completed'])->count());
    }

    #[Group('n06')]
    public function test_manual_uncertain_reopen_checks_permission_attestation_and_current_subscription(): void
    {
        $manager = $this->manager();
        $event = $this->service->register('test.created', 'n06-uncertain', ['id' => 114]);
        $this->service->processEvent($event->id);
        $delivery = StaffNotificationDelivery::sole();
        $lease = $this->service->claimDelivery($delivery->id);
        self::assertNotNull($lease);
        self::assertNotNull($this->service->beginDelivery($delivery->id, $lease));
        self::assertTrue($this->service->finishDelivery($delivery->id, $lease, new RuntimeException('N06_RAW_EXCEPTION_CANARY')));
        $before = $delivery->fresh()->getRawOriginal();
        self::assertSame('transport_uncertain', $before['reason_code']);
        $args = ['id' => $delivery->id, '--actor' => $this->operator->id, '--confirmed-not-sent' => true];
        $this->artisan('staff-notifications:reopen-delivery', $args)->assertFailed();
        $args['--worker-stopped'] = true;
        $permission = Permission::findOrCreate('viewQuarantine staff_notifications', 'web');
        $this->operator->revokePermissionTo($permission);
        $this->artisan('staff-notifications:reopen-delivery', $args)->assertFailed();
        $this->operator->givePermissionTo($permission);
        $settings = app(StaffNotificationSubscriptions::class);
        $settings->setEnabled($manager, 'test.created', false);
        $this->artisan('staff-notifications:reopen-delivery', $args)->assertFailed();
        $settings->setEnabled($manager, 'test.created', true);
        $this->artisan('staff-notifications:reopen-delivery', $args)->assertFailed();
        self::assertSame($before, $delivery->fresh()->getRawOriginal());
        $entries = DB::table('activity_audit_events')->where('event_type', 'staff_notifications.reopen_delivery')
            ->where('subject_id', $delivery->id)->get();
        self::assertCount(4, $entries);
        self::assertTrue($entries->every(fn ($entry) => $entry->result === 'denied' && $entry->actor_id === $this->operator->id));
        self::assertStringNotContainsString('N06_RAW_EXCEPTION_CANARY', json_encode($entries));

        // Новый допустимый факт после watermark; старое событие не оживает.
        $cutoff = StaffNotificationPreference::query()->where('user_id', $manager->id)->max('enabled_since');
        $expression = \App\Services\StaffNotifications\StaffNotificationClock::databaseTimestamp()->getValue(DB::connection()->getQueryGrammar());
        $deadline = hrtime(true) + 2_000_000_000;
        while (strcmp((string) DB::scalar('SELECT '.$expression), (string) $cutoff) <= 0) {
            self::assertLessThan($deadline, hrtime(true));
        }
        $next = $this->service->register('test.created', 'n06-current', ['id' => 115]);
        $this->service->processEvent($next->id);
        $current = StaffNotificationDelivery::query()->where('id', '!=', $delivery->id)->sole();
        $token = $this->service->claimDelivery($current->id);
        self::assertNotNull($this->service->beginDelivery($current->id, $token));
        self::assertTrue($this->service->finishDelivery($current->id, $token, new RuntimeException('N06_RAW_EXCEPTION_CANARY')));
        $args['id'] = $current->id;
        $this->artisan('staff-notifications:reopen-delivery', $args)->assertSuccessful();
        self::assertSame($current->notification_id, $current->fresh()->notification_id);
        self::assertNull($current->fresh()->uncertain_at);
        self::assertSame('operator_reopened', $current->fresh()->reason_code);
        $entry = DB::table('activity_audit_events')->where('event_type', 'staff_notifications.reopen_delivery')
            ->where('subject_id', $current->id)->sole();
        self::assertSame('success', $entry->result);
        self::assertSame($this->operator->id, $entry->actor_id);
        $details = json_decode($entry->details, true);
        ksort($details); // JSON object key order is not a storage contract.
        self::assertSame(['confirmed_not_sent' => true, 'previous_reason_code' => 'transport_uncertain', 'worker_stopped' => true], $details);
        $this->recoverAndWork();
        self::assertNotNull($current->fresh()->sent_at);
        self::assertSame($before, $delivery->fresh()->getRawOriginal());
    }

    #[Group('n06')]
    public function test_expired_started_attempt_is_quarantined_without_an_async_worker_and_migration_is_reversible(): void
    {
        $this->manager();
        $event = $this->service->register('test.created', 'n06-expired', ['id' => 116]);
        $this->service->processEvent($event->id);
        $delivery = StaffNotificationDelivery::sole();
        $lease = $this->service->claimDelivery($delivery->id);
        self::assertNotNull($this->service->beginDelivery($delivery->id, $lease));
        config(['queue.default' => 'sync']);
        $this->travel(91)->seconds();
        $result = $this->service->recover();
        self::assertSame('completed', $result['status']);
        self::assertSame(1, $result['quarantined']);
        self::assertSame(0, $result['dispatch_initiated']);
        $fresh = $delivery->fresh();
        self::assertNotNull($fresh->uncertain_at);
        self::assertSame('lease_expired_after_start', $fresh->reason_code);
        self::assertNotNull($fresh->reason_at);
        self::assertFalse($this->service->finishDelivery($delivery->id, $lease, null));
        self::assertSame([], StaffFixtureChannel::$keys);
        $identity = $fresh->only(['id', 'notification_id', 'channel', 'attempts', 'uncertain_at', 'failed_at']);
        $migration = require database_path('migrations/2026_12_22_150000_add_staff_notification_diagnostic_reasons.php');
        $migration->down();
        $migration->up();
        $legacy = $delivery->fresh();
        self::assertSame($identity, $legacy->only(array_keys($identity)));
        self::assertNull($legacy->reason_code);
        self::assertNull($legacy->reason_at);
        self::assertNotNull($event->fresh()->processed_at);
    }


    #[Group('n06')]
    public function test_broker_push_failure_does_not_prevent_quarantine_of_later_selected_started_row(): void
    {
        $this->manager();
        $first = $this->service->register('test.created', 'n06-broker-first', ['id' => 118]);
        $this->service->processEvent($first->id);
        $pending = StaffNotificationDelivery::sole();
        $second = $this->service->register('test.created', 'n06-broker-second', ['id' => 119]);
        $this->service->processEvent($second->id);
        $started = StaffNotificationDelivery::query()->where('id', '!=', $pending->id)->sole();
        $token = $this->service->claimDelivery($started->id);
        self::assertNotNull($this->service->beginDelivery($started->id, $token));
        $this->travel(91)->seconds();
        // Отдельное имя подключения исключает уже созданный queue instance.
        config(['queue.default' => 'n06-unavailable-db',
            'queue.connections.n06-unavailable-db' => [
                'driver' => 'database', 'connection' => null, 'table' => 'n06_unavailable_jobs',
                'queue' => 'default', 'retry_after' => 90, 'after_commit' => false,
            ],
        ]);
        $result = $this->service->recover();
        self::assertSame('partial', $result['status']);
        self::assertSame('queue_dispatch_failed', $result['reason_code']);
        self::assertSame(0, $result['deliveries']);
        self::assertSame(2, $result['deliveries_selected']);
        self::assertSame(0, $result['deferred']);
        self::assertSame(1, $result['dispatch_initiated']);
        self::assertSame(1, $result['dispatch_errors']);
        self::assertSame(1, $result['quarantined']);
        self::assertSame('queue_dispatch_failed', $pending->fresh()->reason_code);
        self::assertSame(0, (int) $pending->fresh()->attempts);
        self::assertSame('lease_expired_after_start', $started->fresh()->reason_code);
        self::assertNotNull($started->fresh()->uncertain_at);
        self::assertSame([], StaffFixtureChannel::$keys);
    }

    #[Group('n06')]
    public function test_reopen_rolls_back_when_required_audit_write_fails(): void
    {
        $this->manager();
        $event = $this->service->register('test.created', 'n06-audit-rollback', ['id' => 117]);
        $this->service->processEvent($event->id);
        $delivery = StaffNotificationDelivery::sole();
        $token = $this->service->claimDelivery($delivery->id);
        self::assertNotNull($this->service->beginDelivery($delivery->id, $token));
        self::assertTrue($this->service->finishDelivery($delivery->id, $token, new \App\Services\StaffNotifications\PermanentDeliveryFailure('N06_RAW_EXCEPTION_CANARY')));
        $before = $delivery->fresh()->getRawOriginal();
        \Illuminate\Support\Facades\Schema::drop('activity_audit_events');
        $this->artisan('staff-notifications:reopen-delivery', ['id' => $delivery->id, '--actor' => $this->operator->id])->assertFailed();
        self::assertSame($before, $delivery->fresh()->getRawOriginal());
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
