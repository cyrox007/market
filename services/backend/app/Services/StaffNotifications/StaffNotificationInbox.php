<?php

namespace App\Services\StaffNotifications;

use App\Models\StaffNotificationEvent;
use App\Models\User;
use DateTimeImmutable;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Query\Builder;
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
        foreach ($this->visibleBatches($recipient, true, countOnly: true) as $batch) {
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

    public function targetLabel(string $type): ?string
    {
        return $this->access->targetLabel($type);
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

        return (new StaffNotificationLinks($this->access))->relativeFor($event, $recipient);
    }

    private function candidates(User $recipient, bool $unreadOnly): MorphMany
    {
        $query = $recipient->notifications()
            ->whereNotNull('staff_event_id')
            ->whereNotNull('created_at')
            ->where('data->format', 'filament')
            ->where(fn ($query) => $query->whereNull('data->staff_inbox_visible')->orWhere('data->staff_inbox_visible', true));
        if ($unreadOnly) {
            $query->whereNull('read_at');
        }

        return $query;
    }

    /**
     * @param  array{created_at:string,id:string}|null  $before
     * @return iterable<list<stdClass>>
     */
    private function visibleBatches(User $recipient, bool $unreadOnly, ?array $before = null, bool $refreshRecipient = false, bool $countOnly = false): iterable
    {
        $query = $this->candidates($recipient, $unreadOnly)
            ->reorder('created_at', 'desc')
            ->orderByDesc('id')
            ->select(['id', 'created_at', 'staff_event_id', 'type'])
            ->toBase();
        $mysqlCount = $countOnly && $query->getConnection()->getDriverName() === 'mysql';
        $afterId = null;

        do {
            $page = clone $query;
            $joinedCount = $mysqlCount && $afterId !== null;
            if ($joinedCount) {
                $page = $this->seekMysqlUnreadCountBatch($recipient, $query, $afterId);
            } elseif ($mysqlCount) {
                // Первая порция остаётся двухэтапной, включая отсутствие
                // чтения таблицы событий на обычной странице с пустым бейджем.
                $page->reorder('id')->forceIndex('notifications_notifiable_type_notifiable_id_index');
            } elseif ($before !== null && $query->getConnection()->getDriverName() === 'mysql') {
                $page = $this->seekMysqlBatch($recipient, $query, $before);
            } elseif ($before !== null) {
                $page->where(static fn ($next) => $next
                    ->where('created_at', '<', $before['created_at'])
                    ->orWhere(static fn ($sameTime) => $sameTime
                        ->where('created_at', $before['created_at'])->where('id', '<', $before['id'])));
            }
            $batch = $page->limit(self::BATCH_SIZE)->get();
            if ($batch->isEmpty()) {
                return;
            }

            // Курсор продвигается и по строкам, не прошедшим служебные фильтры.
            // Они не передаются в механизм авторизации и не возвращаются клиенту.
            if ($mysqlCount) {
                $afterId = $batch->last()->id;
            } else {
                $before = $this->cursor($batch->last());
            }
            if ($joinedCount) {
                // Те же модели с cast payload, но без второго SQL чтения событий.
                $events = StaffNotificationEvent::hydrate($batch->filter(static fn ($row) => $row->event_id !== null)
                    ->map(static fn ($row) => ['id' => $row->event_id, 'type' => $row->event_type, 'payload' => $row->event_payload])
                    ->values()->all())->keyBy('id');
            } else {
                $eventIds = $batch->pluck('staff_event_id')->reject(static fn ($id) => $id === null)->unique()->all();
                $events = $eventIds === [] ? new Collection : StaffNotificationEvent::query()->whereKey($eventIds)
                    ->get(['id', 'type', 'payload'])->keyBy('id');
            }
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

    /**
     * Диапазон по покрывающему индексу до чтения JSON и проверки текущих прав.
     * MySQL при OR вместе с фильтрами JSON повторно сканировал префикс
     * получателя. Здесь два непересекающихся диапазона, каждый ограничен
     * размером пакета; после объединения читается не более 200 записей.
     * Первая выборка остаётся прежней, чтобы редкие непрочитанные записи
     * не требовали обхода всей истории порциями, если их меньше пакета.
     *
     * @param  array{created_at:string,id:string}  $before
     */
    private function seekMysqlBatch(User $recipient, Builder $candidates, array $before): Builder
    {
        $connection = $candidates->getConnection();
        $timeline = $recipient->notifications()
            ->whereNotNull('created_at')
            ->reorder('created_at', 'desc')
            ->orderByDesc('id')
            ->select(['id', 'created_at'])
            ->toBase()
            ->forceIndex('notifications_inbox_timeline')
            ->limit(self::BATCH_SIZE);

        $sameTime = (clone $timeline)->where('created_at', $before['created_at'])->where('id', '<', $before['id']);
        $older = (clone $timeline)->where('created_at', '<', $before['created_at']);
        $seek = $connection->query()->fromSub($sameTime->unionAll($older), 'inbox_ranges')
            ->select(['id', 'created_at'])
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::BATCH_SIZE);

        // LEFT JOIN сохраняет позицию сырого курсора и при пустом отборе
        // кандидатов. Переиспользуются точные прежние фильтры candidates(),
        // включая владельца, формат, видимость и read_at.
        return $connection->query()->fromSub($seek, 'inbox_seek')
            ->leftJoinSub((clone $candidates)->reorder(), 'inbox_candidate', 'inbox_candidate.id', '=', 'inbox_seek.id')
            ->select(['inbox_seek.id', 'inbox_seek.created_at', 'inbox_candidate.staff_event_id', 'inbox_candidate.type'])
            ->orderByDesc('inbox_seek.created_at')->orderByDesc('inbox_seek.id');
    }

    /**
     * Счётчик не зависит от порядка истории. Обход UUID использует
     * существующий индекс владельца (InnoDB дополняет его PK), без
     * двух диапазонов времени и второго SQL чтения события. Пакет остаётся
     * ограничен 200; разрешения вычисляет тот же механизм visibleBatches.
     */
    private function seekMysqlUnreadCountBatch(User $recipient, Builder $candidates, string $afterId): Builder
    {
        $connection = $candidates->getConnection();
        $candidates = (clone $candidates)->reorder()->select(['id', 'staff_event_id', 'type']);
        // Покрывающий range по владельцу и PK до чтения JSON.
        // Сохраняем позицию и при пустом отборе кандидатов.
        $ids = $recipient->notifications()->reorder('id')->select('id')->toBase()
            ->forceIndex('notifications_notifiable_type_notifiable_id_index')
            ->where('id', '>', $afterId)->limit(self::BATCH_SIZE);
        $seek = $connection->query()->fromSub($ids, 'inbox_count_ids')
            ->leftJoinSub($candidates, 'inbox_count_candidate', 'inbox_count_candidate.id', '=', 'inbox_count_ids.id')
            ->select(['inbox_count_ids.id', 'inbox_count_candidate.staff_event_id', 'inbox_count_candidate.type']);

        // Только данные событий, без текста уведомлений; ACL общий.
        return $connection->query()->fromSub($seek, 'inbox_count_seek')
            ->leftJoin('staff_notification_events as inbox_count_event', 'inbox_count_event.id', '=', 'inbox_count_seek.staff_event_id')
            ->select(['inbox_count_seek.id', 'inbox_count_seek.staff_event_id', 'inbox_count_seek.type',
                'inbox_count_event.id as event_id', 'inbox_count_event.type as event_type', 'inbox_count_event.payload as event_payload'])
            ->orderBy('inbox_count_seek.id');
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
