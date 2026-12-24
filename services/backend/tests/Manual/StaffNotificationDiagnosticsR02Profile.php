<?php

use App\Models\StaffNotificationDelivery;
use App\Models\User;
use App\Services\StaffNotifications\StaffNotificationDiagnostics;
use App\Services\StaffNotifications\StaffNotifications;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$db = DB::connection();
if (! $app->environment('testing') || $db->getDriverName() !== 'mysql'
    || $db->getDatabaseName() !== 'activity_audit_ci' || $db->getConfig('host') !== '127.0.0.1') {
    throw new RuntimeException('Профиль допускается только на изолированной MySQL CI.');
}
set_exception_handler(static function (Throwable $failure): never {
    fwrite(STDERR, get_class($failure).': '.$failure->getMessage().PHP_EOL);
    exit(1);
});
$mode = $argv[1] ?? 'diagnose';
if (! in_array($mode, ['diagnose', 'verify', 'seed-only'], true)) {
    throw new RuntimeException('Неизвестный режим.');
}
Carbon::setTestNow('2026-01-15 12:00:00');
config(['staff_notifications.mail_enabled' => false, 'staff_notifications.recovery_enabled' => true]);
$diag = app(StaffNotificationDiagnostics::class);
if (DB::table('staff_notification_events')->count() || DB::table('staff_notification_deliveries')->count() || DB::table('notifications')->count()) {
    throw new RuntimeException('Требуется пустая БД после migrate:fresh.');
}
$variants = ['current' => $diag];
if ($mode === 'verify') {
    require $argv[2];
    require $argv[3];
    $variants = [
        'N06' => new \App\Services\StaffNotifications\StaffNotificationDiagnosticsBaseline,
        'R01' => new \App\Services\StaffNotifications\StaffNotificationDiagnosticsR01,
        'R02' => $diag,
    ];
}
function emit(array $row): void
{
    echo json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).PHP_EOL;
}
function statusCounters(): array
{
    return collect(DB::select("SHOW SESSION STATUS WHERE Variable_name LIKE 'Handler_read%' OR Variable_name IN ('Created_tmp_tables', 'Created_tmp_disk_tables', 'Sort_rows')"))
        ->mapWithKeys(fn ($row) => [$row->Variable_name => (int) $row->Value])->all();
}
function measure(Closure $operation): array
{
    $before = statusCounters();
    DB::flushQueryLog();
    DB::enableQueryLog();
    $memory = memory_get_usage();
    if (function_exists('memory_reset_peak_usage')) {
        memory_reset_peak_usage();
    }
    $start = hrtime(true);
    try {
        $result = $operation();
        $elapsed = (hrtime(true)-$start)/1e6;
        $peak = max(0, memory_get_peak_usage()-$memory);
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
    $after = statusCounters();
    $counts = [];
    foreach ($after as $key => $value) {
        $counts[$key] = $value-($before[$key] ?? 0);
    }
    return [$result, [
        'ms'=>$elapsed, 'sql'=>count($queries), 'sql_ms'=>array_sum(array_column($queries, 'time')),
        'peak_delta_bytes'=>$peak, 'session_counters'=>$counts,
    ], $queries];
}
function plans(array $queries): array
{
    $out = [];
    foreach ($queries as $q) {
        if (! preg_match('/^\s*select\b/i', $q['query'])) {
            continue;
        }
        // Изолированные синтетические данные; полный план сохраняется только в CI.
        $out[] = [
            'query'=>$q['query'],
            'explain'=>DB::select('EXPLAIN '.$q['query'], $q['bindings']),
            'analyze'=>DB::select('EXPLAIN ANALYZE '.$q['query'], $q['bindings']),
        ];
    }
    return $out;
}
function canonical(mixed $value): mixed
{
    if (!is_array($value)) return $value;
    if (!array_is_list($value)) ksort($value);
    foreach ($value as &$item) $item=canonical($item);
    unset($item);
    return $value;
}
function normalized(mixed $value): mixed
{
    if ($value instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator) {
        return canonical(['total'=>$value->total(), 'page'=>$value->currentPage(), 'items'=>$value->items()]);
    }
    $out = $value;
    unset($out['last_recovery']);
    return canonical($out);
}
function metrics(array $samples): array
{
    $times = array_column($samples, 'ms');
    sort($times);
    $p = static fn ($q) => $times[max(0, (int) ceil(count($times)*$q)-1)];
    return ['n'=>count($times),'min'=>$times[0],'max'=>$times[count($times)-1],
        'p50'=>$p(.50),'p95'=>$p(.95),'sql_max'=>max(array_column($samples,'sql')),
        'sql_ms_mean'=>array_sum(array_column($samples,'sql_ms'))/count($samples)];
}
function seedDiagnostics(int $eventsCount, int $deliveriesPerEvent): void
{
    $now = now();
    for ($offset=0; $offset<$eventsCount; $offset+=500) {
        $events = $notes = $deliveries = [];
        for ($n=$offset; $n<min($eventsCount,$offset+500); $n++) {
            $key = 'r02-profile:'.$n;
            $type = $n % 10 === 0 ? 'n06.other' : 'n06.profile';
            $created = $now->copy()->subDays($n % 30);
            $events[] = ['event_key'=>$key,'type'=>$type,'payload'=>'{}','attempts'=>0,'available_at'=>$now,'processed_at'=>$now,'created_at'=>$created,'updated_at'=>$created];
            for ($d=0;$d<$deliveriesPerEvent;$d++) {
                $recipient = intdiv($d,2);
                $id = sprintf('00000000-0000-4000-8000-%012x',$n*3+$recipient+1);
                $notes[$key][$id] = ['id'=>$id,'type'=>$n%13===0?'n06.mismatch':$type,'notifiable_type'=>User::class,
                    'notifiable_id'=>$recipient+1,'data'=>'{}','created_at'=>$created,'updated_at'=>$created];
                $state = ($n+$d)%8;
                $deliveries[] = ['notification_id'=>$id,'channel'=>$d%2===0?'profile':'second','attempts'=>$state===3?5:1,
                    'available_at'=>$state===6?$now->copy()->addHour():$now,'sent_at'=>$state===1?$now:null,
                    'skipped_at'=>$state===2?$now:null,'failed_at'=>in_array($state,[0,3],true)?$now:null,
                    'uncertain_at'=>$state===0?$now:null,'lease_until'=>$state===4?$now->copy()->addHour():($state===5?$now->copy()->subHour():null),
                    'created_at'=>$created,'updated_at'=>$created];
            }
        }
        DB::table('staff_notification_events')->insert($events);
        $flat = [];
        foreach (DB::table('staff_notification_events')->whereIn('event_key',array_keys($notes))->pluck('id','event_key') as $key=>$id) {
            foreach ($notes[$key] as $note) {
                $flat[] = $note + ['staff_event_id'=>$id];
            }
        }
        DB::table('notifications')->insert($flat);
        DB::table('staff_notification_deliveries')->insert($deliveries);
    }
}
function queryProbe(StaffNotificationDiagnostics $diag, array $filters, int $page, bool $quarantine): LengthAwarePaginator
{
    // Только измерительный SQL-прототип. Использует тот же WHERE/select и
    // безопасную сериализацию сервиса; production не изменён.
    $query = (new ReflectionMethod($diag,'deliveryQuery'))->invoke($diag,$filters,$quarantine);
    $count = clone $query;
    if (! isset($filters['type'])) {
        $base = $count->getQuery();
        $base->joins = array_values(array_filter($base->joins, fn ($join) => $join->table !== 'staff_notification_events as e'));
        if (isset($filters['event_id'])) {
            foreach ($base->wheres as &$where) {
                if (($where['column']??null)==='e.id') $where['column']='notifications.staff_event_id';
            }
            unset($where);
        } else {
            $count->whereNotNull('notifications.staff_event_id');
        }
    }
    $total = $count->toBase()->getCountForPagination();
    $pageQuery = $query->orderByDesc('staff_notification_deliveries.id')->forPage($page,25);
    $sql = preg_replace('/^select /i','select straight_join ',$pageQuery->toSql());
    $models = StaffNotificationDelivery::hydrate(array_map(fn ($r)=>(array)$r,DB::select($sql,$pageQuery->getBindings())));
    $safe = new ReflectionMethod($diag,'safeDelivery');
    return new LengthAwarePaginator($models->map(fn ($row) => $safe->invoke($diag,$row)),$total,25,$page);
}
function summaryProbe(StaffNotificationDiagnostics $diag): array
{
    // Та же классификация, один GROUP BY по максимум восьми состояниям.
    $now = now()->toDateTimeString();
    [$ec,$eb]=(new ReflectionMethod($diag,'eventState'))->invoke($diag,$now);
    [$dc,$db]=(new ReflectionMethod($diag,'deliveryState'))->invoke($diag,$now);
    $e=DB::query()->fromSub(DB::table('staff_notification_events')->selectRaw("$ec as diagnostic_state, created_at",$eb),'classified')
        ->selectRaw('diagnostic_state, COUNT(*) as n, MIN(created_at) as oldest')->groupBy('diagnostic_state')->get()->keyBy('diagnostic_state');
    $d=DB::query()->fromSub(DB::table('staff_notification_deliveries')->selectRaw("$dc as diagnostic_state, created_at, sent_at, attempts",$db),'classified')
        ->selectRaw('diagnostic_state, COUNT(*) as n, MIN(created_at) as oldest')
        ->selectRaw('COUNT(CASE WHEN attempts >= ? THEN 1 END) as exhausted',[StaffNotifications::MAX_ATTEMPTS])
        ->selectRaw('COUNT(CASE WHEN sent_at >= ? THEN 1 END) as sent_24h',[now()->subDay()])->groupBy('diagnostic_state')->get()->keyBy('diagnostic_state');
    $age = new ReflectionMethod($diag,'age');
    $out=[];
    foreach (['pending','deferred','processed','failed'] as $s) $out['events_'.$s]=(int)($e->get($s)->n??0);
    $out['oldest_pending_seconds']=$age->invoke($diag,$e->get('pending')->oldest??null);
    foreach (['pending','deferred','active_lease','expired_lease','failed','uncertain','skipped','sent'] as $s) $out['deliveries_'.$s]=(int)($d->get($s)->n??0);
    $out['deliveries_exhausted']=(int)($d->get('failed')->exhausted??0);
    $out['deliveries_sent_24h']=(int)($d->get('sent')->sent_24h??0);
    $out['oldest_delivery_pending_seconds']=$age->invoke($diag,$d->get('pending')->oldest??null);
    $out['last_recovery']=app(\App\Services\StaffNotifications\StaffNotificationRecoveryStatus::class)->latest();
    return $out;
}
function compareScenario(array $ops, string $dataset, string $scenario, int $samples): void
{
    $reference=null;
    $all=[];
    $keys=array_keys($ops);
    // Первый вызов отделён от прогретых измерений. После seed страницы БД могут уже быть в buffer pool, поэтому это не cold disk.
    foreach ($keys as $key) {
        [$result,$metric,$queries]=measure($ops[$key]);
        $actual=normalized($result);
        if ($reference===null) $reference=$actual;
        elseif ($reference!==$actual) throw new RuntimeException("Семантика различается: $dataset $scenario $key");
        emit(['kind'=>'first_after_seed','dataset'=>$dataset,'scenario'=>$scenario,'variant'=>$key,'metrics'=>$metric,'plans'=>plans($queries)]);
    }
    for ($i=0;$i<$samples;$i++) {
        $order=$i%2===0?$keys:array_reverse($keys);
        foreach ($order as $key) {
            [$result,$metric]=measure($ops[$key]);
            if (normalized($result)!==$reference || $metric['sql']>6) {
                throw new RuntimeException("Семантика или SQL-бюджет: $dataset $scenario $key");
            }
            $all[$key][]=$metric;
            emit(['kind'=>'sample','dataset'=>$dataset,'scenario'=>$scenario,'variant'=>$key,'round'=>$i,'metrics'=>$metric]);
        }
    }
    foreach ($all as $key=>$values) emit(['kind'=>'aggregate','dataset'=>$dataset,'scenario'=>$scenario,'variant'=>$key,'metrics'=>metrics($values)]);
}
$datasets=['S'=>[100,1],'M'=>[10000,1],'L'=>[100000,1],'XL'=>[100000,5]];
if ($mode==='seed-only') {
    [$events,$per]=$datasets[$argv[2]??'']??throw new RuntimeException('Неизвестный набор.');
    seedDiagnostics($events,$per);
    emit(['kind'=>'seed','events'=>$events,'deliveries'=>$events*$per]);
    exit(0);
}
$selectedSize=getenv('N06_R02_SIZE');
if ($selectedSize !== false && $selectedSize !== '') {
    if (! isset($datasets[$selectedSize])) throw new RuntimeException('Неизвестный набор.');
    $datasets=[$selectedSize=>$datasets[$selectedSize]];
}
foreach ($datasets as $dataset=>[$events,$per]) {
    try {
        seedDiagnostics($events,$per);
        // Лишняя legacy-запись с NULL staff_event_id не относится к служебным доставкам.
        $legacy='00000000-0000-4000-9000-000000000001';
        DB::table('notifications')->insert(['id'=>$legacy,'type'=>'n06.profile','notifiable_type'=>User::class,'notifiable_id'=>999,'data'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        DB::table('staff_notification_deliveries')->insert(['notification_id'=>$legacy,'channel'=>'profile','available_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
        $targetEvent = (int) DB::table('staff_notification_events')->where('event_key','r02-profile:1')->value('id');
        $targetDelivery=(int) DB::table('staff_notification_deliveries as d')
            ->join('notifications as n','n.id','=','d.notification_id')->where('n.staff_event_id',$targetEvent)->min('d.id');
        $scenarios=[
            'unfiltered'=>[[],1,true],
            'quarantine_hidden'=>[[],1,false],
            'type_dense'=>[['type'=>'n06.profile'],1,true],
            'type_selective'=>[['type'=>'n06.other'],1,true],
            'failed'=>[['status'=>'failed'],1,true],
            'channel'=>[['channel'=>'profile'],1,true],
            'period'=>[['from'=>now()->subDays(3)->toDateString(),'to'=>now()->toDateString()],1,true],
            'combined'=>[['type'=>'n06.other','status'=>'failed','channel'=>'profile'],1,false],
            'combined_nonempty'=>[['type'=>'n06.profile','status'=>'sent','channel'=>'profile'],1,false],
            'event_id'=>[['event_id'=>$targetEvent],1,true],
            'delivery_id'=>[['delivery_id'=>$targetDelivery],1,true],
            'later'=>[[],min(4,max(1,intdiv($events*$per,25))),true],
            'deep'=>[[],min(10000,max(1,intdiv($events*$per,50))),true],
            'empty'=>[['type'=>'n06.missing'],1,true],
        ];
        foreach ($scenarios as $name=>[$filters,$page,$quarantine]) {
            $ops=[];
            foreach ($variants as $key=>$service) $ops[$key]=fn()=> $service->deliveries($filters,25,$page,$quarantine);
            if ($mode==='diagnose') $ops['prototype']=fn()=>queryProbe($diag,$filters,$page,$quarantine);
            compareScenario($ops,$dataset,$name,$dataset==='L'&&in_array($name,['unfiltered','type_dense'],true)?30:10);
        }
        $ops=[];
        foreach ($variants as $key=>$service) $ops[$key]=fn()=> $service->summary(true);
        if ($mode==='diagnose') $ops['prototype']=fn()=>summaryProbe($diag);
        compareScenario($ops,$dataset,'summary',$dataset==='L'?30:10);
        $ops=[];
        foreach ($variants as $key=>$service) $ops[$key]=fn()=> $service->events(['type'=>'n06.profile'],25,1,true);
        compareScenario($ops,$dataset,'events',$dataset==='L'?30:10);
    } finally {
        DB::table('staff_notification_events')->where('event_key','like','r02-profile:%')->delete();
        if (isset($legacy)) DB::table('notifications')->where('id',$legacy)->delete();
    }
}
echo "N06_R02_DIAGNOSTICS_PROFILE_PASS\n";
