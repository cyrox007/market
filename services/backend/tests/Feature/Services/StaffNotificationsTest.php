<?php

namespace Tests\Feature\Services;

use App\Models\StaffNotificationDelivery;
use App\Models\StaffNotificationEvent;
use App\Models\StaffNotificationPreference;
use App\Models\User;
use App\Services\StaffNotifications\DeliveryChannel;
use App\Services\StaffNotifications\EventType;
use App\Services\StaffNotifications\Registry;
use App\Services\StaffNotifications\StaffNotifications;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class StaffNotificationsTest extends TestCase
{
    private StaffNotifications $service;

    protected function setUp(): void
    {
        parent::setUp();
        StaffFixtureChannel::$fail = false;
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
        $this->artisan('staff-notifications:recover')->assertSuccessful();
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

    public function test_exhausted_channel_is_terminal_and_retired_type_fails_closed(): void
    {
        $user = $this->manager();
        $this->service->register('test.created', '12', ['id' => 12]);
        StaffFixtureChannel::$fail = true;
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->service->recover();
            $this->travel(35)->minutes();
        }

        $delivery = StaffNotificationDelivery::firstOrFail();
        self::assertSame(5, $delivery->attempts);
        self::assertNotNull($delivery->failed_at);
        $this->service->recover();
        self::assertCount(5, StaffFixtureChannel::$keys);
        self::assertNotNull($this->service->findFor($user, $delivery->notification_id));

        $withoutType = new StaffNotifications(new Registry([], []));
        self::assertNull($withoutType->findFor($user, $delivery->notification_id));
        self::assertFalse($withoutType->markRead($user, $delivery->notification_id));
    }

    public function test_transient_failures_are_resumable_and_permission_is_rechecked(): void
    {
        $user = $this->manager();
        $event = $this->service->register('test.created', '9', ['id' => 9]);
        StaffFixtureEvent::$fail = true;
        $this->service->recover();
        self::assertSame(1, $event->fresh()->attempts);
        $this->assertDatabaseCount('notifications', 0);
        StaffFixtureEvent::$fail = false;
        StaffFixtureChannel::$fail = true;
        $this->travel(3)->minutes();
        $this->service->recover();
        $this->assertDatabaseCount('notifications', 1);
        $delivery = StaffNotificationDelivery::firstOrFail();
        self::assertSame(1, $delivery->attempts);
        self::assertNull($delivery->sent_at);
        $this->service->recover();
        self::assertCount(1, StaffFixtureChannel::$keys);
        $key = StaffFixtureChannel::$keys[0];
        StaffFixtureChannel::$fail = false;
        $this->travel(3)->minutes();
        $this->service->recover();
        self::assertSame([$key, $key], StaffFixtureChannel::$keys);

        $other = $this->service->register('test.created', '10', ['id' => 10]);
        $this->service->processEvent($other->id);
        $user->removeRole('manager');
        $this->service->recover();
        self::assertCount(2, StaffFixtureChannel::$keys);
        $skipped = StaffNotificationDelivery::query()->whereNotNull('skipped_at')->firstOrFail();
        self::assertNull($this->service->findFor($user, $skipped->notification_id));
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

    public static array $keys = [];

    public function name(): string { return 'fixture'; }

    public function send(User $recipient, array $message, string $deliveryKey): void
    {
        self::$keys[] = $deliveryKey;
        if (self::$fail) {
            throw new RuntimeException('Имитация сбоя канала.');
        }
    }
}
