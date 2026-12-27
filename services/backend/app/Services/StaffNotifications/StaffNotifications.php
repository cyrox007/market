<?php

namespace App\Services\StaffNotifications;

use App\Jobs\DeliverStaffNotification;
use App\Jobs\ProcessStaffNotificationEvent;
use App\Models\StaffNotificationDelivery;
use App\Models\StaffNotificationEvent;
use App\Models\User;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

final class StaffNotifications
{
    public const MAX_ATTEMPTS = 5;

    public const LEASE_SECONDS = 90;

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
            // Снимок эпохи при регистрации исходного факта. Повторный register
            // обновляет только event_key и не может включить почту задним числом.
            'mail_activation_id' => StaffMailActivation::current(),
            'web_push_activation_id' => WebPush\StaffPushActivation::current(),
            // Часы БД в момент записи исходного события, без снимков подписчиков.
            'registered_at' => StaffNotificationClock::databaseTimestamp(),
            'available_at' => now(),
        ], ['event_key'], ['event_key']);

        return StaffNotificationEvent::query()->where('event_key', $key)->lockForUpdate()->firstOrFail();
    }

    public function dispatchAfterCommit(int $eventId): void
    {
        DB::afterCommit(function () use ($eventId): void {
            try {
                ProcessStaffNotificationEvent::dispatch($eventId);
            } catch (Throwable $failure) {
                $this->recordEventQueueFailure($eventId);
                logger()->warning('Не удалось поставить служебное событие в очередь', [
                    'id' => $eventId, 'failure_type' => $failure::class,
                ]);
            }
        });
    }

    /** Только после неудачной постановки уже зафиксированного исходного факта. */
    public function recordEventQueueFailure(int $id): void
    {
        try {
            StaffNotificationEvent::query()->whereKey($id)->whereNull('processed_at')->whereNull('failed_at')
                ->update(StaffNotificationReason::QueueDispatchFailed->attributes());
        } catch (Throwable $failure) {
            logger()->warning('Не удалось записать причину постановки служебного события', [
                'id' => $id, 'failure_type' => $failure::class,
            ]);
        }
    }

    /**
     * Число выбранных строк и вызовов постановки; уникальность Laravel может подавить вызов.
     *
     * @return array{events: int, events_selected: int, deliveries: int, deliveries_selected: int,
     *     dispatch_initiated: int, dispatch_errors: int, skipped: int, quarantined: int, deferred: int,
     *     status: 'completed'|'partial', reason_code: ?string}
     */
    public function recover(int $limit = 100): array
    {
        $limit = max(1, min($limit, 500));
        $events = StaffNotificationEvent::query()->whereNull('processed_at')->whereNull('failed_at')
            ->where('available_at', '<=', now())->orderBy('id')->limit($limit)->pluck('id');
        foreach ($events as $id) {
            $this->processEvent($id);
        }

        $deliveries = $this->dueDeliveries()->orderBy('id')->limit($limit)->get(['id', 'channel', 'attempt_started_at']);

        return ['events' => $events->count(), 'events_selected' => $events->count()]
            + $this->queueDeliveries($deliveries);
    }

    /** После обработки конкретного события ставим его внешние каналы в ту же очередь.
     * Потерянные задания по-прежнему восстанавливает recover().
     */
    public function queueEventDeliveries(int $eventId): int
    {
        $deliveries = $this->dueDeliveries()
            ->whereIn('notification_id', DatabaseNotification::query()->where('staff_event_id', $eventId)->select('id'))
            ->orderBy('id')->limit(500)->get(['id', 'channel', 'attempt_started_at']);

        return $this->queueDeliveries($deliveries)['deliveries'];
    }

    private function dueDeliveries(): \Illuminate\Database\Eloquent\Builder
    {
        return StaffNotificationDelivery::query()->whereNull('sent_at')->whereNull('skipped_at')
            ->whereNull('failed_at')->where('available_at', '<=', now())
            ->where(fn ($query) => $query->whereNull('lease_until')->orWhere('lease_until', '<=', now()));
    }

    private function queueDeliveries(iterable $deliveries): array
    {
        $result = [
            // Legacy deliveries: вызовы dispatch без исключения, включая подавленные unique lock.
            'deliveries' => 0, 'deliveries_selected' => 0, 'dispatch_initiated' => 0,
            'dispatch_errors' => 0, 'skipped' => 0, 'quarantined' => 0, 'deferred' => 0,
            'status' => 'completed', 'reason_code' => null,
        ];
        $connection = config('queue.default');
        $driver = config('queue.connections.'.$connection.'.driver');
        foreach ($deliveries as $delivery) {
            $result['deliveries_selected']++;
            $id = (int) $delivery->id;
            // Уже начатый истёкший lease не зависит от доступности брокера.
            // Карантин наступает в recovery, даже если worker не запущен.
            if ($delivery->attempt_started_at && ($outcome = $this->quarantineExpiredStarted($id)) !== null) {
                $result[$outcome]++;
                continue;
            }
            // Даже при выключенном/недоступном worker не оставляем
            // не начатые письма чужой эпохи для автоматического повтора.
            if ($delivery->channel === 'mail' && $this->suppressInactiveQueuedMail($id)) {
                $result['skipped']++;
                continue;
            }
            if ($result['status'] === 'partial' || ! is_string($driver) || in_array($driver, ['sync', 'null', 'deferred', 'background', 'failover'], true)) {
                $result['status'] = 'partial';
                $result['reason_code'] ??= 'queue_driver_unavailable';
                $result['deferred']++;
                continue;
            }
            $result['dispatch_initiated']++;
            try {
                // PendingDispatch запускается при уничтожении объекта; не удерживаем его.
                DeliverStaffNotification::dispatch($id)->afterCommit();
                $result['deliveries']++;
            } catch (Throwable $failure) {
                StaffNotificationDelivery::query()->whereKey($id)->whereNull('sent_at')
                    ->whereNull('skipped_at')->whereNull('failed_at')->whereNull('attempt_started_at')
                    ->where(fn ($query) => $query->whereNull('lease_until')->orWhere('lease_until', '<=', now()))
                    ->update(StaffNotificationReason::QueueDispatchFailed->attributes());
                logger()->warning('Не удалось поставить служебную доставку в очередь', [
                    'id' => $id, 'failure_type' => $failure::class,
                ]);
                // Не повторяем недоступный broker в этом цикле, но завершаем
                // проверку уже начатых/устаревших записей выбранного пакета.
                $result['dispatch_errors']++;
                $result['status'] = 'partial';
                $result['reason_code'] = StaffNotificationReason::QueueDispatchFailed->value;
            }
        }

        return $result;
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
                    $recipients = [];
                    foreach ($type->recipients($event->payload) as $recipient) {
                        $userId = $recipient->getKey();
                        if (! isset($recipients[$userId]) && $this->allows($type, $recipient, $event->payload)) {
                            $recipients[$userId] = $recipient;
                        }
                    }

                    // Отбор не начинает рассылку. Согласуем начало формирования
                    // с записью подписки, затем читаем актуальные строки (не RR-снимок).
                    $subscriptions = app(StaffNotificationSubscriptions::class);
                    $preferences = $subscriptions->lockDeliveryPreferencesFor($event->type, array_keys($recipients));
                    $registeredAt = StaffNotificationClock::eventRegisteredAt($event);
                    $subscribed = $definition['subscribed'] ?? true;
                    foreach ($recipients as $userId => $recipient) {
                        if (! array_key_exists($userId, $preferences)) {
                            continue;
                        }
                        $settings = $preferences[$userId];
                        $inbox = $subscriptions->channelAllowedForEvent($settings, StaffNotificationSubscriptions::INBOX, $definition['inbox'] ?? true, $registeredAt, $subscribed);
                        $channels = [];
                        foreach ($this->registry->deliveryChannels($type) as $name => $default) {
                            if ($name === 'mail' && ! StaffMailActivation::allows($event)) {
                                continue;
                            }
                            if ($name === 'web_push' && ! WebPush\StaffPushActivation::allows($event)) { continue; }
                            $channel = $this->registry->channel($name);
                            if ($channel && $subscriptions->channelAllowedForEvent($settings, $name, $default, $registeredAt, $subscribed)
                                && (! $channel instanceof ContextualDeliveryChannel || $channel->accepts($recipient))) {
                                $keys = $channel instanceof DeviceDeliveryChannel ? $channel->recipientKeys($event, $recipient, $type) : ['legacy'];
                                if ($keys !== []) { $channels[$name] = $keys; }
                            }
                        }
                        if (! $inbox && $channels === []) {
                            continue;
                        }
                        $recipientData = $data;
                        $recipientData['staff_inbox_visible'] = $inbox;
                        $notificationId = (string) Str::uuid();
                        DatabaseNotification::query()->upsert([
                            'id' => $notificationId,
                            'type' => $event->type,
                            'staff_event_id' => $event->id,
                            'notifiable_type' => $recipient->getMorphClass(),
                            'notifiable_id' => $userId,
                            'data' => json_encode($recipientData, JSON_THROW_ON_ERROR),
                        ], ['staff_event_id', 'notifiable_type', 'notifiable_id'], ['staff_event_id']);

                        $notificationId = $recipient->notifications()->where('staff_event_id', $event->id)->value('id');
                        foreach ($channels as $name => $keys) {
                            foreach ($keys as $recipientKey) {
                                StaffNotificationDelivery::query()->upsert([
                                    'notification_id' => $notificationId,
                                    'channel' => $name,
                                    'recipient_key' => $recipientKey,
                                    'available_at' => now(),
                                ], ['notification_id', 'channel', 'recipient_key'], ['channel']);
                            }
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
        if (DB::transactionLevel() !== 0) {
            throw new \LogicException('Внешняя доставка требует отдельного воркера вне транзакции.');
        }

        $token = $this->claimDelivery($id);
        $attempt = $token === null ? null : $this->beginDelivery($id, $token);
        if (! $attempt) {
            return;
        }

        $failure = null;
        try {
            // Отдельная короткая транзакция начала завершена до вызова канала.
            $attempt['channel']->send($attempt['recipient'], $attempt['message'], $attempt['key']);
        } catch (Throwable $exception) {
            $failure = $exception;
        }

        $this->finishDelivery($id, $token, $failure);
    }

    /** Забрать доставку. До записи started_at попытка ещё не могла уйти наружу. */
    public function claimDelivery(int $id): ?string
    {
        return DB::transaction(function () use ($id): ?string {
            $row = StaffNotificationDelivery::query()->lockForUpdate()->find($id);
            if (! $row || $row->sent_at || $row->skipped_at || ! $this->due($row) ||
                ($row->lease_until && now()->lt($row->lease_until))) {
                return null;
            }

            if ($row->attempt_started_at) {
                // Истёк lease уже начатой попытки: исход мог быть принят транспортом.
                $this->markUncertain($row, StaffNotificationReason::LeaseExpiredAfterStart);

                return null;
            }

            if (! $this->mailDeliveryAllowed($row)) {
                $this->suppressMail($row);

                return null;
            }

            $token = (string) Str::uuid();
            $row->update(['lease_token' => $token, 'lease_until' => now()->addSeconds(self::LEASE_SECONDS)]);

            return $token;
        }, 3);
    }

    /** @return array{channel: DeliveryChannel, recipient: User, message: array, key: string}|null */
    public function beginDelivery(int $id, string $token): ?array
    {
        return DB::transaction(function () use ($id, $token): ?array {
            $row = StaffNotificationDelivery::query()->lockForUpdate()->find($id);
            if (! $this->ownsLease($row, $token) || $row->attempt_started_at) {
                return null;
            }

            try {
                $attempt = $this->resolveDelivery($row);
            } catch (Throwable $failure) {
                // Вызов канала ещё не начинался: нет неопределённой внешней
                // отправки. Локальный сбой повторяется не больше MAX_ATTEMPTS.
                if ($failure instanceof PermanentDeliveryFailure) {
                    $row->update(['failed_at' => now(), 'attempts' => $row->attempts + 1]
                        + StaffNotificationReason::PreparePermanent->attributes());
                    logger()->warning('Неустранимая без вмешательства ошибка подготовки служебной доставки', [
                        'id' => $row->id, 'failure_type' => $failure::class,
                    ]);
                } else {
                    $this->recordFailure($row, $failure);
                }
                $row->update($this->clearLease());

                return null;
            }
            if (! $attempt) {
                return null;
            }

            $row->update([
                'attempt_started_at' => now(),
                'lease_until' => now()->addSeconds(self::LEASE_SECONDS),
                'attempts' => $row->attempts + 1,
            ]);

            return $attempt;
        }, 3);
    }

    public function finishDelivery(int $id, string $token, ?Throwable $failure): bool
    {
        return DB::transaction(function () use ($id, $token, $failure): bool {
            $row = StaffNotificationDelivery::query()->lockForUpdate()->find($id);
            if (! $this->ownsLease($row, $token) || ! $row->attempt_started_at) {
                return false;
            }

            if (! $failure) {
                $row->update(['sent_at' => now()] + $this->clearLease());

                return true;
            }

            if ($failure instanceof SuppressedDelivery && $row->channel === 'web_push') {
                $this->skipDelivery($row, StaffNotificationReason::SubscriptionDisabled);
                return true;
            }

            if ($failure instanceof SuppressedDelivery && $row->channel === 'mail') {
                // Адаптер подтвердил, что SMTP ещё не начинался. Смена
                // допуска не влияет на уже подтверждённые или неизвестные исходы.
                $this->suppressMail($row);

                return true;
            }

            if ($failure instanceof PermanentDeliveryFailure) {
                // Достоверно локальный/конфигурационный отказ: повторять только
                // после исправления причины и явного reopen, без uncertain.
                $row->update(['failed_at' => now()] + $this->clearLease() + StaffNotificationReason::TransportPermanent->attributes());
            } elseif ($failure instanceof RetryableDeliveryFailure) {
                $row->update([
                    'available_at' => now()->addMinutes(2 ** $row->attempts),
                    'failed_at' => $row->attempts >= self::MAX_ATTEMPTS ? now() : null,
                ] + $this->clearLease() + StaffNotificationReason::TransportRetryable->attributes());
            } else {
                $this->markUncertain($row, StaffNotificationReason::TransportUncertain);
            }

            logger()->warning('Сбой канала служебного уведомления', [
                'id' => $row->id, 'attempt' => $row->attempts,
                'failure_type' => $failure::class,
            ]);

            return true;
        }, 3);
    }

    /** Точный ID, только терминальный сбой; неоднозначный исход требует сверки. */
    public function reopenDelivery(int $id, bool $confirmedNotSent = false): bool
    {
        return DB::transaction(function () use ($id, $confirmedNotSent): bool {
            $row = StaffNotificationDelivery::query()->lockForUpdate()->find($id);
            if (! $row || ! $row->failed_at || $row->sent_at || $row->skipped_at ||
                ($row->uncertain_at && ! $confirmedNotSent) || $row->attempt_started_at || $row->lease_token) {
                return false;
            }

            // Не открываем снова запрещённую доставку: тот же admission и
            // актуальный guard, что перед begin, но без подготовки/транспорта.
            try {
                $admission = $this->deliveryAdmission($row);
                if (isset($admission['reason'])) {
                    logger()->info('Допуск ручного повтора отклонён', ['id' => $id, 'reason' => $admission['reason']->value]);
                    return false;
                }
            } catch (Throwable $failure) {
                logger()->warning('Не удалось проверить допуск ручного повтора', [
                    'id' => $id, 'failure_type' => $failure::class,
                ]);
                return false;
            }

            $row->update([
                'available_at' => now(), 'attempts' => 0, 'failed_at' => null, 'uncertain_at' => null,
            ] + $this->clearLease() + StaffNotificationReason::OperatorReopened->attributes());

            logger()->notice('Служебная доставка вручную возвращена в очередь', [
                'id' => $id, 'confirmed_not_sent' => $confirmedNotSent,
            ]);

            return true;
        }, 3);
    }

    private function ownsLease(?StaffNotificationDelivery $row, string $token): bool
    {
        return $row !== null && $row->lease_token === $token && $row->lease_until &&
            now()->lt($row->lease_until) && ! $row->sent_at && ! $row->skipped_at && ! $row->failed_at;
    }

    private function markUncertain(StaffNotificationDelivery $row, StaffNotificationReason $reason): void
    {
        $row->update(['failed_at' => now(), 'uncertain_at' => now()] + $this->clearLease() + $reason->attributes());
    }

    private function quarantineExpiredStarted(int $id): ?string
    {
        return DB::transaction(function () use ($id): ?string {
            $row = StaffNotificationDelivery::query()->lockForUpdate()->find($id);
            if (! $row || $row->sent_at || $row->skipped_at || $row->failed_at) {
                return 'skipped';
            }
            if (! $row->attempt_started_at || ($row->lease_until && now()->lt($row->lease_until))) {
                return null;
            }

            $this->markUncertain($row, StaffNotificationReason::LeaseExpiredAfterStart);
            return 'quarantined';
        }, 3);
    }

    private function clearLease(): array
    {
        return ['lease_token' => null, 'lease_until' => null, 'attempt_started_at' => null];
    }

    private function deliveryAdmission(StaffNotificationDelivery $row): array
    {
        $notification = DatabaseNotification::query()->find($row->notification_id);
        $event = $notification ? StaffNotificationEvent::query()->find($notification->staff_event_id) : null;
        $recipient = $notification?->notifiable;
        $channel = $this->registry->channel($row->channel);
        if (! $event || ! $event->processed_at || $notification->type !== $event->type || ! $recipient instanceof User) {
            return ['reason' => StaffNotificationReason::SourceOrRecipientMissing];
        }
        if (! $channel) {
            return ['reason' => StaffNotificationReason::ChannelUnregistered];
        }

        try {
            $type = $this->registry->event($event->type);
        } catch (InvalidArgumentException) {
            return ['reason' => StaffNotificationReason::EventTypeMissing];
        }

        $definition = $type->definition();
        $defaults = $this->registry->deliveryChannels($type);
        if ($row->channel === 'mail' && ! StaffMailActivation::allows($event)) {
            return ['reason' => StaffNotificationReason::MailActivationMismatch];
        }
        if ($row->channel === 'web_push' && ! WebPush\StaffPushActivation::allows($event)) {
            return ['reason' => StaffNotificationReason::SubscriptionDisabled];
        }
        if (! array_key_exists($row->channel, $defaults)) {
            return ['reason' => StaffNotificationReason::ChannelUnregistered];
        }
        if (! $this->allows($type, $recipient, $event->payload)) {
            return ['reason' => StaffNotificationReason::AccessRevoked];
        }
        $subscriptions = app(StaffNotificationSubscriptions::class);
        // Lease сам по себе не разрешает отправку. Тот же guard, что при
        // формировании, сохраняется до фиксации attempt_started_at.
        $preferences = $subscriptions->lockDeliveryPreferencesFor($event->type, [$recipient->getKey()]);
        if (! array_key_exists($recipient->getKey(), $preferences)
            || ! $subscriptions->channelAllowedForEvent($preferences[$recipient->getKey()], $row->channel, $defaults[$row->channel],
            StaffNotificationClock::eventRegisteredAt($event), $definition['subscribed'] ?? true)) {
            return ['reason' => StaffNotificationReason::SubscriptionDisabled];
        }

        if ($channel instanceof DeviceDeliveryChannel && ! $channel->acceptsDevice($event, $recipient, $type, $row->recipient_key)) {
            return ['reason' => StaffNotificationReason::SubscriptionDisabled];
        }

        if ($channel instanceof ContextualDeliveryChannel && ! $channel->accepts($recipient)) {
            return ['reason' => StaffNotificationReason::RecipientUnavailable];
        }

        return compact('event', 'recipient', 'channel', 'type');
    }

    private function resolveDelivery(StaffNotificationDelivery $row): ?array
    {
        $admission = $this->deliveryAdmission($row);
        if (isset($admission['reason'])) {
            return $this->skipDelivery($row, $admission['reason']);
        }
        ['event' => $event, 'recipient' => $recipient, 'channel' => $channel, 'type' => $type] = $admission;
        // Локальная подготовка, без SMTP; при ручном reopen не выполняется.
        if ($channel instanceof DeviceDeliveryChannel) {
            $message = $channel->prepareDevice($event,$recipient,$type,$row->recipient_key,$row->notification_id);
            if ($message === null) { return $this->skipDelivery($row, StaffNotificationReason::DeliveryContextUnavailable); }
        } elseif ($channel instanceof ContextualDeliveryChannel) {
            $message = $channel->prepare($event, $recipient, $type);
            if ($message === null) {
                return $this->skipDelivery($row, StaffNotificationReason::DeliveryContextUnavailable);
            }
        } else {
            $message = $type->message($event->payload);
        }

        return [
            'channel' => $channel, 'recipient' => $recipient,
            'message' => $message, 'key' => $row->notification_id.':'.$row->channel.($row->recipient_key === 'legacy' ? '' : ':'.$row->recipient_key),
        ];
    }


    /** Не начатая доставка допускается только в эпохе её исходного события. */
    private function mailDeliveryAllowed(StaffNotificationDelivery $row): bool
    {
        if ($row->channel !== 'mail') {
            return true;
        }

        if (StaffMailActivation::current() === null) {
            return false;
        }

        $activationId = StaffNotificationEvent::query()
            ->whereIn('id', DatabaseNotification::query()->whereKey($row->notification_id)->select('staff_event_id'))
            ->value('mail_activation_id');

        return StaffMailActivation::allowsId($activationId);
    }

    /** Проверка перед постановкой задачи: не вмешиваемся в активный lease,
     * а истёкшая начатая попытка обрабатывается обычным N01 карантином.
     */
    private function suppressInactiveQueuedMail(int $id): bool
    {
        return DB::transaction(function () use ($id): bool {
            $row = StaffNotificationDelivery::query()->lockForUpdate()->find($id);
            if (! $row || $row->sent_at || $row->skipped_at || $row->failed_at) {
                return true;
            }
            if ($row->channel !== 'mail' || $row->attempt_started_at
                || ($row->lease_until && now()->lt($row->lease_until))
                || $this->mailDeliveryAllowed($row)) {
                return false;
            }

            $this->suppressMail($row);

            return true;
        }, 3);
    }

    private function suppressMail(StaffNotificationDelivery $row): void
    {
        $this->skipDelivery($row, StaffNotificationReason::MailActivationMismatch);
    }

    private function skipDelivery(StaffNotificationDelivery $row, StaffNotificationReason $reason): null
    {
        $row->update(['skipped_at' => now()] + $this->clearLease() + $reason->attributes());
        logger()->info('Служебная доставка пропущена', [
            'id' => $row->id, 'notification_id' => $row->notification_id,
            'channel' => $row->channel, 'reason' => $reason->value,
        ]);

        return null;
    }

    /** Возвращает запись только владельцу с действующим доступом. */
    public function findFor(User $user, string $id): ?DatabaseNotification
    {
        $access = new StaffNotificationAccess($this->registry);
        $user = $access->freshRecipient($user);
        $notification = $user?->notifications()
            ->whereNotNull('staff_event_id')->whereNotNull('created_at')->where('data->format', 'filament')
            ->where(fn ($query) => $query->whereNull('data->staff_inbox_visible')->orWhere('data->staff_inbox_visible', true))->find($id);
        $event = $notification ? StaffNotificationEvent::query()->find($notification->staff_event_id) : null;

        return $event && $notification->type === $event->type && $access->allowsEvent($event, $user)
            ? $notification
            : null;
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
        return (new StaffNotificationAccess($this->registry))->allows($type, $user, $payload);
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
        ] + ($row instanceof StaffNotificationEvent ? StaffNotificationReason::EventProcessingFailed
            : StaffNotificationReason::PrepareRetryable)->attributes());

        // Не записываем текст исключения, адреса и полезную нагрузку.
        logger()->warning('Сбой обработки служебного уведомления', [
            'kind' => $row->getTable(), 'id' => $row->getKey(), 'attempt' => $attempt,
            'failure_type' => $failure::class,
        ]);
    }
}
