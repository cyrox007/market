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
        $e = $this->groupedCounts(StaffNotificationEvent::query()->getQuery()->getConnection()->query()->fromSub($events, 'classified'));
        $deliveries = StaffNotificationDelivery::query()->selectRaw("$deliveryCase as diagnostic_state, created_at, sent_at, attempts", $deliveryBindings)->toBase();
        $d = $this->groupedCounts(StaffNotificationDelivery::query()->getQuery()->getConnection()->query()->fromSub($deliveries, 'classified'), true);
        $count = static fn ($groups, string $state): int => (int) ($groups->get($state)->n ?? 0);

        return [
            'events_pending' => $count($e, 'pending'),
            'events_deferred' => $count($e, 'deferred'),
            'events_processed' => $count($e, 'processed'),
            'events_failed' => $count($e, 'failed'),
            'oldest_pending_seconds' => $this->age($e->get('pending')->oldest ?? null),
            'deliveries_pending' => $count($d, 'pending'),
            'deliveries_deferred' => $count($d, 'deferred'),
            'deliveries_active_lease' => $count($d, 'active_lease'),
            'deliveries_expired_lease' => $count($d, 'expired_lease'),
            'deliveries_failed' => $count($d, 'failed'),
            'deliveries_exhausted' => (int) ($d->get('failed')->exhausted ?? 0),
            'deliveries_uncertain' => $count($d, 'uncertain'),
            'deliveries_skipped' => $count($d, 'skipped'),
            'deliveries_sent' => $count($d, 'sent'),
            'deliveries_sent_24h' => (int) ($d->get('sent')->sent_24h ?? 0),
            'oldest_delivery_pending_seconds' => $this->age($d->get('pending')->oldest ?? null),
            'last_recovery' => app(StaffNotificationRecoveryStatus::class)->latest(),
        ];
    }

    public const CUSTOMER_STATES = ['attention', 'all', 'pending', 'deferred', 'active_lease', 'expired_lease', 'failed', 'uncertain', 'skipped', 'sent'];

    /** Покупательские доставки отображаются на той же странице и с тем же эксплуатационным доступом. */
    private function customerDeliveryQuery(): \Illuminate\Database\Query\Builder
    {
        $now = now()->toDateTimeString();
        $case = "CASE WHEN d.state IN ('pending', 'processing') AND (d.lease_until IS NULL OR d.lease_until <= ?) AND d.attempt_started_at IS NOT NULL THEN 'uncertain'
            WHEN d.state = 'processing' AND d.lease_until > ? THEN 'active_lease'
            WHEN d.state = 'processing' THEN 'expired_lease'
            WHEN d.state = 'pending' AND d.available_at > ? THEN 'deferred' ELSE d.state END";
        $base = \App\Models\CustomerNotificationDelivery::query()->from('customer_notification_deliveries as d')
            ->join('customer_notification_events as e', 'e.id', '=', 'd.event_id')
            ->select(['d.id', 'd.event_id', 'e.type', 'd.channel', 'd.attempts', 'd.reason', 'd.created_at', 'd.available_at', 'd.lease_until', 'd.sent_at'])
            ->selectRaw("$case AS diagnostic_state", [$now, $now, $now])
            ->selectRaw("CASE WHEN d.channel = 'mail' AND e.type IN ('order.created', 'order.cancelled') THEN 1 ELSE 0 END AS mandatory")
            ->toBase();
        return $base->getConnection()->query()->fromSub($base, 'customer_deliveries');
    }

    public function customerDeliverySummary(): array
    {
        $groups = $this->customerDeliveryQuery()->selectRaw('diagnostic_state, mandatory, COUNT(*) AS n, MIN(created_at) AS oldest')->groupBy('diagnostic_state', 'mandatory')->get();
        $counts = array_fill_keys(array_slice(self::CUSTOMER_STATES, 2), 0);
        $mandatoryAttention = 0;
        $oldest = null;
        foreach ($groups as $group) {
            if (isset($counts[$group->diagnostic_state])) { $counts[$group->diagnostic_state] += (int) $group->n; }
            if ($group->mandatory && $group->diagnostic_state !== 'sent') { $mandatoryAttention += (int) $group->n; }
            if (in_array($group->diagnostic_state, ['pending', 'deferred', 'expired_lease'], true) && $group->oldest !== null) {
                $age = $this->age($group->oldest); $oldest = max($oldest ?? 0, $age ?? 0);
            }
        }
        return $counts + ['mandatory_attention' => $mandatoryAttention, 'oldest_pending_seconds' => $oldest];
    }

    public function customerDeliveries(string $state = 'attention', int $perPage = 25, int $page = 1, bool $includeQuarantine = false): LengthAwarePaginator
    {
        if (! in_array($state, self::CUSTOMER_STATES, true)) { throw new InvalidArgumentException('Неизвестный фильтр доставки.'); }
        $query = $this->customerDeliveryQuery();
        if (! $includeQuarantine) { $query->where('diagnostic_state', '!=', 'uncertain'); }
        if ($state === 'attention') { $query->where('diagnostic_state', '!=', 'sent'); }
        elseif ($state !== 'all') { $query->where('diagnostic_state', $state); }
        return $query->orderByDesc('id')->paginate($this->pageSize($perPage), page: $this->page($page))->through(function ($row): array {
            // Только закрытый перечень кодов причин; никогда тело, заголовок, адрес, токен, хэш получателя или ключ аренды.
            $reason = in_array($row->reason, ['recipient_changed', 'not_applicable', 'prepare_database_error', 'prepare_error', 'transport_not_started', 'transport_outcome_unknown', 'expired_started_lease', 'attempt_limit', 'telegram_forbidden', 'telegram_rejected', 'telegram_retry_limit', 'push_subscription_expired', 'push_rejected'], true) ? $row->reason : null;
            return ['id' => (int) $row->id, 'event_id' => (int) $row->event_id, 'type' => $this->safeCode($row->type),
                'channel' => $this->safeCode($row->channel, 40), 'status' => $this->safeCode($row->diagnostic_state), 'attempts' => (int) $row->attempts,
                'mandatory' => (bool) $row->mandatory, 'reason' => $reason, 'created_at' => $row->created_at, 'available_at' => $row->available_at,
                'lease_until' => $row->lease_until, 'sent_at' => $row->sent_at];
        });
    }

    private function groupedCounts(\Illuminate\Database\Query\Builder $query, bool $deliveries = false): \Illuminate\Support\Collection
    {
        // Один GROUP BY по максимум восьми состояниям вместо повторного CASE
        // для каждой условной агрегации; отсутствующие группы дают нули.
        $query->selectRaw('diagnostic_state, COUNT(*) as n, MIN(created_at) as oldest');
        if ($deliveries) {
            $query->selectRaw('COUNT(CASE WHEN attempts >= ? THEN 1 END) as exhausted', [StaffNotifications::MAX_ATTEMPTS])
                ->selectRaw('COUNT(CASE WHEN sent_at >= ? THEN 1 END) as sent_24h', [now()->subDay()]);
        }

        return $query->groupBy('diagnostic_state')->get()->keyBy('diagnostic_state');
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
        $table = 'staff_notification_deliveries';
        $filters = $this->validateFilters($filters, 'deliveries');
        $perPage = $this->pageSize($perPage);
        $page = $this->page($page);
        $stamp = now()->toDateTimeString();
        $base = $this->deliveryBaseQuery($filters, $includeQuarantine, $stamp);
        $joined = $this->deliveryQuery($filters, $includeQuarantine, $stamp);
        $total = $this->deliveryTotal($base, $joined, $filters, $includeQuarantine);

        // Как и штатный paginate, не читаем строки пустой выборки.
        // Для страницы за границей total результат также пуст.
        $rows = $joined->getModel()->newCollection();
        if ($total > ($page - 1) * $perPage) {
            if (! isset($filters['type']) && ! isset($filters['event_id'])) {
                // Сначала ограничиваем идентификаторы по фильтрам доставки.
                // NULL staff_event_id исключается до OFFSET, а данные события
                // и уведомления присоединяются только к выбранной странице.
                $legacy = $base->getQuery()->getConnection()->table('notifications')
                    ->whereNull('staff_event_id')->select('id');
                $ids = (clone $base)->toBase()->select("$table.id")
                    ->whereNotIn("$table.notification_id", $legacy)
                    ->orderByDesc("$table.id")->forPage($page, $perPage);
                $rows = $this->deliveryQuery([], true, $stamp)
                    ->joinSub($ids, 'selected_deliveries', fn ($join) => $join->on('selected_deliveries.id', '=', "$table.id"))
                    ->orderByDesc("$table.id")->get();
            } else {
                // Для широкого типа MySQL иначе сортировал весь результат
                // соединения до LIMIT 25. Узкие/смешанные фильтры оставляем
                // штатному оптимизатору; SQLite сохраняет обычный SQL.
                $wideType = isset($filters['type']) && count($filters) === 1;
                $pageQuery = $wideType && $base->getQuery()->getConnection()->getDriverName() === 'mysql'
                    ? $this->deliveryQuery($filters, $includeQuarantine, $stamp, true)
                    : $joined;
                $rows = $pageQuery->orderByDesc("$table.id")->forPage($page, $perPage)->get();
            }
        }

        return new \Illuminate\Pagination\LengthAwarePaginator(
            $rows->map(fn ($row) => $this->safeDelivery($row)), $total, $perPage, $page,
            ['path' => \Illuminate\Pagination\Paginator::resolveCurrentPath(), 'pageName' => 'page'],
        );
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

    /** Фильтры только по доставке; используются одинаково в COUNT и отборе ID. */
    private function deliveryBaseQuery(array $filters, bool $includeQuarantine, string $stamp): Builder
    {
        $table = 'staff_notification_deliveries';
        [$case, $bindings] = $this->deliveryState($stamp, $table.'.');
        $query = StaffNotificationDelivery::query();
        if (! $includeQuarantine) {
            $query->whereNull("$table.uncertain_at");
        }
        $this->commonFilters($query, array_diff_key($filters, ['type' => true]), $table, 'e.type', $case, $bindings);
        foreach (['delivery_id' => "$table.id", 'channel' => "$table.channel"] as $filter => $column) {
            if (isset($filters[$filter])) {
                $query->where($column, $filters[$filter]);
            }
        }

        return $query;
    }

    private function deliveryQuery(array $filters, bool $includeQuarantine, ?string $stamp = null, bool $straight = false): Builder
    {
        $table = 'staff_notification_deliveries';
        $stamp ??= now()->toDateTimeString();
        $filters = $this->validateFilters($filters, 'deliveries');
        [$case, $bindings] = $this->deliveryState($stamp, $table.'.');
        $query = $this->deliveryBaseQuery($filters, $includeQuarantine, $stamp)
            ->join('notifications', 'notifications.id', '=', "$table.notification_id")
            ->join('staff_notification_events as e', 'e.id', '=', 'notifications.staff_event_id');
        $columns = array_map(fn ($column) => "$table.$column", ['notification_id', 'channel', 'attempts', 'reason_code', 'reason_at', 'created_at', 'available_at', 'sent_at', 'skipped_at', 'failed_at', 'lease_until', 'attempt_started_at', 'uncertain_at']);
        if ($straight) {
            // Фиксированный MySQL optimizer hint; имена/условия не берутся от пользователя.
            $query->selectRaw("STRAIGHT_JOIN $table.id");
        } else {
            $query->select("$table.id");
        }
        $query->addSelect($columns)->addSelect('e.id as event_id', 'e.type')->selectRaw("$case as status", $bindings);
        if (isset($filters['type'])) {
            $query->where('e.type', $filters['type']);
        }
        if (isset($filters['event_id'])) {
            $query->where('e.id', $filters['event_id']);
        }

        return $query;
    }

    private function countProjection(Builder $query): \Illuminate\Database\Query\Builder
    {
        return (clone $query)->toBase()->cloneWithout(['columns', 'orders', 'limit', 'offset'])
            ->cloneWithoutBindings(['select', 'order'])->selectRaw('COUNT(*)');
    }

    private function deliveryTotal(Builder $base, Builder $joined, array $filters, bool $includeQuarantine): int
    {
        $table = 'staff_notification_deliveries';
        $connection = $base->getQuery()->getConnection();
        $wideType = isset($filters['type']) && count($filters) === 1 && $connection->getDriverName() === 'mysql';
        if (isset($filters['event_id']) || (isset($filters['type']) && ! $wideType)) {
            return $joined->toBase()->getCountForPagination();
        }

        // FK delivery.notification_id и nullable FK notification.staff_event_id:
        // число строк inner join равно всем подходящим доставкам минус только
        // те, у которых уведомление не связано с событием. Два индексируемых
        // подзапроса в одном SQL, без обхода 100k валидных связей.
        $all = $this->countProjection($base);
        $legacy = $this->countProjection((clone $base)
            ->join('notifications', 'notifications.id', '=', "$table.notification_id")
            ->whereNull('notifications.staff_event_id'));
        if (! $wideType) {
            $counts = $connection->query()->selectSub($all, 'all_count')->selectSub($legacy, 'legacy_count')->first();
            return (int) $counts->all_count - (int) $counts->legacy_count;
        }

        // При широком фильтре типа выбираем положительный count либо
        // эквивалентное дополнение. Доля событий — только эвристика стоимости,
        // корректность результата от распределения доставок не зависит.
        $type = $filters['type'];
        $positive = $this->eventTypeCount($type, '=', $includeQuarantine);
        $other = $this->eventTypeCount($type, '<>', $includeQuarantine);
        $distribution = StaffNotificationEvent::query()->selectRaw(
            'COUNT(*) as total, COALESCE(SUM(CASE WHEN type = ? THEN 1 ELSE 0 END), 0) as matched', [$type],
        )->toBase();
        $expression = "CASE WHEN matched <= total - matched THEN ({$positive->toSql()}) "
            ."ELSE ({$all->toSql()}) - ({$legacy->toSql()}) - ({$other->toSql()}) END as aggregate";
        $count = $connection->query()->fromSub($distribution, 'distribution')->selectRaw($expression, [
            ...$positive->getBindings(), ...$all->getBindings(), ...$legacy->getBindings(), ...$other->getBindings(),
        ])->first();

        return (int) $count->aggregate;
    }

    private function eventTypeCount(string $type, string $operator, bool $includeQuarantine): \Illuminate\Database\Query\Builder
    {
        // Только для одиночного фильтра type в MySQL: сначала отбираем
        // события, затем их уведомления и доставки. Иначе оптимизатор
        // читал все связи до проверки редкого противоположного типа.
        $query = StaffNotificationEvent::query()
            ->join('notifications', 'notifications.staff_event_id', '=', 'staff_notification_events.id')
            ->join('staff_notification_deliveries', 'staff_notification_deliveries.notification_id', '=', 'notifications.id')
            ->where('staff_notification_events.type', $operator, $type);
        if (! $includeQuarantine) {
            $query->whereNull('staff_notification_deliveries.uncertain_at');
        }

        return $query->toBase()->selectRaw('STRAIGHT_JOIN COUNT(*)');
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
