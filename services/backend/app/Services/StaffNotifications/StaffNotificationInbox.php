<?php

namespace App\Services\StaffNotifications;

use App\Models\StaffNotificationEvent;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Notifications\DatabaseNotification;

final class StaffNotificationInbox
{
    public function __construct(private StaffNotificationAccess $access) {}

    /** @return Collection<int, DatabaseNotification> */
    public function recentFor(User $user, int $limit = 50): Collection
    {
        $result = new Collection;
        $limit = max(1, min($limit, 100));

        foreach ($this->visible($user) as $notification) {
            $result->push($notification);
            if ($result->count() === $limit) {
                break;
            }
        }

        return $result;
    }

    public function unreadCountFor(User $user): int
    {
        return iterator_count($this->visible($user, unreadOnly: true));
    }

    /** @return iterable<DatabaseNotification> */
    private function visible(User $user, bool $unreadOnly = false): iterable
    {
        $recipient = $this->access->freshRecipient($user);
        if (! $recipient) {
            return;
        }

        $query = $recipient->notifications()
            ->whereNotNull('staff_event_id')
            ->whereNotNull('created_at')
            ->where('data->format', 'filament')
            ->reorder('created_at', 'desc')
            ->orderByDesc('id');
        if ($unreadOnly) {
            $query->whereNull('read_at');
        }

        // Отбор по живому правилу предшествует выдаче/подсчёту; внутренний
        // payload не подгружаем в отдаваемые модели уведомлений.
        $last = null;
        do {
            $page = clone $query;
            if ($last) {
                $page->where(static fn ($next) => $next
                    ->where('created_at', '<', $last->created_at)
                    ->orWhere(static fn ($sameTime) => $sameTime
                        ->where('created_at', $last->created_at)->where('id', '<', $last->id)));
            }
            $batch = $page->limit(100)->get();
            if ($batch->isEmpty()) {
                return;
            }
            $last = $batch->last();
            $events = StaffNotificationEvent::query()
                ->whereKey($batch->pluck('staff_event_id')->all())->get()->keyBy('id');
            foreach ($batch as $notification) {
                $event = $events->get($notification->staff_event_id);
                if ($event && $notification->type === $event->type && $this->access->allowsEvent($event, $recipient)) {
                    yield $notification;
                }
            }
        } while ($batch->count() === 100);
    }
}
