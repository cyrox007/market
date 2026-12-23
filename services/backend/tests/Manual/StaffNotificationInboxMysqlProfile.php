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
$variants = [];
if ($r02) {
    if (getenv('N06_R02_INBOX_IDENTICAL') === '1') {
        $raw = getenv('N06_R02_INBOX_BASELINE_RAW');
        $actual = (new ReflectionClass($inbox))->getFileName();
        if (! is_string($raw) || ! is_file($raw) || ! is_string($actual)
            || hash_file('sha256', $raw) !== hash_file('sha256', $actual)) {
            throw new RuntimeException('N06-R02: исходники общей реализации inbox не совпадают.');
        }
        $variants = ['N06-R01/R02-shared-source' => $inbox];
    } else {
        $baseline = getenv('N06_R02_INBOX_BASELINE');
        if (! is_string($baseline) || ! is_file($baseline)) throw new RuntimeException('N06-R02: нужен baseline исходник inbox.');
        require $baseline;
        $variants = ['N06-R01' => new \App\Services\StaffNotifications\StaffNotificationInboxBaseline(app(\App\Services\StaffNotifications\StaffNotificationAccess::class)), 'N06-R02' => $inbox];
    }
}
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
        $kind = getenv('N06_R02_INBOX_KIND');
        if (! in_array($kind, ['page','unread'], true)) throw new RuntimeException('N06-R02: неизвестный профиль inbox.');
        $reference = null; $samples = []; $first = [];
        $sample = static function ($service) use ($actor,$kind,$expectedUnread,$visible,&$reference): array {
            [$result,$time,$log,$extra] = profiled(fn()=> $kind==='page' ? $service->pageFor($actor,20) : $service->unreadCountFor($actor));
            $value = $kind==='page'
                ? ['ids'=>$result['notifications']->pluck('id')->all(),'next'=>$result['next']]
                : $result;
            if (($kind==='page' && count($value['ids'])!==min(20,$visible)) || ($kind==='unread' && $value!==$expectedUnread)) {
                throw new RuntimeException('N06-R02: неправильное число разрешённых записей.');
            }
            if ($reference===null) $reference=$value;
            elseif ($reference!==$value) throw new RuntimeException('N06-R02: изменена выдача или курсор.');
            return [['ms'=>round($time,3),'queries'=>count($log),'result_json_bytes'=>strlen(json_encode($result,JSON_THROW_ON_ERROR))]+$extra,$log];
        };
        // Отдельный первый проход, затем чередование версий на тех же строках.
        foreach ($variants as $variant=>$service) {
            [$metric,$log]=$sample($service);
            $first[$variant]=$metric;
            // N06-R01 на 100k ранее дважды занимал 8–11 минут на один
            // вызов; десять повторов не помещаются в лабораторный бюджет.
            // Один точный замер baseline на тех же строках и runner,
            // десять повторов кандидата; baseline percentile не выводим.
            if ($size === 100000 && $variant === 'N06-R01') {
                $samples[$variant] = [$metric];
                $partial = json_encode(['size'=>$size, 'kind'=>$kind, 'variant'=>$variant,
                    'repeat'=>'baseline_single', 'metric'=>$metric], JSON_THROW_ON_ERROR);
                if (is_dir('/tmp/n06-r02')) {
                    file_put_contents('/tmp/n06-r02/inbox-samples.ndjson', $partial.PHP_EOL, FILE_APPEND);
                }
                fwrite(STDERR, 'N06_R02_INBOX_SAMPLE '.$partial.PHP_EOL);
            }
            $queries=array_values(array_filter($log,static function($q):bool{
                $sql=strtolower($q['query']);
                return str_contains($sql,'notifications') && str_contains($sql,'staff_event_id')
                    && str_contains($sql,'order by') && !str_starts_with(ltrim($sql),'select *');
            }));
            if($queries!==[]){
                $picked=[$queries[0],$queries[array_key_last($queries)]];
                foreach($picked as $q){
                    $plans[$size][$kind][$variant][]=['query'=>$q['query'],
                        'explain'=>DB::select('EXPLAIN '.$q['query'],$q['bindings']),
                        'analyze'=>DB::select('EXPLAIN ANALYZE '.$q['query'],$q['bindings'])];
                }
            }
        }
        for($repeat=0;$repeat<10;$repeat++){
            $order=$repeat%2===0?$variants:array_reverse($variants,true);
            foreach($order as $variant=>$service){
                if ($size === 100000 && $variant === 'N06-R01') {
                    continue;
                }
                [$metric]=$sample($service);$samples[$variant][]=$metric;
                // Сохраняем завершённые измерения даже при исчерпании
                // общего лабораторного бюджета. Не входит в замер времени.
                $partial = json_encode(['size'=>$size, 'kind'=>$kind, 'variant'=>$variant,
                    'repeat'=>$repeat, 'metric'=>$metric], JSON_THROW_ON_ERROR);
                if (is_dir('/tmp/n06-r02')) {
                    file_put_contents('/tmp/n06-r02/inbox-samples.ndjson', $partial.PHP_EOL, FILE_APPEND);
                }
                fwrite(STDERR, 'N06_R02_INBOX_SAMPLE '.$partial.PHP_EOL);
                if ($size === 100000 && $variant === 'N06-R02') {
                    // Проверяем линейную верхнюю границу работы с индексом,
                    // а не зависящий от runner абсолютный SLA. Допуск 8
                    // проходов нужен для диапазонов, JOIN и чтения событий.
                    $reads = $metric['handler_reads'];
                    if (($reads['Handler_read_prev'] ?? 0) + ($reads['Handler_read_next'] ?? 0) > 8 * $size) {
                        throw new RuntimeException('N06-R02: повторное сканирование истории не устранено.');
                    }
                }
            }
        }
        $metrics=[];
        foreach($samples as $variant=>$values){
            $times=array_column($values,'ms');sort($times,SORT_NUMERIC);$n=count($times);
            $metrics[$variant]=['sample_count'=>$n,
                'median_ms'=>$n === 1 ? null : ($times[intdiv($n-1,2)]+$times[intdiv($n,2)])/2,
                'p95_ms'=>$n === 1 ? null : $times[(int)ceil(.95*$n)-1], 'min_ms'=>min($times),'max_ms'=>max($times),'samples'=>$values];
        }
        $results[$size]=['visible'=>$visible,'unread'=>$expectedUnread,'metrics'=>[$kind=>$metrics],'first_pass'=>$first];
        if(is_dir('/tmp/n06-r02')){
            file_put_contents('/tmp/n06-r02/inbox-partial.json',json_encode(['sizes'=>$results,'plans'=>$plans],JSON_THROW_ON_ERROR));
        }
        fwrite(STDERR,"N06_R02_INBOX_SIZE_DONE $size $kind\n");
        DB::table('notifications')->where('notifiable_type',$actor->getMorphClass())->where('notifiable_id',$actor->id)->delete();
        DB::table('staff_notification_events')->where('event_key','like',$prefix.'%')->delete();
        $actor->delete();
        continue;
    }

    $operations = ['page' => fn () => $inbox->pageFor($actor, 20), 'unread' => fn () => $inbox->unreadCountFor($actor)];
    for ($repeat = 0; $repeat < ($r02 ? 10 : 5); $repeat++) {
        foreach ($operations as $kind => $call) {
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
    $results[$size] = ['visible' => $visible, 'unread' => $expectedUnread, 'metrics' => $cases];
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
    if ($r02 && is_dir('/tmp/n06-r02')) {
        file_put_contents('/tmp/n06-r02/inbox-partial.json', json_encode(['sizes'=>$results,'plans'=>$plans], JSON_THROW_ON_ERROR));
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
