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

    private const COUNTS = [
        'events', 'deliveries', 'events_selected', 'deliveries_selected',
        'dispatch_initiated', 'dispatch_errors', 'skipped', 'quarantined', 'deferred',
    ];

    public function record(string $result, array $counts = []): void
    {
        try {
            $saved = Cache::put(self::KEY, [
                'schema' => 2,
                'finished_at' => now()->utc()->format('Y-m-d\\TH:i:s\\Z'),
                'result' => in_array($result, ['completed', 'partial', 'error'], true) ? $result : 'error',
                'reason_code' => $this->reason($counts['reason_code'] ?? null),
            ] + $this->counts($counts), now()->addDays(7));
            if (! $saved) {
                logger()->warning('Кеш не подтвердил запись состояния служебного восстановления');
            }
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
                || ! preg_match('/\\A\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}:\\d{2}Z\\z/', $value['finished_at'])
                || ! in_array($value['result'] ?? null, ['completed', 'partial', 'error'], true)) {
                return null;
            }

            // Старый completed мог скрывать отказ брокера: не выдаём его за достоверный итог.
            $current = ($value['schema'] ?? null) === 2;
            $counts = $current ? $value : array_intersect_key($value, array_flip(['events', 'deliveries']));

            return [
                'finished_at' => $value['finished_at'],
                'result' => $current ? $value['result'] : 'unknown',
                'reason_code' => $current ? $this->reason($value['reason_code'] ?? null) : null,
            ] + $this->counts($counts);
        } catch (Throwable) {
            return null;
        }
    }

    private function counts(array $value): array
    {
        $counts = [];
        foreach (self::COUNTS as $key) {
            $counts[$key] = is_int($value[$key] ?? null) ? max(0, min(500, $value[$key])) : null;
        }

        return $counts;
    }

    private function reason(mixed $value): ?string
    {
        return in_array($value, ['queue_dispatch_failed', 'queue_driver_unavailable'], true) ? $value : null;
    }
}
