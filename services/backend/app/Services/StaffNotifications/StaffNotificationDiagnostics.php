<?php

namespace App\Services\StaffNotifications;

use App\Jobs\DeliverStaffNotification;
use App\Services\Mail\StaffSmtpTransport;
use App\Models\StaffNotificationDelivery;
use Illuminate\Support\Str;
use App\Models\StaffNotificationEvent;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Throwable;

final class StaffNotificationDiagnostics
{
    private const EVENT_STATES = ['processed', 'failed', 'deferred', 'pending'];
    private const DELIVERY_STATES = ['uncertain', 'sent', 'skipped', 'failed', 'active_lease', 'expired_lease', 'deferred', 'pending'];

    public function summary(bool $includeQuarantine = false): array
    {
        $now = now()->toDateTimeString();
        [$eventCase, $eventBindings] = $this->eventState($now);
        [$deliveryCase, $deliveryBindings] = $this->deliveryState($now);

        $events = StaffNotificationEvent::query()->selectRaw("$eventCase as diagnostic_state, created_at", $eventBindings)->toBase();
        $e = $this->counts(StaffNotificationEvent::query()->getQuery()->getConnection()->query()->fromSub($events, 'classified'), self::EVENT_STATES);
        $deliveries = StaffNotificationDelivery::query()->selectRaw("$deliveryCase as diagnostic_state, created_at, sent_at, attempts", $deliveryBindings)->toBase();
        $d = $this->counts(StaffNotificationDelivery::query()->getQuery()->getConnection()->query()->fromSub($deliveries, 'classified'), self::DELIVERY_STATES, true);

        return [
            'events_pending' => (int) $e->pending,
            'events_deferred' => (int) $e->deferred,
            'events_processed' => (int) $e->processed,
            'events_failed' => (int) $e->failed,
            'oldest_pending_seconds' => $this->age($e->oldest_pending),
            'deliveries_pending' => (int) $d->pending,
            'deliveries_deferred' => (int) $d->deferred,
            'deliveries_active_lease' => (int) $d->active_lease,
            'deliveries_expired_lease' => (int) $d->expired_lease,
            'deliveries_failed' => (int) $d->failed,
            'deliveries_exhausted' => (int) $d->exhausted,
            'deliveries_uncertain' => (int) $d->uncertain,
            'deliveries_skipped' => (int) $d->skipped,
            'deliveries_sent' => (int) $d->sent,
            'deliveries_sent_24h' => (int) $d->sent_24h,
            'oldest_delivery_pending_seconds' => $this->age($d->oldest_pending),
            'last_recovery' => app(StaffNotificationRecoveryStatus::class)->latest(),
        ];
    }

    private function counts(\Illuminate\Database\Query\Builder $query, array $states, bool $deliveries = false): object
    {
        foreach ($states as $state) {
            $query->selectRaw("COUNT(CASE WHEN diagnostic_state = ? THEN 1 END) as $state", [$state]);
        }
        $query->selectRaw("MIN(CASE WHEN diagnostic_state = 'pending' THEN created_at END) as oldest_pending");
        if ($deliveries) {
            $query->selectRaw("COUNT(CASE WHEN diagnostic_state = 'failed' AND attempts >= ? THEN 1 END) as exhausted", [StaffNotifications::MAX_ATTEMPTS])
                ->selectRaw("COUNT(CASE WHEN diagnostic_state = 'sent' AND sent_at >= ? THEN 1 END) as sent_24h", [now()->subDay()]);
        }

        return $query->first();
    }

    private function age(?string $date): ?int
    {
        return $date === null ? null : max(0, now()->timestamp - CarbonImmutable::parse($date)->timestamp);
    }

    public function events(array $filters = [], int $perPage = 25, int $page = 1, bool $includeQuarantine = false): LengthAwarePaginator
    {
        return $this->eventQuery($filters, $includeQuarantine)->orderByDesc('staff_notification_events.id')
            ->paginate($this->pageSize($perPage), page: $this->page($page))
            ->through(fn ($row) => $this->safeEvent($row));
    }

    public function deliveries(array $filters = [], int $perPage = 25, int $page = 1, bool $includeQuarantine = false): LengthAwarePaginator
    {
        return $this->deliveryQuery($filters, $includeQuarantine)->orderByDesc('staff_notification_deliveries.id')
            ->paginate($this->pageSize($perPage), page: $this->page($page))
            ->through(fn ($row) => $this->safeDelivery($row));
    }

    public function eventDetail(int $id, bool $includeQuarantine = false): ?array
    {
        $row = $this->eventQuery(['event_id' => $id], $includeQuarantine)->first();

        return $row ? $this->safeEvent($row) : null;
    }

    public function deliveryDetail(int $id, bool $includeQuarantine = false): ?array
    {
        $row = $this->deliveryQuery(['delivery_id' => $id], $includeQuarantine)->first();

        $notificationId = $row?->getRawOriginal('notification_id');
        return $row ? $this->safeDelivery($row) + ['notification_id' => is_string($notificationId) && Str::isUuid($notificationId) ? $notificationId : null] : null;
    }

    private function eventQuery(array $filters, bool $includeQuarantine): Builder
    {
        $table = 'staff_notification_events';
        [$case, $bindings] = $this->eventState(now()->toDateTimeString(), $table.'.');
        $query = StaffNotificationEvent::query()->select(array_map(fn ($column) => "$table.$column", ['id', 'type', 'attempts', 'reason_code', 'reason_at', 'created_at', 'registered_at', 'available_at', 'processed_at', 'failed_at']))
            ->selectRaw("$case as status", $bindings);
        $filters = $this->validateFilters($filters, 'events');
        $this->commonFilters($query, $filters, $table, "$table.type", $case, $bindings);
        if (isset($filters['event_id'])) {
            $query->where("$table.id", $filters['event_id']);
        }
        if (isset($filters['channel']) || isset($filters['delivery_id'])) {
            $query->whereExists(function ($related) use ($filters, $includeQuarantine, $table): void {
                $related->selectRaw('1')->from('notifications')
                    ->join('staff_notification_deliveries as d', 'd.notification_id', '=', 'notifications.id')
                    ->whereColumn('notifications.staff_event_id', "$table.id");
                if (! $includeQuarantine) {
                    $related->whereNull('d.uncertain_at');
                }
                if (isset($filters['channel'])) {
                    $related->where('d.channel', $filters['channel']);
                }
                if (isset($filters['delivery_id'])) {
                    $related->where('d.id', $filters['delivery_id']);
                }
            });
        }

        return $query;
    }

    private function deliveryQuery(array $filters, bool $includeQuarantine): Builder
    {
        $table = 'staff_notification_deliveries';
        [$case, $bindings] = $this->deliveryState(now()->toDateTimeString(), $table.'.');
        $query = StaffNotificationDelivery::query()
            ->join('notifications', 'notifications.id', '=', "$table.notification_id")
            ->join('staff_notification_events as e', 'e.id', '=', 'notifications.staff_event_id')
            ->select(array_map(fn ($column) => "$table.$column", ['id', 'notification_id', 'channel', 'attempts', 'reason_code', 'reason_at', 'created_at', 'available_at', 'sent_at', 'skipped_at', 'failed_at', 'lease_until', 'attempt_started_at', 'uncertain_at']))
            ->addSelect('e.id as event_id', 'e.type')->selectRaw("$case as status", $bindings);
        if (! $includeQuarantine) {
            $query->whereNull("$table.uncertain_at");
        }
        $filters = $this->validateFilters($filters, 'deliveries');
        $this->commonFilters($query, $filters, $table, 'e.type', $case, $bindings);
        foreach (['event_id' => 'e.id', 'delivery_id' => "$table.id", 'channel' => "$table.channel"] as $filter => $column) {
            if (isset($filters[$filter])) {
                $query->where($column, $filters[$filter]);
            }
        }

        return $query;
    }

    private function commonFilters(Builder $query, array $filters, string $table, string $type, string $case, array $bindings): void
    {
        if (isset($filters['from'])) {
            $query->where("$table.created_at", '>=', $filters['from']);
        }
        if (isset($filters['to'])) {
            $query->where("$table.created_at", '<', CarbonImmutable::parse($filters['to'])->addDay()->toDateString());
        }
        if (isset($filters['type'])) {
            $query->where($type, $filters['type']);
        }
        if (isset($filters['reason'])) {
            $query->where("$table.reason_code", $filters['reason']);
        }
        if (isset($filters['status'])) {
            $status = $filters['status'];
            if ($table === 'staff_notification_deliveries' && in_array($status, ['failed', 'exhausted'], true)) {
                // Та же precedence, что в deliveryState(), но без CASE в
                // предикате: существующий индекс sent/skipped/failed пригоден.
                $query->whereNull("$table.uncertain_at")->whereNull("$table.sent_at")
                    ->whereNull("$table.skipped_at")->whereNotNull("$table.failed_at");
            } else {
                $query->whereRaw("($case) = ?", [...$bindings, $status === 'exhausted' ? 'failed' : $status]);
            }
            if ($status === 'exhausted') {
                if ($table === 'staff_notification_events') {
                    $query->whereRaw('1 = 0');
                } else {
                    $query->where("$table.attempts", '>=', StaffNotifications::MAX_ATTEMPTS);
                }
            }
        }
    }

    public function validateFilters(array $filters, string $kind): array
    {
        return $this->validate($filters, match ($kind) {
            'events', 'deliveries' => array_values(array_unique([...self::EVENT_STATES, ...self::DELIVERY_STATES, 'exhausted'])),
            default => throw new InvalidArgumentException('Неизвестный вид диагностики.'),
        });
    }

    private function validate(array $filters, array $states): array
    {
        $valid = [];
        foreach ($filters as $key => $value) {
            if (! in_array($key, ['from', 'to', 'type', 'channel', 'status', 'reason', 'event_id', 'delivery_id'], true)) {
                throw new InvalidArgumentException('Неизвестный фильтр.');
            }
            if ($value === null || $value === '') {
                continue;
            }
            $ok = match ($key) {
                'from', 'to' => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4)),
                'type' => is_string($value) && preg_match('/^[A-Za-z0-9._-]{1,80}$/D', $value),
                'channel' => is_string($value) && preg_match('/^[A-Za-z0-9._-]{1,40}$/D', $value),
                'status' => is_string($value) && in_array($value, $states, true),
                'reason' => is_string($value) && $this->reason($value) !== null,
                default => (is_int($value) || (is_string($value) && ctype_digit($value))) && filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false,
            };
            if (! $ok) {
                throw new InvalidArgumentException('Некорректное значение фильтра.');
            }
            $valid[$key] = $value;
        }
        if (isset($valid['from'], $valid['to']) && $valid['from'] > $valid['to']) {
            throw new InvalidArgumentException('Некорректный диапазон дат.');
        }

        return $valid;
    }

    private function eventState(string $now, string $p = ''): array
    {
        return ["CASE WHEN {$p}processed_at IS NOT NULL THEN 'processed' WHEN {$p}failed_at IS NOT NULL THEN 'failed' WHEN {$p}available_at > ? THEN 'deferred' ELSE 'pending' END", [$now]];
    }

    private function deliveryState(string $now, string $p = ''): array
    {
        return ["CASE WHEN {$p}uncertain_at IS NOT NULL THEN 'uncertain' WHEN {$p}sent_at IS NOT NULL THEN 'sent' WHEN {$p}skipped_at IS NOT NULL THEN 'skipped' WHEN {$p}failed_at IS NOT NULL THEN 'failed' WHEN {$p}lease_until > ? THEN 'active_lease' WHEN {$p}lease_until IS NOT NULL THEN 'expired_lease' WHEN {$p}available_at > ? THEN 'deferred' ELSE 'pending' END", [$now, $now]];
    }

    private function reason(?string $reason): ?string
    {
        return $reason !== null && in_array($reason, array_column(StaffNotificationReason::cases(), 'value'), true) ? $reason : null;
    }

    private function safeEvent(StaffNotificationEvent $row): array
    {
        return $this->safeFields($row, ['id', 'type', 'status', 'attempts', 'reason_at', 'created_at', 'registered_at', 'available_at', 'processed_at', 'failed_at']) + $this->safeReason($row->reason_code);
    }

    private function safeDelivery(StaffNotificationDelivery $row): array
    {
        return $this->safeFields($row, ['id', 'event_id', 'type', 'channel', 'status', 'attempts', 'reason_at', 'created_at', 'available_at', 'sent_at', 'skipped_at', 'failed_at', 'lease_until', 'attempt_started_at', 'uncertain_at']) + $this->safeReason($row->reason_code);
    }

    private function safeReason(?string $code): array
    {
        $reason = $code === null ? null : StaffNotificationReason::tryFrom($code);
        return ['reason' => $reason?->value, 'reason_label' => $reason?->label()];
    }

    private function safeFields(\Illuminate\Database\Eloquent\Model $row, array $keys): array
    {
        $out = [];
        foreach ($keys as $key) {
            $value = $row->getRawOriginal($key);
            $out[$key] = match ($key) {
                'id', 'event_id', 'attempts' => (int) $value,
                'type' => $this->safeCode($value, 80),
                'channel' => $this->safeCode($value, 40),
                default => $value,
            };
        }

        return $out;
    }

    private function pageSize(int $size): int
    {
        return max(1, min(100, $size));
    }

    private function page(int $page): int
    {
        return max(1, min(10000, $page));
    }

    private function safeCode(mixed $value, int $max = 80): string
    {
        return is_string($value) && strlen($value) <= $max && preg_match('/^[A-Za-z0-9._-]+$/D', $value) ? $value : 'UNKNOWN';
    }

    public function configuration(): array
    {
        $connection = (string) config('queue.default');
        $driver = config('queue.connections.'.$connection.'.driver');
        $queue = config('queue.connections.'.$connection.'.queue', 'default');
        $warnings = [];
        $size = null;
        if (in_array($driver, ['database', 'redis'], true)) {
            try {
                $size = Queue::connection($connection)->size($queue);
            } catch (Throwable) {
                $warnings[] = 'Не удалось получить размер общей очереди.';
            }
        } elseif (! in_array($driver, ['beanstalkd', 'sqs'], true)) {
            $warnings[] = 'Настроен несовместимый с фоновой доставкой драйвер очереди.';
        }
        $job = new DeliverStaffNotification(1);
        $retryAfter = config('queue.connections.'.$connection.'.retry_after');
        $workerTimeout = (int) config('queue_workers.timeout', 120);
        if (is_numeric($retryAfter) && (int) $retryAfter <= max($job->timeout, $workerTimeout)) {
            $warnings[] = 'retry_after должен превышать тайм-аут задания доставки и тайм-аут штатного воркера событий.';
        } elseif (! is_numeric($retryAfter)) {
            $warnings[] = 'Срок видимости/повтора брокера не подтверждён конфигурацией.';
        }
        if (! in_array(config('cache.default'), ['database', 'redis', 'memcached', 'dynamodb'], true)) {
            $warnings[] = 'Общий кеш блокировок уникальности не подтверждён конфигурацией.';
        }
        if ($connection !== config('queue_workers.connection') || ! in_array($queue, config('queue_workers.queues', []), true)) {
            $warnings[] = 'Конфигурация штатных воркеров не включает используемую очередь.';
        }

        return [
            'mail_active' => StaffMailActivation::current() !== null,
            'recovery_enabled' => config('staff_notifications.recovery_enabled') === true,
            'queue_connection' => $this->safeCode($connection),
            'queue_driver' => $this->safeCode($driver),
            'queue_size' => $size,
            'queue_retry_after' => is_numeric($retryAfter) ? (int) $retryAfter : null,
            'worker_timeout' => $workerTimeout,
            'delivery_timeout' => $job->timeout,
            'lease_seconds' => StaffNotifications::LEASE_SECONDS,
            'unique_seconds' => $job->uniqueFor,
            'smtp_operation_timeout' => StaffSmtpTransport::MAX_OPERATION_TIMEOUT,
            'attempt_limit' => StaffNotifications::MAX_ATTEMPTS,
            'worker_state' => 'UNKNOWN',
            'scheduler_state' => 'UNKNOWN',
            'warnings' => $warnings,
        ];
    }
}
