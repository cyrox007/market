<?php

use App\Models\User;
use App\Services\StaffNotifications\BatchAuthorizesStaffNotifications;
use App\Services\StaffNotifications\StaffNotificationInbox;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $failure): never {
    fwrite(STDERR, $failure::class.': '.$failure->getMessage().PHP_EOL);
    exit(1);
});
$db = DB::connection();

if (! $app->environment('testing') || $db->getDriverName() !== 'mysql'
    || $db->getDatabaseName() !== 'activity_audit_ci' || $db->getConfig('host') !== '127.0.0.1') {
    throw new RuntimeException('Профиль допускается только на изолированной MySQL CI.');
}

final class StaffInboxProfileType implements BatchAuthorizesStaffNotifications
{
    public function code(): string { return 'staff.inbox-profile'; }
    public function definition(): array { return ['title'=>'Тест','description'=>'Тест','category'=>'Тест','channels'=>[]]; }
    public function payload(array $input): array { return $input; }
    public function recipients(array $payload): iterable { return []; }
    public function allows(User $user, array $payload): bool { return $payload['visible'] === true; }
    public function message(array $payload): array { return ['title'=>'Тест', 'body'=>'Тест']; }
    public function allowedEventIds(User $user, Collection $events): array
    {
        return $events->filter(fn ($row) => $this->allows($user, $row->payload))->keys()->map(fn ($id) => (int) $id)->values()->all();
    }
}

config(['staff_notifications.events' => ['staff.inbox-profile' => StaffInboxProfileType::class]]);
$inbox = $app->make(StaffNotificationInbox::class);
$r02 = getenv('N06_R02_INBOX') === '1';
$results = [];
$plans = [];
$notificationIndexes = array_unique(array_column(DB::select('SHOW INDEX FROM notifications'), 'Key_name'));
if (! in_array('notifications_inbox_timeline', $notificationIndexes, true)) {
    throw new RuntimeException('Для сравнения нужен индекс истории N02 на актуальной схеме.');
}

function profiled(Closure $call): array
{
    $r02 = getenv('N06_R02_INBOX') === '1';
    $handlers = static fn () => DB::select("SHOW SESSION STATUS LIKE 'Handler_read%'");
    $before = $r02 ? array_column($handlers(), 'Value', 'Variable_name') : [];
    DB::flushQueryLog();
    DB::enableQueryLog();
    $memory = memory_get_usage();
    if (function_exists('memory_reset_peak_usage')) memory_reset_peak_usage();
    $start = hrtime(true);
    try {
        $value = $call();
        $elapsed = (hrtime(true) - $start) / 1e6;
        $log = DB::getQueryLog();
        $peak = max(0, memory_get_peak_usage() - $memory);
        DB::disableQueryLog();
        $after = $r02 ? array_column($handlers(), 'Value', 'Variable_name') : [];
        $delta = [];
        foreach ($before as $key => $count) $delta[$key] = (int) ($after[$key] ?? $count) - (int) $count;
        return [$value, $elapsed, $log, ['sql_ms' => array_sum(array_column($log, 'time')), 'peak_bytes' => $peak, 'handler_reads' => $delta]];
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
}

foreach ($r02 ? [100, 10000, 100000] : [0, 100, 1000, 10000] as $size) {
    $actor = User::factory()->create()->assignRole(Role::findOrCreate('super_admin', 'web'));
    $cases = [];
    $expectedUnread = 0;
    $visible = 0;
    $now = now()->subDay();
    $prefix = 'inbox-profile:'.Str::uuid().':';

    // Most newer records are denied; eligible history still must appear.
    foreach (array_chunk(range(0, max(0, $size - 1)), 500) as $chunk) {
        if (! $size) {
            break;
        }
        $events = $rows = [];
        foreach ($chunk as $n) {
            $yes = $n < (int) ($size * 0.25);
            $read = $n % 5 === 0;
            $key = $prefix.$n;
            $visible += (int) $yes;
            $expectedUnread += (int) ($yes && ! $read);
            $events[] = ['event_key' => $key, 'type' => 'staff.inbox-profile',
                'payload' => json_encode(['visible' => $yes], JSON_THROW_ON_ERROR), 'available_at' => $now, 'processed_at' => $now];
            $rows[$key] = ['id' => (string) Str::uuid(), 'type' => 'staff.inbox-profile',
                'notifiable_id' => $actor->id, 'notifiable_type' => $actor->getMorphClass(),
                'data' => json_encode(['format' => 'filament', 'title' => 'Тест профиля', 'body' => str_repeat('Данные ', 20)], JSON_THROW_ON_ERROR),
                'created_at' => $now->copy()->addSeconds(intdiv($n, 10)), 'updated_at' => $now, 'read_at' => $read ? $now : null];
        }
        DB::table('staff_notification_events')->insert($events);
        foreach (DB::table('staff_notification_events')->whereIn('event_key', array_keys($rows))->pluck('id', 'event_key') as $key => $id) {
            $rows[$key]['staff_event_id'] = $id;
        }
        DB::table('notifications')->insert(array_values($rows));
    }

    if ($r02) {
        // Первый наблюдаемый проход до прогрева; not physical InnoDB cold.
        foreach (['page' => fn () => $inbox->pageFor($actor, 20), 'unread' => fn () => $inbox->unreadCountFor($actor)] as $kind => $call) {
            [$result, $time, $log, $extra] = profiled($call);
            $cold[$kind] = ['ms' => round($time,3), 'queries' => count($log)] + $extra;
        }
    }
    for ($repeat = 0; $repeat < ($r02 ? 10 : 5); $repeat++) {
        foreach (['page' => fn () => $inbox->pageFor($actor, 20), 'unread' => fn () => $inbox->unreadCountFor($actor)] as $kind => $call) {
            [$result, $time, $log, $extra] = profiled($call);
            if (($kind === 'unread' && $result !== $expectedUnread)
                || ($kind === 'page' && $result['notifications']->count() !== min(20, $visible))) {
                throw new RuntimeException("Неожиданный результат профиля: {$size}/{$kind}.");
            }
            $cases[$kind][] = ['ms' => round($time, 3), 'queries' => count($log),
                'result_json_bytes' => strlen(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))] + ($r02 ? $extra : []);
            if ($repeat === 0) {
                $explained = [];
                foreach ($log as $query) {
                    $sql = $query['query'];
                    if (! preg_match('/^select\b/i', $sql) || ! preg_match('/from [\x60"](?:notifications|staff_notification_events)[\x60"]/i', $sql)
                        || isset($explained[$sql])) {
                        continue;
                    }
                    $plan = ['chosen' => DB::select('EXPLAIN '.$sql, $query['bindings'])];
                    if (str_contains($sql, 'from `notifications`')) {
                        $baseline = preg_replace('/from \x60notifications\x60/i',
                            'from `notifications` IGNORE INDEX (notifications_inbox_timeline)', $sql, 1);
                        $plan['without_n02_indexes'] = DB::select('EXPLAIN '.$baseline, $query['bindings']);
                    }
                    $explained[$sql] = $plan;
                }
                $plans[$size][$kind] = array_values($explained);
            }
        }
    }
    foreach ($cases as &$samples) {
        $timings = array_column($samples, 'ms');
        sort($timings);
        $samples = ['median_ms' => $timings[(int)floor((count($timings)-1)/2)], 'samples' => $samples] + ($r02 ? ['p95_ms' => $timings[(int)ceil(count($timings)*0.95)-1], 'min_ms' => min($timings), 'max_ms' => max($timings)] : []);
    }
    unset($samples);
    $results[$size] = ['visible' => $visible, 'unread' => $expectedUnread, 'metrics' => $cases] + ($r02 ? ['first_pass' => $cold] : []);
    if ($size === 10000 && ! $r02) {
        $owned = DB::table('notifications')->where('notifiable_type', $actor->getMorphClass())->where('notifiable_id', $actor->id);
        $first = (clone $owned)->orderBy('created_at')->orderBy('id')->limit(10)->pluck('id');
        $last = (clone $owned)->orderByDesc('created_at')->orderByDesc('id')->limit(10)->pluck('id');
        (clone $owned)->update(['read_at' => $now]);
        (clone $owned)->whereIn('id', $first->merge($last)->all())->update(['read_at' => null]);
        $sparse = [];
        for ($sample = 0; $sample < 5; $sample++) {
            [$count, $time, $queryLog] = profiled(fn () => $inbox->unreadCountFor($actor));
            if ($count !== 10) {
                throw new RuntimeException('Профиль редких непрочитанных должен исключать 10 запрещённых записей.');
            }
            $sparse[] = ['ms' => round($time, 3), 'queries' => count($queryLog),
                'result_json_bytes' => strlen(json_encode($count, JSON_THROW_ON_ERROR))];
            if ($sample === 0) {
                foreach ($queryLog as $sql) {
                    if (! str_contains($sql['query'], 'from `notifications`')) {
                        continue;
                    }
                    $baseline = preg_replace('/from \x60notifications\x60/i',
                        'from `notifications` IGNORE INDEX (notifications_inbox_timeline)', $sql['query'], 1);
                    $plans[$size]['unread_sparse'][] = [
                        'chosen' => DB::select('EXPLAIN '.$sql['query'], $sql['bindings']),
                        'without_n02_indexes' => DB::select('EXPLAIN '.$baseline, $sql['bindings']),
                    ];
                }
            }
        }
        $times = array_column($sparse, 'ms');
        sort($times);
        $results[$size]['unread_sparse'] = ['total_unread' => 20, 'visible_unread' => 10,
            'median_ms' => $times[2], 'samples' => $sparse];
    }
    DB::table('notifications')->where('notifiable_type', $actor->getMorphClass())->where('notifiable_id', $actor->id)->delete();
    DB::table('staff_notification_events')->where('event_key', 'like', $prefix.'%')->delete();
    $actor->delete();
}

$artifact = ['scope' => 'isolated CI MySQL; synthetic records only', 'mysql' => DB::selectOne('select version() as version')->version,
    'sizes' => $results, 'plans' => $plans];
$report = json_encode($artifact, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL;
file_put_contents($r02 ? '/tmp/n06-r02-inbox.json' : '/tmp/staff-notification-inbox-mysql.json', $report);
echo $report;
