<?php

namespace App\Services\StaffNotifications;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Последний фактический запуск команды, не heartbeat worker. При отсутствии
 * общего кеша/истечении TTL состояние неизвестно, а не «система работает».
 */
final class StaffNotificationRecoveryStatus
{
    private const KEY = 'staff-notifications:last-recovery';

    public function record(string $result, array $counts = []): void
    {
        try {
            Cache::put(self::KEY, [
                'finished_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
                'result' => $result === 'completed' ? 'completed' : 'error',
                'events' => isset($counts['events']) ? max(0, min(500, (int) $counts['events'])) : null,
                'deliveries' => isset($counts['deliveries']) ? max(0, min(500, (int) $counts['deliveries'])) : null,
            ], now()->addDays(7));
        } catch (Throwable $failure) {
            logger()->warning('Не удалось сохранить состояние служебного восстановления', ['failure_type' => $failure::class]);
        }
    }

    public function latest(): ?array
    {
        try {
            $value = Cache::get(self::KEY);
            if (! is_array($value)
                || ! is_string($value['finished_at'] ?? null)
                || ! preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/', $value['finished_at'])
                || ! in_array($value['result'] ?? null, ['completed', 'error'], true)) {
                return null;
            }

            return [
                'finished_at' => $value['finished_at'],
                'result' => $value['result'],
                'events' => is_int($value['events'] ?? null) ? max(0, min(500, $value['events'])) : null,
                'deliveries' => is_int($value['deliveries'] ?? null) ? max(0, min(500, $value['deliveries'])) : null,
            ];
        } catch (Throwable) {
            return null;
        }
    }
}
