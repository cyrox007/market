<?php

use App\Jobs\DeliverStaffNotification;
use App\Models\User;
use App\Services\StaffNotifications\StaffNotifications;
use App\Services\StaffNotifications\StaffNotificationRecoveryStatus;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Redis\Events\CommandExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';

$variants = json_decode((string) getenv('N06_BENCH_VARIANTS'), true, flags: JSON_THROW_ON_ERROR);
$child = ($argv[1] ?? '') === '--measure';
if ($child) {
    [, , $variant, $size, $mode, $pending, $temperature, $sample, $entry] = $argv;
    // Каждый процесс использует именно исходники SHA, а не переименованные копии классов.
    foreach (['StaffNotifications.php', 'RecoverStaffNotifications.php', 'StaffNotificationRecoveryStatus.php'] as $name) {
        if ($variants[$variant] !== '') {
            require $variants[$variant].'/'.$name;
        }
    }
}
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$db = DB::connection();
if (getenv('N06_RECOVERY_BENCH') !== '1' || !$app->environment('testing')
    || $db->getDriverName() !== 'mysql' || $db->getDatabaseName() !== 'activity_audit_ci'
    || $db->getConfig('host') !== '127.0.0.1') {
    throw new RuntimeException('N06-R02: требуется изолированный MySQL CI.');
}
set_exception_handler(static function (Throwable $failure): never {
    fwrite(STDERR, 'N06_R02 '.get_class($failure).' at '.basename($failure->getFile()).':'.$failure->getLine().PHP_EOL);
    exit(1);
});

function benchInsert(string $prefix, int $events, int $perEvent, bool $due, bool $legacy = false): void
{
    $stamp = now()->subMinute();
    for ($offset=0; $offset<$events; $offset+=250) {
        $es = $notes = $deliveries = [];
        for ($n=$offset; $n<min($events,$offset+250); $n++) {
            $es[] = ['event_key'=>$prefix.$n, 'type'=>'n06.bench', 'payload'=>'{}',
                'attempts'=>0,'available_at'=>$stamp,'processed_at'=>$stamp,'created_at'=>$stamp,'updated_at'=>$stamp];
        }
        DB::table('staff_notification_events')->insert($es);
        $ids=DB::table('staff_notification_events')->whereIn('event_key',array_column($es,'event_key'))->pluck('id','event_key');
        foreach($ids as $key=>$eventId) {
            $state = ((int)substr($key, strlen($prefix))) % 8;
            for($recipient=0;$recipient<$perEvent;$recipient++) {
                $id=(string)Str::uuid();
                $notes[]=['id'=>$id,'type'=>'n06.bench','staff_event_id'=>$eventId,'notifiable_type'=>User::class,
                    'notifiable_id'=>$recipient,'data'=>'{}','created_at'=>$stamp,'updated_at'=>$stamp];
                $deliveries[]=['notification_id'=>$id,'channel'=>'profile','attempts'=>0,
                    'available_at'=>$legacy&&$state===6?$stamp->copy()->addHour():$stamp,
                    'sent_at'=>$legacy?($state===1?$stamp:null):($due?null:$stamp),
                    'skipped_at'=>$legacy&&$state===2?$stamp:null,
                    'failed_at'=>$legacy&&in_array($state,[0,3],true)?$stamp:null,
                    'uncertain_at'=>$legacy&&$state===0?$stamp:null,
                    'lease_until'=>$legacy?($state===4?$stamp->copy()->addHour():($state===5?$stamp->copy()->subHour():null)):null,
                    'created_at'=>$stamp,'updated_at'=>$stamp];
                if($legacy) $deliveries[count($deliveries)-1]['attempts']=$state===3?5:1;
            }
        }
        DB::table('notifications')->insert($notes);
        DB::table('staff_notification_deliveries')->insert($deliveries);
    }
}

function benchHandler(): int
{
    $rows=DB::select("SHOW SESSION STATUS WHERE Variable_name IN ('Handler_read_first','Handler_read_key','Handler_read_last','Handler_read_next','Handler_read_prev','Handler_read_rnd','Handler_read_rnd_next')");
    return array_sum(array_map(static fn($v)=>(int)$v->Value,$rows));
}
function benchLockWait(): ?int
{
    // Глобальные счётчики допустимы только на выделенном MySQL-стенде.
    // Воркеры работают после замера; это суммарное, не покомандное ожидание блокировок.
    $row=DB::selectOne("SHOW GLOBAL STATUS LIKE 'Innodb_row_lock_time'");
    return isset($row->Value)?(int)$row->Value:null;
}
function benchStage(string $sql): string
{
    $q=strtolower($sql);
    return match(true) {
        str_contains($q,'cache_locks') && str_starts_with(ltrim($q),'delete') && str_contains($q,'expiration')=>'unique_expiry_prune',
        str_contains($q,'cache_locks')=>'uniqueness_db',
        preg_match('/\bjobs\b/',$q)===1=>'queue_database',
        preg_match('/\bcache\b/',$q)===1=>'snapshot_cache',
        str_contains($q,'staff_notification_events')=>'event_query_or_processing',
        str_contains($q,'staff_notification_deliveries')=>str_contains($q,'for update')?'delivery_locked_read':'delivery_query_or_update',
        default=>'other_sql',
    };
}

if ($child) {
    // Физический индекс одинаков для A/B; старые версии не могут выбрать
    // invisible index, новый кандидат использует его для штатного prune.
    if (isset($variants['N06-R02']) && DB::selectOne("SHOW INDEX FROM cache_locks WHERE Key_name = 'cache_locks_expiration_idx'")) {
        DB::statement("SET SESSION optimizer_switch='use_invisible_indexes=".($variant==='N06-R02'?'on':'off')."'");
    }
    $pending=(int)$pending;
    $legacy=$entry==='legacy_service100'; $limit=$entry==='cli'?500:100;
    $expected=min($pending,$limit);
    $prefix='n06-r02-trial-'.Str::uuid().':';
    $queue='n06-r02-'.Str::uuid();
    $driver=$mode==='fake'?'database':$mode;
    config(['staff_notifications.recovery_enabled'=>true,'staff_notifications.mail_enabled'=>false,
        'queue.default'=>$driver,'queue.connections.database.queue'=>$queue,'queue.connections.redis.queue'=>$queue,
        'database.redis.default.host'=>'127.0.0.1','database.redis.default.port'=>6379,
        'mail.default'=>'array','staff_notifications.mailer'=>'array','cache.default'=>'database']);
    try {
        if(!$legacy)benchInsert($prefix,$pending,1,true);
        // Нет реального получателя, канала и транспорта. Штатный worker
        // пропустит тестовую доставку; измеряем recovery, не скорость SMTP.
        if ($mode==='fake') Queue::fake();
        $redisCalls=0;$redisMs=0.0;
        app('redis')->enableEvents();
        Event::listen(CommandExecuted::class,static function($event)use(&$redisCalls,&$redisMs){
            $redisCalls++;$redisMs+=(float)$event->time;
        });
        if ($temperature==='warm') {
            // Прогрев чтением тех же предикатов; до замера не захватываем
            // доставку, не создаём unique lock и не исполняем задания.
            App\Models\StaffNotificationEvent::query()->whereNull('processed_at')->whereNull('failed_at')
                ->where('available_at','<=',now())->orderBy('id')->limit($limit)->pluck('id');
            App\Models\StaffNotificationDelivery::query()->whereNull('sent_at')->whereNull('skipped_at')->whereNull('failed_at')
                ->where('available_at','<=',now())->where(fn($q)=>$q->whereNull('lease_until')->orWhere('lease_until','<=',now()))
                ->orderBy('id')->limit($limit)->get(['id','channel','attempt_started_at']);
            if ($mode==='redis') app('queue')->connection('redis')->size($queue);
        }
        // Cold — новый PHP-процесс без явного прогрева запросов/очереди,
        // не физически холодный InnoDB (подготовка данных уже читает страницы).
        $readBefore=benchHandler();$lockBefore=benchLockWait();
        $redisCalls=0;$redisMs=0;
        DB::flushQueryLog();DB::enableQueryLog();
        $memory=memory_get_usage();if(function_exists('memory_reset_peak_usage'))memory_reset_peak_usage();
        $start=hrtime(true);
        if($entry!=='cli') {
            $outcome=app(StaffNotifications::class)->recover($limit);
            if(($outcome['deliveries']??null)!==$expected || ($outcome['status']??'completed')!=='completed') throw new RuntimeException('Unexpected service outcome.');
        } else {
            $exit=$app->make(Kernel::class)->call('staff-notifications:recover',['--scheduled'=>true,'--limit'=>$limit]);
            if($exit!==0) throw new RuntimeException('Unexpected CLI exit.');
        }
        $elapsed=(hrtime(true)-$start)/1e6;
        $peak=max(0,memory_get_peak_usage()-$memory);
        $queries=DB::getQueryLog();DB::disableQueryLog();DB::flushQueryLog();
        $redisTotal=$redisCalls;$redisTime=$redisMs;
        $readDelta=benchHandler()-$readBefore;$lockAfter=benchLockWait();
        $stages=[];$sqlMs=0.0;
        foreach($queries as $q) {
            $stage=benchStage($q['query']);if(!isset($stages[$stage]))$stages[$stage]=['count'=>0,'ms'=>0.0];
            $stages[$stage]['count']++;$stages[$stage]['ms']+=(float)$q['time'];$sqlMs+=(float)$q['time'];
        }
        unset($queries);
        if($entry==='cli') {
            $status=app(StaffNotificationRecoveryStatus::class)->latest();
            if(($status['result']??null)!=='completed' || ($status['deliveries']??null)!==$expected) throw new RuntimeException('Unexpected CLI snapshot.');
        }
        $queued=$mode==='fake'?Queue::pushed(DeliverStaffNotification::class)->count():app('queue')->connection($driver)->size($queue);
        if($queued!==$expected)throw new RuntimeException('Unexpected dispatch count.');
        $workerMs=null;
        if($mode!=='fake' && $queued>0) {
            // Штатный Artisan worker обрабатывает очередь только ПОСЛЕ замера.
            $begin=hrtime(true);
            $exit=$app->make(Kernel::class)->call('queue:work',[
                'connection'=>$driver,'--queue'=>$queue,'--stop-when-empty'=>true,
                '--sleep'=>0,'--tries'=>1,'--timeout'=>60,
            ]);
            $workerMs=(hrtime(true)-$begin)/1e6;
            if($exit!==0 || app('queue')->connection($driver)->size($queue)!==0) throw new RuntimeException('Worker did not drain real jobs.');
            $ids=DB::table('staff_notification_events')->where('event_key','like',$prefix.'%')->select('id');
            $count=DB::table('staff_notification_deliveries')->whereIn('notification_id',DB::table('notifications')->whereIn('staff_event_id',$ids)->select('id'))->whereNotNull('skipped_at')->count();
            if($count!==$expected)throw new RuntimeException('Unexpected actual worker completion count.');
        }
        echo json_encode(['kind'=>'sample','version'=>$variant,'size'=>$size,'mode'=>$mode,'temperature'=>$temperature,
            'entry'=>$entry,'sample'=>(int)$sample,'pending'=>$pending,'selected'=>$expected,'remaining'=>$pending-$expected,
            'queued'=>$queued,'actual_broker'=>$mode!=='fake','ms'=>$elapsed,'sql_count'=>array_sum(array_column($stages,'count')),
            'sql_ms'=>$sqlMs,'sql_stages'=>$stages,'handler_read_ops'=>$readDelta,
            'global_innodb_row_lock_wait_ms'=>$lockAfter!==null&&$lockBefore!==null?$lockAfter-$lockBefore:null,
            'redis_commands'=>$redisTotal,'redis_ms'=>$redisTime,'peak_delta_bytes'=>$peak,
            'non_sql_residual_ms'=>$elapsed-$sqlMs-$redisTime,
            'selected_per_sec'=>$elapsed>0?1000*$expected/$elapsed:null,'worker_drain_ms'=>$workerMs],JSON_THROW_ON_ERROR).PHP_EOL;
    }finally{
        DB::table('staff_notification_events')->where('event_key','like',$prefix.'%')->delete();
        // Никакого сброса активного unique lock: только истекшие записи
        // на изолированной тестовой БД. Fake lock живёт штатный TTL.
        DB::table('cache_locks')->where('expiration','<',time())->delete();
    }
    exit;
}

$size=$argv[1]??'';$mode=$argv[2]??'';
[$events,$perEvent]=match($size){'S'=>[100,1],'M'=>[10000,1],'L'=>[100000,1],'XL'=>[100000,5],default=>throw new RuntimeException('Unknown size.')};
if(!in_array($mode,['fake','database','redis'],true)||count($variants)<2)throw new RuntimeException('Unknown mode/versions.');
$prefix='n06-r02-history-'.Str::uuid().':';
$rows=[];
$compareIndex=isset($variants['N06-R02']) && DB::selectOne("SHOW INDEX FROM cache_locks WHERE Key_name = 'cache_locks_expiration_idx'")!==null;
if($compareIndex) DB::statement('ALTER TABLE cache_locks ALTER INDEX cache_locks_expiration_idx INVISIBLE');
try{
    if(DB::table('staff_notification_deliveries')->exists()||DB::table('staff_notification_events')->exists())throw new RuntimeException('Profile database must be freshly migrated.');
    benchInsert($prefix,$events,$perEvent,false);
    echo json_encode(['kind'=>'metadata','history_events'=>$events,'history_deliveries'=>$events*$perEvent,
        'history_plus_candidates'=>true,'php'=>PHP_VERSION,'mysql'=>DB::scalar('SELECT VERSION()'),'versions'=>array_keys($variants),
        'size'=>$size,'mode'=>$mode,'cold_definition'=>'fresh PHP process, no explicit warm-up, not physically cold DB',
        'cache_store'=>'database','index_plan_comparison'=>$compareIndex?'same physical index, invisible for N06/R01 optimizer, visible for R02 optimizer':'original schema','queue_fake_definition'=>'actual unique lock with simulated dispatch; no actual broker',
        'instrumentation'=>'DB query log timings; status Handler_read_* operation counts are not exact rows; global isolated MySQL row lock wait',
    ],JSON_THROW_ON_ERROR).PHP_EOL;
    $measure=static function(string $variant,int $pending,string $temperature,int $sample,string $entry)use($size,$mode):array {
        $process=new Process([PHP_BINARY,__FILE__,'--measure',$variant,$size,$mode,(string)$pending,$temperature,(string)$sample,$entry],null,
            ['CACHE_PREFIX'=>'n06-r02-'.Str::uuid().':']);
        $process->setTimeout(120);
        $process->mustRun();
        return json_decode(trim($process->getOutput()),true,flags:JSON_THROW_ON_ERROR);
    };
    $pendingSet = match (getenv('N06_BENCH_PENDING') ?: 'all') {
        'small' => [0,1,10,100], 'large' => [500,550], 'all' => [0,1,10,100,500,550],
        default => throw new RuntimeException('Неизвестная группа кандидатов.'),
    };
    foreach($pendingSet as $pending) {
        foreach(['cold','warm'] as $temperature) {
            $entries=['cli'];
            // Отдельный замер сервиса как в N06 без CLI и snapshot;
            // это позволяет отделить накладные расходы команды.
            if($mode==='fake'&&$pending===100&&$temperature==='warm') $entries[]='service';
            foreach($entries as $entry) {
                $n=$mode==='fake'&&$pending===100&&$temperature==='warm'?30:10;
                // Предварительный независимый замер каждой версии не входит в статистику.
                foreach(array_keys($variants)as $variant)$measure($variant,$pending,$temperature,-1,$entry);
                for($i=0;$i<$n;$i++) {
                    $order=array_keys($variants);
                    // Циклический порядок балансирует три версии, AB/BA для двух.
                    $shift=$i%count($order);$order=array_merge(array_slice($order,$shift),array_slice($order,0,$shift));
                    foreach($order as $variant) {
                        $result=$measure($variant,$pending,$temperature,$i,$entry);
                        echo json_encode($result,JSON_THROW_ON_ERROR).PHP_EOL;
                        $rows[$pending.':'.$temperature.':'.$entry.':'.$variant][]=$result;
                    }
                }
            }
        }
    }
    // Исходный профиль N06 с восемью состояниями и recover(100),
    // те же строки и отдельный namespace кеша каждого процесса без сброса lock.
    if($mode==='fake'&&$size!=='XL') {
        DB::table('staff_notification_events')->where('event_key','like',$prefix.'%')->delete();
        benchInsert($prefix,$events,$perEvent,false,true);
        $eligible=intdiv($events,8)*2 + (($events%8)>5?1:0) + (($events%8)>7?1:0);
        $entry='legacy_service100';$temperature='warm';
        foreach(array_keys($variants)as $variant)$measure($variant,$eligible,$temperature,-1,$entry);
        for($i=0;$i<30;$i++){
            $order=array_keys($variants);$shift=$i%count($order);
            foreach(array_merge(array_slice($order,$shift),array_slice($order,0,$shift))as $variant){
                $result=$measure($variant,$eligible,$temperature,$i,$entry);
                echo json_encode($result,JSON_THROW_ON_ERROR).PHP_EOL;
                $rows[$eligible.':'.$temperature.':'.$entry.':'.$variant][]=$result;
            }
        }
    }
    foreach($rows as $scenario=>$samples) {
        $times=array_column($samples,'ms');sort($times,SORT_NUMERIC);$n=count($times);
        $p50=$n%2?$times[intdiv($n,2)]:($times[$n/2-1]+$times[$n/2])/2;
        echo json_encode(['kind'=>'summary','size'=>$size,'mode'=>$mode,'scenario'=>$scenario,'n'=>$n,
            'p50_ms'=>$p50,'p95_ms'=>$times[(int)ceil(.95*$n)-1],'min_ms'=>$times[0],'max_ms'=>$times[$n-1],
            'sql_min'=>min(array_column($samples,'sql_count')),'sql_max'=>max(array_column($samples,'sql_count'))],JSON_THROW_ON_ERROR).PHP_EOL;
    }
    echo "N06_R02_RECOVERY_BENCH_PASS\n";
}finally{
    // Фиксированная история находится в одноразовом MySQL container CI.
    // Каждый trial очищает свои строки; каскадное удаление 500k после
    // всех замеров лишь расходовало бюджет job (container уничтожается).
    if($compareIndex) DB::statement('ALTER TABLE cache_locks ALTER INDEX cache_locks_expiration_idx VISIBLE');
}
