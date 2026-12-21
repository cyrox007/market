<?php

namespace App\Services\StaffNotifications;

use App\Models\StaffNotificationDelivery;
use App\Models\StaffNotificationEvent;
use App\Models\StaffNotificationPreference;
use App\Models\User;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

final class StaffNotifications
{
    private const MAX_ATTEMPTS = 5;

    public function __construct(private Registry $registry) {}

    /** Вызывать внутри транзакции источника, на том же соединении. */
    public function register(string $type, string $subject, array $input): StaffNotificationEvent
    {
        if (! preg_match('/\A[a-z0-9._-]{1,80}\z/', $type) ||
            ! preg_match('/\A[a-zA-Z0-9._-]{1,79}\z/', $subject)) {
            throw new InvalidArgumentException('Некорректный ключ служебного события.');
        }

        $key = $type.':'.$subject;
        $payload = $this->registry->event($type)->payload($input);
        StaffNotificationEvent::query()->upsert([
            'event_key' => $key,
            'type' => $type,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'available_at' => now(),
        ], ['event_key'], ['event_key']);

        return StaffNotificationEvent::query()->where('event_key', $key)->lockForUpdate()->firstOrFail();
    }

    /** @return array{events: int, deliveries: int} */
    public function recover(int $limit = 100): array
    {
        $limit = max(1, min($limit, 500));
        $events = StaffNotificationEvent::query()->whereNull('processed_at')->whereNull('failed_at')
            ->where('available_at', '<=', now())->orderBy('id')->limit($limit)->pluck('id');
        foreach ($events as $id) {
            $this->processEvent($id);
        }

        $deliveries = StaffNotificationDelivery::query()->whereNull('sent_at')->whereNull('skipped_at')
            ->whereNull('failed_at')->where('available_at', '<=', now())->orderBy('id')->limit($limit)->pluck('id');
        foreach ($deliveries as $id) {
            $this->processDelivery($id);
        }

        return ['events' => $events->count(), 'deliveries' => $deliveries->count()];
    }

    public function processEvent(int $id): void
    {
        DB::transaction(function () use ($id): void {
            $event = StaffNotificationEvent::query()->lockForUpdate()->find($id);
            if (! $event || $event->processed_at || ! $this->due($event)) {
                return;
            }

            try {
                DB::transaction(function () use ($event): void {
                    $type = $this->registry->event($event->type);
                    $definition = $type->definition();
                    $message = $type->message($event->payload);
                    $data = FilamentNotification::make()
                        ->title(e($message['title']))
                        ->body(e($message['body']))
                        ->getDatabaseMessage();
                    $data['category'] = $definition['category'];
                    $seen = [];
                    foreach ($type->recipients($event->payload) as $recipient) {
                        $userId = $recipient->getKey();
                        if (isset($seen[$userId]) || ! $this->allows($type, $recipient, $event->payload)) {
                            continue;
                        }
                        $seen[$userId] = true;
                        $notificationId = (string) Str::uuid();
                        DatabaseNotification::query()->upsert([
                            'id' => $notificationId,
                            'type' => $event->type,
                            'staff_event_id' => $event->id,
                            'notifiable_type' => $recipient->getMorphClass(),
                            'notifiable_id' => $userId,
                            'data' => json_encode($data, JSON_THROW_ON_ERROR),
                        ], ['staff_event_id', 'notifiable_type', 'notifiable_id'], ['staff_event_id']);

                        $notificationId = $recipient->notifications()->where('staff_event_id', $event->id)->value('id');
                        foreach ($definition['channels'] as $name => $default) {
                            if (! $this->registry->channel($name) || ! $this->enabled($recipient, $event->type, $name, $default)) {
                                continue;
                            }
                            StaffNotificationDelivery::query()->upsert([
                                'notification_id' => $notificationId,
                                'channel' => $name,
                                'available_at' => now(),
                            ], ['notification_id', 'channel'], ['channel']);
                        }
                    }
                    $event->update(['processed_at' => now()]);
                });
            } catch (Throwable $failure) {
                $this->recordFailure($event, $failure);
            }
        });
    }

    public function processDelivery(int $id): void
    {
        DB::transaction(function () use ($id): void {
            $delivery = StaffNotificationDelivery::query()->lockForUpdate()->find($id);
            if (! $delivery || $delivery->sent_at || $delivery->skipped_at || ! $this->due($delivery)) {
                return;
            }

            try {
                $notification = DatabaseNotification::query()->find($delivery->notification_id);
                $event = $notification ? StaffNotificationEvent::query()->find($notification->staff_event_id) : null;
                $recipient = $notification?->notifiable;
                $channel = $this->registry->channel($delivery->channel);
                if (! $event || ! $recipient instanceof User || ! $channel) {
                    $delivery->update(['skipped_at' => now()]);

                    return;
                }

                $type = $this->registry->event($event->type);
                $defaults = $type->definition()['channels'];
                if (! array_key_exists($delivery->channel, $defaults)
                    || ! $this->allows($type, $recipient, $event->payload)
                    || ! $this->enabled($recipient, $event->type, $delivery->channel, $defaults[$delivery->channel])) {
                    $delivery->update(['skipped_at' => now()]);

                    return;
                }

                $channel->send($recipient, $type->message($event->payload), $delivery->notification_id.':'.$delivery->channel);
                $delivery->update(['sent_at' => now()]);
            } catch (Throwable $failure) {
                $this->recordFailure($delivery, $failure);
            }
        }, 1);
    }

    /** Возвращает запись только владельцу с действующим доступом. */
    public function findFor(User $user, string $id): ?DatabaseNotification
    {
        $user = $user->fresh();
        $notification = $user?->notifications()->whereNotNull('staff_event_id')->find($id);
        $event = $notification ? StaffNotificationEvent::query()->find($notification->staff_event_id) : null;
        if (! $event) {
            return null;
        }

        try {
            $type = $this->registry->event($event->type);
        } catch (InvalidArgumentException) {
            return null;
        }

        return $this->allows($type, $user, $event->payload) ? $notification : null;
    }

    public function markRead(User $user, string $id): bool
    {
        $notification = $this->findFor($user, $id);
        if (! $notification) {
            return false;
        }

        $notification->markAsRead();

        return true;
    }

    private function allows(EventType $type, User $user, array $payload): bool
    {
        $panel = \Filament\Facades\Filament::getPanel('admin_sv', true);

        return $panel && $user->canAccessPanel($panel) && $type->allows($user, $payload);
    }

    private function enabled(User $user, string $type, string $channel, bool $default): bool
    {
        return StaffNotificationPreference::query()->where('user_id', $user->getKey())
            ->where('event_type', $type)->where('channel', $channel)->first()?->enabled ?? $default;
    }

    private function due(StaffNotificationDelivery|StaffNotificationEvent $row): bool
    {
        return ! $row->failed_at && now()->gte($row->available_at);
    }

    private function recordFailure(StaffNotificationDelivery|StaffNotificationEvent $row, Throwable $failure): void
    {
        $attempt = $row->attempts + 1;
        $row->update([
            'attempts' => $attempt,
            'available_at' => now()->addMinutes(2 ** $attempt),
            'failed_at' => $attempt >= self::MAX_ATTEMPTS ? now() : null,
        ]);

        // Не записываем текст исключения, адреса и полезную нагрузку.
        logger()->warning('Сбой обработки служебного уведомления', [
            'kind' => $row->getTable(), 'id' => $row->getKey(), 'attempt' => $attempt,
            'failure_type' => $failure::class,
        ]);
    }
}
