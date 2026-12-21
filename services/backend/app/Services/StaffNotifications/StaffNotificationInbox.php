<?php

namespace App\Services\StaffNotifications;

use App\Models\StaffNotificationEvent;
use App\Models\User;
use DateTimeImmutable;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Str;
use InvalidArgumentException;
use stdClass;

final class StaffNotificationInbox
{
    private const BATCH_SIZE = 200;

    public function __construct(private StaffNotificationAccess $access) {}

    /** @return Collection<int, DatabaseNotification> */
    public function recentFor(User $user, int $limit = 50): Collection
    {
        return $this->pageFor($user, $limit)['notifications'];
    }

    /**
     * @param  array{created_at:string,id:string}|null  $before
     * @return array{notifications:Collection<int, DatabaseNotification>,next:?array{created_at:string,id:string}}
     */
    public function pageFor(User $user, int $limit = 20, bool $unreadOnly = false, ?array $before = null): array
    {
        $this->validateCursor($before);
        $recipient = $this->access->freshRecipient($user);
        $limit = max(1, min($limit, 100));
        $rows = [];
        if ($recipient) {
            foreach ($this->visibleBatches($recipient, $unreadOnly, $before) as $batch) {
                foreach ($batch as $row) {
                    $rows[] = $row;
                    if (count($rows) > $limit) {
                        break 2;
                    }
                }
            }
        }

        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $models = new Collection;
        if ($rows !== []) {
            $ids = array_column($rows, 'id');
            // Полный текст нужен только для записей, которые действительно попали на страницу.
            $found = $this->candidates($recipient, $unreadOnly)->whereKey($ids)->get()->keyBy('id');
            foreach ($ids as $id) {
                if ($found->has($id)) {
                    $models->push($found->get($id));
                }
            }
        }

        return ['notifications' => $models, 'next' => $more ? $this->cursor($rows[array_key_last($rows)]) : null];
    }

    public function unreadCountFor(User $user): int
    {
        return $this->unreadCountIfAuthorized($user) ?? 0;
    }

    public function unreadCountIfAuthorized(User $user): ?int
    {
        $recipient = $this->access->freshRecipient($user);
        if (! $recipient) {
            return null;
        }

        $count = 0;
        foreach ($this->visibleBatches($recipient, true) as $batch) {
            $count += count($batch);
        }

        return $count;
    }

    public function markAllRead(User $user): int
    {
        $recipient = $this->access->freshRecipient($user);
        if (! $recipient) {
            return 0;
        }

        $updated = 0;
        $readAt = now();
        foreach ($this->visibleBatches($recipient, true, refreshRecipient: true) as $batch) {
            if ($batch !== []) {
                $updated += $this->candidates($recipient, true)->whereKey(array_column($batch, 'id'))->reorder()
                    ->update(['read_at' => $readAt]);
            }
        }

        return $updated;
    }

    public function hasTarget(string $type): bool
    {
        return $this->access->hasTarget($type);
    }

    public function targetUrlFor(User $user, string $notificationId): ?string
    {
        if (! Str::isUuid($notificationId)) {
            return null;
        }
        $recipient = $this->access->freshRecipient($user);
        $panel = Filament::getPanel('admin_sv', true);
        if (! $recipient || ! $panel ||
            (string) auth($panel->getAuthGuard())->id() !== (string) $recipient->getKey()) {
            return null;
        }

        $notification = $this->candidates($recipient, false)->find($notificationId);
        $event = $notification ? StaffNotificationEvent::query()->find($notification->staff_event_id) : null;
        if (! $event || $notification->type !== $event->type) {
            return null;
        }

        $target = $this->access->linkedTarget($event, $recipient);
        if (! $target || ! is_subclass_of($target->resource, Resource::class)
            || ! in_array($target->resource, $panel->getResources(), true)
            || ! in_array($target->page, ['view', 'edit'], true)) {
            return null;
        }

        $resource = $target->resource;
        if (! $resource::hasPage($target->page)) {
            return null;
        }

        // Запрос ресурса сохраняет его собственные ограничения; авторизация
        // проверки view/edit останется в силе и на самой странице Filament.
        $record = $resource::getEloquentQuery()->whereKey($target->recordKey)->first();
        if (! $record || ! (match ($target->page) {
            'view' => $resource::canView($record),
            'edit' => $resource::canEdit($record),
        })) {
            return null;
        }

        return $resource::getUrl($target->page, ['record' => $record], isAbsolute: false, panel: 'admin_sv');
    }

    private function candidates(User $recipient, bool $unreadOnly): MorphMany
    {
        $query = $recipient->notifications()
            ->whereNotNull('staff_event_id')
            ->whereNotNull('created_at')
            ->where('data->format', 'filament');
        if ($unreadOnly) {
            $query->whereNull('read_at');
        }

        return $query;
    }

    /**
     * @param  array{created_at:string,id:string}|null  $before
     * @return iterable<list<stdClass>>
     */
    private function visibleBatches(User $recipient, bool $unreadOnly, ?array $before = null, bool $refreshRecipient = false): iterable
    {
        $query = $this->candidates($recipient, $unreadOnly)
            ->reorder('created_at', 'desc')
            ->orderByDesc('id')
            ->select(['id', 'created_at', 'staff_event_id', 'type'])
            ->toBase();

        do {
            $page = clone $query;
            if ($before !== null) {
                $page->where(static fn ($next) => $next
                    ->where('created_at', '<', $before['created_at'])
                    ->orWhere(static fn ($sameTime) => $sameTime
                        ->where('created_at', $before['created_at'])->where('id', '<', $before['id'])));
            }
            $batch = $page->limit(self::BATCH_SIZE)->get();
            if ($batch->isEmpty()) {
                return;
            }

            $before = $this->cursor($batch->last());
            $events = StaffNotificationEvent::query()->whereKey($batch->pluck('staff_event_id')->all())
                ->get(['id', 'type', 'payload'])->keyBy('id');
            if ($refreshRecipient) {
                $recipient = $this->access->freshRecipient($recipient);
                if (! $recipient) {
                    return;
                }
            }
            $allowed = $this->access->allowedEventIdSet($events, $recipient);
            $visible = [];
            foreach ($batch as $row) {
                if (isset($allowed[$row->staff_event_id]) && $events->get($row->staff_event_id)?->type === $row->type) {
                    $visible[] = $row;
                }
            }
            yield $visible;
        } while ($batch->count() === self::BATCH_SIZE);
    }

    private function cursor(stdClass $row): array
    {
        return ['created_at' => $row->created_at, 'id' => $row->id];
    }

    private function validateCursor(?array $before): void
    {
        if ($before === null) {
            return;
        }
        $date = $before['created_at'] ?? null;
        $id = $before['id'] ?? null;
        $parsed = is_string($date) && preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/', $date)
            ? DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $date)
            : false;
        if (! $parsed || $parsed->format('Y-m-d H:i:s') !== $date || ! is_string($id) || ! Str::isUuid($id)) {
            throw new InvalidArgumentException('Некорректная позиция списка уведомлений.');
        }
    }
}
