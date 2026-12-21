<?php

namespace Tests\Feature\Services;

use App\Models\StaffNotificationEvent;
use App\Models\User;
use App\Services\StaffNotifications\EventType;
use App\Services\StaffNotifications\Registry;
use App\Services\StaffNotifications\StaffNotificationAccess;
use App\Services\StaffNotifications\StaffNotificationInbox;
use App\Services\StaffNotifications\StaffNotifications;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class StaffNotificationInboxTest extends TestCase
{
    private StaffNotificationInbox $inbox;

    private StaffNotifications $writer;

    protected function setUp(): void
    {
        parent::setUp();
        StaffInboxFixtureType::$visibleObjects = [1, 2, 3];
        $registry = new Registry(['inbox.fixture' => StaffInboxFixtureType::class]);
        $this->inbox = new StaffNotificationInbox(new StaffNotificationAccess($registry));
        $this->writer = new StaffNotifications($registry);
    }

    public function test_list_and_badge_follow_owner_current_permissions_and_filament_format(): void
    {
        $manager = $this->manager();
        $colleague = $this->manager();
        $outsider = User::factory()->create();
        $first = $this->writer->register('inbox.fixture', '1', ['object' => 1]);
        $this->writer->processEvent($first->id);
        $mine = $manager->notifications()->firstOrFail();
        $other = $colleague->notifications()->firstOrFail();
        $this->assertNotSame($mine->id, $other->id);
        $this->assertSame([$mine->id], $this->inbox->recentFor($manager)->modelKeys());
        $this->assertSame([$other->id], $this->inbox->recentFor($colleague)->modelKeys());
        $this->assertSame(1, $this->inbox->unreadCountFor($manager));
        $this->assertSame(0, $this->inbox->unreadCountFor($outsider));
        $this->assertTrue($this->inbox->recentFor($outsider)->isEmpty());

        $renderable = FilamentNotification::fromDatabase($this->inbox->recentFor($manager)->firstOrFail());
        $this->assertSame($mine->id, $renderable->getId());
        $this->assertSame('Служебное событие', $renderable->getTitle());
        $this->assertSame('Объект 1', $renderable->getBody());

        $this->assertTrue($this->writer->markRead($manager, $mine->id));
        $this->assertSame(0, $this->inbox->unreadCountFor($manager));
        $this->assertSame(1, $this->inbox->unreadCountFor($colleague));

        $second = $this->writer->register('inbox.fixture', '2', ['object' => 2]);
        $this->writer->processEvent($second->id);
        StaffInboxFixtureType::$visibleObjects = [1];
        $this->assertSame([$mine->id], $this->inbox->recentFor($manager)->modelKeys());
        $this->assertSame(0, $this->inbox->unreadCountFor($manager));
        $this->assertSame(1, $this->inbox->unreadCountFor($colleague));

        // Use the stale instance on purpose: the access check must reload roles.
        $manager->load('roles');
        $manager->fresh()->removeRole('manager');
        $this->assertTrue($this->inbox->recentFor($manager)->isEmpty());
        $this->assertSame(0, $this->inbox->unreadCountFor($manager));

        $retired = new StaffNotificationInbox(new StaffNotificationAccess(new Registry([])));
        $this->assertTrue($retired->recentFor($colleague)->isEmpty());
        $this->assertSame(0, $retired->unreadCountFor($colleague));
    }

    public function test_denied_batch_does_not_hide_older_allowed_entries_or_inflate_badge(): void
    {
        $manager = $this->manager();
        $this->insertNotification($manager, 1, now()->subMinutes(3), 'non-staff', true);
        $record = $this->insertNotification($manager, 1, now()->subMinutes(2), 'filament');
        $read = $this->insertNotification($manager, 2, now()->subMinute(), 'filament');
        $read->markAsRead();
        $extra = $this->insertNotification($manager, 3, now(), 'other-format');
        $this->assertNotNull($extra->staff_event_id);

        for ($i = 0; $i < 102; $i++) {
            $this->insertNotification($manager, 999, now(), 'filament');
        }

        $this->assertSame([$read->id], $this->inbox->recentFor($manager, 1)->modelKeys());
        $this->assertSame([$read->id, $record->id], $this->inbox->recentFor($manager)->modelKeys());
        $this->assertSame(1, $this->inbox->unreadCountFor($manager));
    }

    private function manager(): User
    {
        return User::factory()->create()->assignRole(Role::findOrCreate('manager', 'web'));
    }

    private function insertNotification(User $user, int $object, \DateTimeInterface $created, string $format, bool $nonStaff = false): DatabaseNotification
    {
        $id = (string) Str::uuid();
        $event = $nonStaff ? null : StaffNotificationEvent::query()->create([
            'event_key' => 'inbox.fixture:'.$id,
            'type' => 'inbox.fixture',
            'payload' => ['object' => $object],
            'available_at' => $created,
            'processed_at' => $created,
        ]);

        return $user->notifications()->create([
            'id' => $id,
            'type' => 'inbox.fixture',
            'staff_event_id' => $event?->id,
            'data' => ['format' => $format, 'title' => 'Служебное событие'],
            'created_at' => $created,
        ]);
    }
}

final class StaffInboxFixtureType implements EventType
{
    /** @var list<int> */
    public static array $visibleObjects = [];

    public function code(): string
    {
        return 'inbox.fixture';
    }

    public function definition(): array
    {
        return ['title' => 'Служебное событие', 'description' => 'Тест истории', 'category' => 'Тест', 'channels' => []];
    }

    public function payload(array $input): array
    {
        return ['object' => (int) $input['object']];
    }

    public function recipients(array $payload): iterable
    {
        return User::role('manager')->get();
    }

    public function allows(User $user, array $payload): bool
    {
        return $user->hasRole('manager') && in_array($payload['object'], self::$visibleObjects, true);
    }

    public function message(array $payload): array
    {
        return ['title' => 'Служебное событие', 'body' => 'Объект '.$payload['object']];
    }
}
