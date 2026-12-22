<?php

namespace App\Services\StaffNotifications;

use App\Models\StaffNotificationPreference;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Подписка на событие целиком, независимо от настроек отдельных каналов. */
final class StaffNotificationSubscriptions
{
    public const ALL_CHANNELS = '*';

    public const INBOX = 'database';

    public function enabled(User $user, string $type, bool $default = true): bool
    {
        return StaffNotificationPreference::query()
            ->where('user_id', $user->getKey())->where('event_type', $type)
            ->where('channel', self::ALL_CHANNELS)->value('enabled') ?? $default;
    }

    /** @return array<int, array<string, bool>> */
    public function preferencesFor(string $type): array
    {
        return StaffNotificationPreference::query()->where('event_type', $type)
            ->get(['user_id', 'channel', 'enabled'])->groupBy('user_id')
            ->map(fn ($rows) => $rows->pluck('enabled', 'channel')->all())->all();
    }

    /** @return array<string, array<string, bool>> Для персональной страницы — один пакет. */
    public function preferencesForUser(User $user): array
    {
        return StaffNotificationPreference::query()->where('user_id', $user->getKey())
            ->get(['event_type', 'channel', 'enabled'])->groupBy('event_type')
            ->map(fn ($rows) => $rows->pluck('enabled', 'channel')->all())->all();
    }

    /** Снимок для чтения, не разрешение на начало обработки.
     * @return array<int, array<string, array{enabled:bool,enabled_since:?string}>>
     */
    public function deliveryPreferencesFor(string $type): array
    {
        return StaffNotificationPreference::query()->where('event_type', $type)
            ->get(['user_id', 'channel', 'enabled', 'enabled_since'])->groupBy('user_id')
            ->map(fn ($rows) => $this->deliveryStates($rows))->all();
    }

    /** Снимок для чтения; начало обработки использует общий guard.
     * @return array<string, array{enabled:bool,enabled_since:?string}>
     */
    public function deliveryPreferencesForRecipient(User $user, string $type): array
    {
        return $this->deliveryStates(StaffNotificationPreference::query()
            ->where('user_id', $user->getKey())->where('event_type', $type)
            ->get(['channel', 'enabled', 'enabled_since']));
    }

    /**
     * Текущие настройки фактических получателей под общим с store() guard.
     * Вызывать внутри транзакции формирования или начала доставки. Shared
     * lock не сериализует чтения разных событий; порядок ID одинаковый.
     *
     * @return array<int, array<string, array{enabled:bool,enabled_since:?string}>>
     */
    public function lockDeliveryPreferencesFor(string $type, array $recipientIds): array
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Проверка допуска доставки требует транзакции.');
        }
        if ($recipientIds === []) {
            return [];
        }

        // Блокируем существующего владельца даже в отсутствие явной подписки;
        // store() берёт exclusive lock этой строки. Не блокируем покупателей
        // или весь справочник пользователей.
        $ids = User::query()->whereKey($recipientIds)->orderBy('id')->sharedLock()->pluck('id')->all();
        if ($ids === []) {
            return [];
        }

        // InnoDB REPEATABLE READ: обычный SELECT мог бы вернуть прежний
        // снимок после ожидания пользовательского lock. Нужен current read.
        $rows = StaffNotificationPreference::query()->whereIn('user_id', $ids)->where('event_type', $type)
            ->sharedLock()->get(['user_id', 'channel', 'enabled', 'enabled_since'])->groupBy('user_id');

        $states = array_fill_keys($ids, []);
        foreach ($rows as $userId => $settings) {
            $states[$userId] = $this->deliveryStates($settings);
        }

        return $states;
    }

    private function deliveryStates(iterable $rows): array
    {
        $states = [];
        foreach ($rows as $row) {
            $states[$row->channel] = ['enabled' => $row->enabled, 'enabled_since' => $row->enabled_since];
        }

        return $states;
    }

    public function channelEnabled(array $preferences, string $channel, bool $default, bool $subscribed = true): bool
    {
        return ($preferences[self::ALL_CHANNELS] ?? $subscribed) && ($preferences[$channel] ?? $default);
    }

    /** Текущее разрешение и принадлежность исходного события к периоду подписки. */
    public function channelAllowedForEvent(array $preferences, string $channel, bool $default,
        ?\Carbon\CarbonImmutable $registeredAt, bool $subscribed = true): bool
    {
        return $this->stateAllowsEvent($preferences[self::ALL_CHANNELS] ?? [], $subscribed, $registeredAt)
            && $this->stateAllowsEvent($preferences[$channel] ?? [], $default, $registeredAt);
    }

    private function stateAllowsEvent(array $state, bool $default, ?\Carbon\CarbonImmutable $registeredAt): bool
    {
        if (! ($state['enabled'] ?? $default)) {
            return false;
        }
        $since = $state['enabled_since'] ?? null;
        if ($since === null) {
            return true;
        }

        // Равенство (в SQLite возможен один и тот же миллисекундный tick)
        // неоднозначно — не инициируем потенциально пропущенную отправку.
        return $registeredAt !== null && $registeredAt->greaterThan(\Carbon\CarbonImmutable::parse($since, 'UTC'));
    }

    public function setChannelEnabled(User $user, string $type, string $channel, bool $enabled, bool $default = true): void
    {
        if ($channel === self::ALL_CHANNELS || $channel === '') {
            throw new \InvalidArgumentException('Некорректный канал служебного уведомления.');
        }
        $this->store($user, $type, $channel, $enabled, $default);
    }

    public function setEnabled(User $user, string $type, bool $enabled, bool $default = true): void
    {
        $this->store($user, $type, self::ALL_CHANNELS, $enabled, $default);
    }

    private function store(User $user, string $type, string $channel, bool $enabled, bool $default): void
    {
        DB::transaction(function () use ($user, $type, $channel, $enabled, $default): void {
            // Один короткий lock владельца сериализует также первое создание
            // строки, когда блокировать preference ещё нечего. Не checkout.
            User::query()->lockForUpdate()->findOrFail($user->getKey());
            $row = StaffNotificationPreference::query()->where('user_id', $user->getKey())
                ->where('event_type', $type)->where('channel', $channel)->first();
            if ($row && $row->enabled === $enabled) {
                return;
            }

            $values = ['enabled' => $enabled];
            if ($enabled && ! ($row?->enabled ?? $default)) {
                $values['enabled_since'] = StaffNotificationClock::databaseTimestamp();
            }

            if ($row) {
                $row->update($values);
            } else {
                StaffNotificationPreference::query()->create($values + [
                    'user_id' => $user->getKey(), 'event_type' => $type, 'channel' => $channel,
                ]);
            }
        }, 3);
    }
}
