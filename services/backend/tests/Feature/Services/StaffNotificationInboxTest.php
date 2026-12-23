<?php

namespace Tests\Feature\Services;

use App\Filament\Resources\Products\ProductResource;
use App\Models\Product\Product;
use App\Models\StaffNotificationEvent;
use App\Models\User;
use App\Services\StaffNotifications\BatchAuthorizesStaffNotifications;
use App\Services\StaffNotifications\LinksStaffNotificationTarget;
use App\Services\StaffNotifications\Registry;
use App\Services\StaffNotifications\StaffNotificationAccess;
use App\Services\StaffNotifications\StaffNotificationInbox;
use App\Services\StaffNotifications\StaffNotificationTarget;
use App\Services\StaffNotifications\StaffNotifications;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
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

        // Более целого пакета скрытых записей с одинаковым временем:
        // следующая выборка должна объединить оставшийся диапазон ID и старые даты.
        $hiddenStamp = now();
        for ($i = 0; $i < 202; $i++) {
            $this->insertNotification($manager, 999, $hiddenStamp, 'filament');
        }

        $this->assertSame([$read->id], $this->inbox->recentFor($manager, 1)->modelKeys());
        $this->assertSame([$read->id, $record->id], $this->inbox->recentFor($manager)->modelKeys());
        $this->assertSame(1, $this->inbox->unreadCountFor($manager));
    }

    public function test_keyset_same_timestamp_and_bulk_apply_only_to_authorized_owner_rows(): void
    {
        $manager = $this->manager();
        $colleague = $this->manager();
        $stamp = now()->subMinute();
        $ids = [];
        for ($i = 0; $i < 25; $i++) {
            $ids[] = $this->insertNotification($manager, 1, $stamp, 'filament')->id;
        }
        $hidden = $this->insertNotification($manager, 999, $stamp, 'filament');
        $foreign = $this->insertNotification($colleague, 1, $stamp, 'filament');
        $badFormat = $this->insertNotification($manager, 1, $stamp, 'other');
        $newest = $this->insertNotification($manager, 1, now(), 'filament')->id;

        rsort($ids, SORT_STRING);
        array_unshift($ids, $newest);
        $seen = [];
        $cursor = null;
        do {
            $page = $this->inbox->pageFor($manager, 7, true, $cursor);
            self::assertLessThanOrEqual(7, $page['notifications']->count());
            $seen = array_merge($seen, $page['notifications']->modelKeys());
            $cursor = $page['next'];
        } while ($cursor);
        self::assertSame($ids, $seen);
        self::assertSame(26, $this->inbox->unreadCountFor($manager));

        self::assertFalse($this->writer->markRead($manager, $foreign->id));
        self::assertFalse($this->writer->markRead($manager, $badFormat->id));
        self::assertFalse($this->writer->markRead($manager, $hidden->id));
        self::assertSame(26, $this->inbox->markAllRead($manager));
        self::assertSame(0, $this->inbox->unreadCountFor($manager));
        self::assertSame(0, $this->inbox->markAllRead($manager));
        self::assertSame(1, $this->inbox->unreadCountFor($colleague));
        self::assertNull($hidden->fresh()->read_at);
        self::assertNull($badFormat->fresh()->read_at);
        self::assertNull($foreign->fresh()->read_at);

        $manager->removeRole('manager');
        self::assertSame(0, $this->inbox->markAllRead($manager));
    }

    public function test_cursor_advances_across_empty_candidate_batches_and_preserves_filters(): void
    {
        $manager = $this->manager();
        $colleague = $this->manager();
        $stamp = now()->subMinutes(2);
        $old = $this->insertNotification($manager, 1, $stamp->copy()->subSecond(), 'filament');
        $read = $this->insertNotification($manager, 2, $stamp->copy()->subSecond(), 'filament');
        $read->markAsRead();
        $hidden = $this->insertNotification($manager, 999, $stamp, 'filament');
        $format = $this->insertNotification($manager, 1, $stamp, 'other');
        $invisible = $this->insertNotification($manager, 1, $stamp, 'filament');
        $invisible->update(['data' => ['format' => 'filament', 'staff_inbox_visible' => false]]);
        $wrongType = $this->insertNotification($manager, 1, $stamp, 'filament');
        $wrongType->update(['type' => 'wrong.type']);
        $foreign = $this->insertNotification($colleague, 1, $stamp, 'filament');

        // Более двух пакетов физических строк без служебного события:
        // в том числе более пакета с одинаковым timestamp. Они не должны
        // останавливать сканирование и не должны попасть в результат.
        $rows = [];
        for ($i = 0; $i < 450; $i++) {
            $rows[] = [
                'id' => (string) Str::uuid(), 'type' => 'external.notification',
                'notifiable_id' => $manager->id, 'notifiable_type' => $manager->getMorphClass(),
                'staff_event_id' => null, 'data' => json_encode(['format' => 'filament'], JSON_THROW_ON_ERROR),
                'created_at' => $i < 250 ? $stamp : $stamp->copy()->addSecond(), 'updated_at' => $stamp,
                'read_at' => null,
            ];
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('notifications')->insert($chunk);
        }

        $cursor = ['created_at' => $stamp->copy()->addSeconds(2)->format('Y-m-d H:i:s'), 'id' => (string) Str::uuid()];
        $page = $this->inbox->pageFor($manager, 1, true, $cursor);
        self::assertSame([$old->id], $page['notifications']->modelKeys());
        self::assertNull($page['next']);
        $ids = [$old->id, $read->id];
        rsort($ids, SORT_STRING);
        $page = $this->inbox->pageFor($manager, 1, false, $cursor);
        self::assertSame([$ids[0]], $page['notifications']->modelKeys());
        self::assertNotNull($page['next']);
        $next = $this->inbox->pageFor($manager, 1, false, $page['next']);
        self::assertSame([$ids[1]], $next['notifications']->modelKeys());
        self::assertNull($next['next']);

        self::assertSame(1, $this->inbox->unreadCountFor($manager));
        self::assertSame(1, $this->inbox->markAllRead($manager));
        self::assertSame(0, $this->inbox->unreadCountFor($manager));
        foreach ([$hidden, $format, $invisible, $wrongType, $foreign] as $notification) {
            self::assertNull($notification->fresh()->read_at);
        }
        self::assertSame(450, DB::table('notifications')->where('notifiable_id', $manager->id)
            ->whereNull('staff_event_id')->whereNull('read_at')->count());
    }

    public function test_badge_mixed_uuid_batches_use_exact_current_acl_and_filters(): void
    {
        $manager = $this->manager();
        $colleague = $this->manager();
        $stamp = now()->subMinute();
        $expected = $afterRevocation = 0;
        for ($i = 0; $i < 420; $i++) {
            $object = $i % 3 === 0 ? 999 : ($i % 2 === 0 ? 1 : 2);
            $format = $i % 13 === 0 ? 'external' : 'filament';
            $note = $this->insertNotification($manager, $object, $stamp->copy()->subSeconds($i % 5), $format);
            $read = $i % 7 === 0;
            $hidden = $i % 11 === 0;
            $mismatched = $i % 17 === 0;
            if ($read) {
                $note->markAsRead();
            }
            if ($hidden) {
                $note->update(['data' => ['format' => $format, 'staff_inbox_visible' => false]]);
            }
            if ($mismatched) {
                $note->update(['type' => 'wrong.type']);
            }
            if ($format === 'filament' && ! $read && ! $hidden && ! $mismatched && $object !== 999) {
                $expected++;
                $afterRevocation += (int) ($object === 1);
            }
        }
        $this->insertNotification($colleague, 1, $stamp, 'filament');
        $this->insertNotification($manager, 1, $stamp, 'filament', true);

        StaffInboxFixtureType::$batches = 0;
        self::assertSame($expected, $this->inbox->unreadCountFor($manager));
        self::assertGreaterThan(1, StaffInboxFixtureType::$batches, 'Должен быть пройден хотя бы один курсор пакета.');
        StaffInboxFixtureType::$visibleObjects = [1];
        self::assertSame($afterRevocation, $this->inbox->unreadCountFor($manager));
        self::assertSame(1, $this->inbox->unreadCountFor($colleague));
    }

    public function test_badge_uses_projected_batches_without_n_plus_one_or_body_models(): void
    {
        $manager = $this->manager();
        $stamp = now();
        for ($i = 0; $i < 201; $i++) {
            $this->insertNotification($manager, $i % 3 ? 1 : 999, $stamp, 'filament');
        }
        StaffInboxFixtureType::$batches = 0;
        DB::enableQueryLog();
        try {
            self::assertSame(134, $this->inbox->unreadCountFor($manager));
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        self::assertSame(2, StaffInboxFixtureType::$batches);
        self::assertLessThanOrEqual(8, count($queries));
        $reads = array_filter($queries, static fn (array $statement): bool => str_contains($statement['query'], 'notifications'));
        self::assertCount(2, $reads);
        foreach ($reads as $statement) {
            self::assertStringNotContainsString('select *', strtolower($statement['query']));
        }
    }

    public function test_target_requires_authenticated_owner_current_event_and_real_resource_permission(): void
    {
        $manager = $this->manager();
        $manager->givePermissionTo(Permission::findOrCreate('update products', 'web'));
        $colleague = $this->manager();
        $product = Product::factory()->create();
        StaffInboxFixtureType::$visibleObjects = [$product->getKey()];
        $mine = $this->insertNotification($manager, $product->getKey(), now(), 'filament');
        $foreign = $this->insertNotification($colleague, $product->getKey(), now(), 'filament');

        self::assertTrue($this->inbox->hasTarget('inbox.fixture'));
        self::assertFalse($this->inbox->hasTarget('unregistered'));
        self::assertNull($this->inbox->targetUrlFor($manager, $mine->id));
        $this->actingAs($manager, 'web');
        self::assertSame(
            ProductResource::getUrl('edit', ['record' => $product], isAbsolute: false, panel: 'admin_sv'),
            $this->inbox->targetUrlFor($manager, $mine->id),
        );
        // Старый тип может формировать штатную внутреннюю ссылку, но внешний
        // URL без явно определённой выборки получателя закрыт.
        $links = new \App\Services\StaffNotifications\StaffNotificationLinks(
            new StaffNotificationAccess(new Registry(['inbox.fixture' => StaffInboxFixtureType::class]))
        );
        self::assertNull($links->absoluteFor(StaffNotificationEvent::findOrFail($mine->staff_event_id), $manager));
        self::assertNull($this->inbox->targetUrlFor($manager, $foreign->id));
        self::assertNull($this->inbox->targetUrlFor($colleague, $foreign->id));

        StaffInboxFixtureType::$visibleObjects = [];
        self::assertNull($this->inbox->targetUrlFor($manager, $mine->id));
        StaffInboxFixtureType::$visibleObjects = [$product->getKey()];
        $manager->revokePermissionTo('update products');
        self::assertNull($this->inbox->targetUrlFor($manager, $mine->id));
        $manager->givePermissionTo('update products');
        $product->delete();
        self::assertNull($this->inbox->targetUrlFor($manager, $mine->id));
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

final class StaffInboxFixtureType implements BatchAuthorizesStaffNotifications, LinksStaffNotificationTarget
{
    /** @var list<int> */
    public static array $visibleObjects = [];

    public static int $batches = 0;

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

    public function allowedEventIds(User $user, Collection $events): array
    {
        self::$batches++;

        return $events->filter(fn (StaffNotificationEvent $event): bool => $this->allows($user, $event->payload))
            ->pluck('id')->all();
    }

    public function target(array $payload): ?StaffNotificationTarget
    {
        return new StaffNotificationTarget(ProductResource::class, (int) $payload['object'], 'edit');
    }

    public function message(array $payload): array
    {
        return ['title' => 'Служебное событие', 'body' => 'Объект '.$payload['object']];
    }
}
