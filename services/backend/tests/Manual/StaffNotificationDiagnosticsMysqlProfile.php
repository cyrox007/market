<?php

use App\Models\User;
use App\Services\StaffNotifications\StaffNotificationDiagnostics;
use App\Services\StaffNotifications\StaffNotifications;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$db = DB::connection();
if (! $app->environment('testing') || $db->getDriverName() !== 'mysql'
    || $db->getDatabaseName() !== 'activity_audit_ci' || $db->getConfig('host') !== '127.0.0.1') {
    throw new RuntimeException('Профиль допускается только на изолированной MySQL CI.');
}
set_exception_handler(static function (Throwable $failure): never {
    fwrite(STDERR, $failure::class.PHP_EOL);
    exit(1);
});

function profileN06(Closure $operation): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $baseline = memory_get_usage();
    if (function_exists('memory_reset_peak_usage')) {
        memory_reset_peak_usage();
    }
    $start = hrtime(true);
    try {
        $result = $operation();
        $queries = DB::getQueryLog();

        return [$result, ['ms' => round((hrtime(true)-$start)/1e6, 2), 'sql' => count($queries),
            'peak_delta_bytes' => max(0, memory_get_peak_usage()-$baseline)], $queries];
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
}

$diagnostics = app(StaffNotificationDiagnostics::class);
Queue::fake();
config(['staff_notifications.mail_enabled' => false, 'staff_notifications.recovery_enabled' => true]);
foreach ([100, 10000, 100000] as $size) {
    $prefix = 'n06-profile-'.Str::uuid().':';
    $now = now();
    try {
        for ($offset = 0; $offset < $size; $offset += 500) {
            $events = $notes = $deliveries = [];
            for ($n = $offset; $n < min($size, $offset+500); $n++) {
                $key = $prefix.$n;
                $events[] = ['event_key'=>$key, 'type'=>'n06.profile', 'payload'=>'{}',
                    'attempts'=>0, 'available_at'=>$now, 'processed_at'=>$now,
                    'created_at'=>$now, 'updated_at'=>$now];
                $id = (string) Str::uuid();
                $notes[$key] = ['id'=>$id, 'type'=>'n06.profile', 'notifiable_type'=>User::class,
                    'notifiable_id'=>0, 'data'=>'{}', 'created_at'=>$now, 'updated_at'=>$now];
                $state = $n % 8;
                $deliveries[] = ['notification_id'=>$id, 'channel'=>'profile', 'attempts'=>$state === 3 ? 5 : 1,
                    'available_at'=>$state === 6 ? $now->copy()->addHour() : $now,
                    'sent_at'=>$state===1 ? $now : null, 'skipped_at'=>$state===2 ? $now : null,
                    'failed_at'=>in_array($state,[0,3],true) ? $now : null,
                    'uncertain_at'=>$state===0 ? $now : null,
                    'lease_until'=>$state===4 ? $now->copy()->addHour() : ($state===5 ? $now->copy()->subHour() : null),
                    'created_at'=>$now, 'updated_at'=>$now];
            }
            DB::table('staff_notification_events')->insert($events);
            foreach (DB::table('staff_notification_events')->whereIn('event_key', array_keys($notes))->pluck('id','event_key') as $key=>$id) {
                $notes[$key]['staff_event_id']=$id;
            }
            DB::table('notifications')->insert(array_values($notes));
            DB::table('staff_notification_deliveries')->insert($deliveries);
        }
        // Тот же прежний запрос d6da0eaa с CASE в WHERE, на тех же
        // строках и размере страницы. Сравнение SQL (без внешних запросов).
        $previousFiltered = static function () {
            $table = 'staff_notification_deliveries';
            $stamp = now()->toDateTimeString();
            $case = "CASE WHEN {$table}.uncertain_at IS NOT NULL THEN 'uncertain' WHEN {$table}.sent_at IS NOT NULL THEN 'sent' WHEN {$table}.skipped_at IS NOT NULL THEN 'skipped' WHEN {$table}.failed_at IS NOT NULL THEN 'failed' WHEN {$table}.lease_until > ? THEN 'active_lease' WHEN {$table}.lease_until IS NOT NULL THEN 'expired_lease' WHEN {$table}.available_at > ? THEN 'deferred' ELSE 'pending' END";
            return \App\Models\StaffNotificationDelivery::query()
                ->join('notifications', 'notifications.id', '=', "$table.notification_id")
                ->join('staff_notification_events as e', 'e.id', '=', 'notifications.staff_event_id')
                ->select(array_map(fn ($column) => "$table.$column", ['id', 'notification_id', 'channel', 'attempts', 'reason_code', 'reason_at', 'created_at', 'available_at', 'sent_at', 'skipped_at', 'failed_at', 'lease_until', 'attempt_started_at', 'uncertain_at']))
                ->addSelect('e.id as event_id', 'e.type')->selectRaw("$case as status", [$stamp, $stamp])
                ->where('e.type', 'n06.profile')->whereRaw("($case) = ?", [$stamp, $stamp, 'failed'])
                ->orderByDesc("$table.id")->paginate(25, page: 1);
        };
        $baselinePage = null;
        foreach ([
            'summary'=>fn()=> $diagnostics->summary(true),
            'events'=>fn()=> $diagnostics->events(['type'=>'n06.profile'],25,1,true),
            'deliveries'=>fn()=> $diagnostics->deliveries(['type'=>'n06.profile'],25,1,true),
            'filtered_case_baseline'=>$previousFiltered,
            'filtered'=>fn()=> $diagnostics->deliveries(['type'=>'n06.profile','status'=>'failed'],25,1,true),
        ] as $name=>$operation) {
            [$result,$metric,$queries] = profileN06($operation);
            if ($name==='events' || $name==='deliveries') {
                if ($result->total() !== $size || $result->count() !== min(25,$size)) {
                    throw new RuntimeException('Неверная выборка профиля.');
                }
            }
            if ($name === 'filtered_case_baseline') {
                $baselinePage = [$result->total(), $result->getCollection()->pluck('id')->map(fn ($id) => (int) $id)->all()];
            }
            if ($name === 'filtered') {
                $currentPage = [$result->total(), $result->getCollection()->pluck('id')->map(fn ($id) => (int) $id)->all()];
                if ($currentPage !== $baselinePage) {
                    throw new RuntimeException('Семантика фильтра состояния изменилась.');
                }
            }
            if ($metric['sql'] > 6) {
                throw new RuntimeException('Избыточное число SQL в диагностике.');
            }
            $plans = [];
            $actual = [];
            foreach ($queries as $query) {
                if (preg_match('/^\s*select\b/i', $query['query'])) {
                    $explain = DB::select('EXPLAIN '.$query['query'], $query['bindings']);
                    $plans[] = array_map(fn ($row)=>array_intersect_key((array)$row,array_flip(['table','type','possible_keys','key','rows','Extra'])), $explain);
                    if (in_array($name, ['deliveries', 'filtered_case_baseline', 'filtered'], true)) {
                        // Фактические iterator rows/loops отдельным EXPLAIN ANALYZE
                        // после замера, без вывода текста SQL и значений.
                        $explainActual = DB::select('EXPLAIN ANALYZE '.$query['query'], $query['bindings']);
                        $tree = implode("\n", array_map(fn ($row) => implode("\n", (array) $row), $explainActual));
                        preg_match_all('/actual time=([0-9.]+)\.\.([0-9.]+) rows=([0-9.]+) loops=([0-9]+)/', $tree, $matches, PREG_SET_ORDER);
                        $actual[] = array_map(fn ($match) => ['time_start_ms'=>(float)$match[1], 'time_end_ms'=>(float)$match[2],
                            'rows_per_loop'=>(float)$match[3], 'loops'=>(int)$match[4]], $matches);
                    }
                }
            }
            echo json_encode(['size'=>$size,'operation'=>$name,'metrics'=>$metric,'explain'=>$plans,'actual_iterator_rows'=>$actual], JSON_THROW_ON_ERROR).PHP_EOL;
        }

        // Настоящий проход recovery по БД, но Queue fake не выполняет
        // задания и не обращается к внешним каналам.
        [$recovery,$metric] = profileN06(fn()=>app(StaffNotifications::class)->recover(100));
        echo json_encode(['size'=>$size,'operation'=>'recover','result'=>$recovery,'metrics'=>$metric],JSON_THROW_ON_ERROR).PHP_EOL;
    } finally {
        DB::table('staff_notification_events')->where('event_key','like',$prefix.'%')->delete();
    }
}
echo "N06_DIAGNOSTICS_PROFILE_PASS\n";
