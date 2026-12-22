<?php

namespace App\Services\StaffNotifications;

use App\Models\StaffNotificationPreference;
use App\Models\User;

/** Подписка на событие целиком, независимо от настроек отдельных каналов. */
final class StaffNotificationSubscriptions
{
    private const ALL_CHANNELS = '*';

    public const INBOX = 'database';

    public function enabled(User $user, string $type): bool
    {
        return StaffNotificationPreference::query()
            ->where('user_id', $user->getKey())->where('event_type', $type)
            ->where('channel', self::ALL_CHANNELS)->value('enabled') ?? true;
    }

    /** @return array<int, array<string, bool>> */
    public function preferencesFor(string $type): array
    {
        return StaffNotificationPreference::query()->where('event_type', $type)
            ->get(['user_id', 'channel', 'enabled'])->groupBy('user_id')
            ->map(fn ($rows) => $rows->pluck('enabled', 'channel')->all())->all();
    }

    public function channelEnabled(array $preferences, string $channel, bool $default): bool
    {
        return ($preferences[self::ALL_CHANNELS] ?? true) && ($preferences[$channel] ?? $default);
    }

    public function setChannelEnabled(User $user, string $type, string $channel, bool $enabled): void
    {
        if ($channel === self::ALL_CHANNELS || $channel === '') {
            throw new \InvalidArgumentException('Некорректный канал служебного уведомления.');
        }
        $this->store($user, $type, $channel, $enabled);
    }

    public function setEnabled(User $user, string $type, bool $enabled): void
    {
        $this->store($user, $type, self::ALL_CHANNELS, $enabled);
    }

    private function store(User $user, string $type, string $channel, bool $enabled): void
    {
        StaffNotificationPreference::query()->upsert([
            'user_id' => $user->getKey(), 'event_type' => $type,
            'channel' => $channel, 'enabled' => $enabled,
        ], ['user_id', 'event_type', 'channel'], ['enabled']);
    }
}
