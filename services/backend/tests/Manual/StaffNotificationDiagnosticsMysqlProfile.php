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
        foreach ([
            'summary'=>fn()=> $diagnostics->summary(true),
            'events'=>fn()=> $diagnostics->events(['type'=>'n06.profile'],25,1,true),
            'deliveries'=>fn()=> $diagnostics->deliveries(['type'=>'n06.profile'],25,1,true),
            'filtered'=>fn()=> $diagnostics->deliveries(['type'=>'n06.profile','status'=>'failed'],25,1,true),
        ] as $name=>$operation) {
            [$result,$metric,$queries] = profileN06($operation);
            if ($name==='events' || $name==='deliveries') {
                if ($result->total() !== $size || $result->count() !== min(25,$size)) {
                    throw new RuntimeException('Неверная выборка профиля.');
                }
            }
            if ($metric['sql'] > 6) {
                throw new RuntimeException('Избыточное число SQL в диагностике.');
            }
            $plans = [];
            foreach ($queries as $query) {
                if (preg_match('/^\s*select\b/i', $query['query'])) {
                    $explain = DB::select('EXPLAIN '.$query['query'], $query['bindings']);
                    $plans[] = array_map(fn ($row)=>array_intersect_key((array)$row,array_flip(['table','type','possible_keys','key','rows','Extra'])), $explain);
                }
            }
            echo json_encode(['size'=>$size,'operation'=>$name,'metrics'=>$metric,'explain'=>$plans], JSON_THROW_ON_ERROR).PHP_EOL;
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
