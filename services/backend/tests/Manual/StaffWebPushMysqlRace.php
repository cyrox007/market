<?php

use App\Models\Order\Order;
use App\Models\StaffNotificationDelivery;
use App\Models\User;
use App\Services\StaffNotifications\NewOrderEvent;
use App\Services\StaffNotifications\StaffNotifications;
use App\Services\StaffNotifications\StaffNotificationSubscriptions;
use App\Services\StaffNotifications\WebPush\StaffPushDevices;
use App\Services\CustomerNotifications\WebPush\PushTransport;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Minishlink\WebPush\VAPID;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Models\Permission;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';
$app=require __DIR__.'/../../bootstrap/app.php'; $app->make(Kernel::class)->bootstrap();
set_exception_handler(static function(Throwable $e): never { fwrite(STDERR,'STAFF_WEB_PUSH_MYSQL_RACE_FAIL '.$e::class.' '.$e->getLine().PHP_EOL); exit(1); });
function checkStaffPush(bool $ok,string $label): void { if (!$ok) throw new RuntimeException($label); echo 'PASS '.$label.PHP_EOL; }
checkStaffPush(getenv('CI')==='true' && app()->environment('testing') && DB::connection()->getDriverName()==='mysql' &&
    DB::connection()->getDatabaseName()==='activity_audit_ci' && config('database.connections.mysql.host')==='127.0.0.1','isolated CI only');
Http::preventStrayRequests(); Queue::fake();
function waitStaffPush(array $files): void {
    $deadline=microtime(true)+10;
    do { clearstatcache(); if(count(array_filter($files,'is_file'))===count($files)) return; usleep(10000); } while(microtime(true)<$deadline);
    throw new RuntimeException('Barrier timeout');
}
function configStaffPush(array $keys): void {
    config(['app.url'=>'https://market.example.test','staff_notifications.mail_enabled'=>false,'staff_notifications.web_push.enabled'=>true,
        'staff_notifications.web_push.activation_id'=>'123e4567-e89b-42d3-a456-426614174001','staff_notifications.web_push.subject'=>'mailto:push@example.test',
        'staff_notifications.web_push.public_key'=>$keys['publicKey'],'staff_notifications.web_push.private_key'=>$keys['privateKey']]);
}
if (($argv[1]??null)==='worker') {
    [,,$id,$barrier,$index]=$argv;
    configStaffPush(['publicKey'=>getenv('SYNTHETIC_STAFF_PUSH_PUBLIC'),'privateKey'=>getenv('SYNTHETIC_STAFF_PUSH_PRIVATE')]);
    app()->instance(PushTransport::class,new class($barrier) implements PushTransport {
        public function __construct(private string $barrier) {}
        public function send(array $payload): string { file_put_contents($this->barrier.'.calls',"call\n",FILE_APPEND|LOCK_EX); usleep(100000); return 'sent'; }
    });
    touch($barrier.'.'.$index.'.ready'); waitStaffPush([$barrier.'.go']);
    app(StaffNotifications::class)->processDelivery((int)$id);
    exit(0);
}
$keys=VAPID::createVapidKeys(); configStaffPush($keys);
Role::findOrCreate('editor','web');
foreach (['view orders','update orders'] as $permission) Permission::findOrCreate($permission,'web');
$user=User::factory()->create(['email_order_notifications'=>false])->assignRole('editor')->givePermissionTo(['view orders','update orders']);
$devices=app(StaffPushDevices::class);
function deviceStaffPush(User $user, StaffPushDevices $devices,string $suffix): string {
    return $devices->subscribe($user->id,null,['endpoint'=>'https://fcm.googleapis.com/fcm/send/synthetic-staff-'.$suffix,
        'keys'=>['p256dh'=>VAPID::createVapidKeys()['publicKey'],'auth'=>rtrim(strtr(base64_encode(random_bytes(16)),'+/','-_'),'=')]],'fixture',
        StaffPushDevices::scope($user->id,'fixture',(int)$user->fresh()->staff_push_consent_revision));
}
$first=deviceStaffPush($user,$devices,'one'); $second=deviceStaffPush($user,$devices,'two');
app(StaffNotificationSubscriptions::class)->setChannelEnabled($user,NewOrderEvent::CODE,'web_push',true,false);
usleep(10000);
$order=Order::factory()->create();
$service=app(StaffNotifications::class);
$event=$service->register(NewOrderEvent::CODE,(string)$order->id,['order_id'=>$order->id]);
$service->processEvent($event->id); $service->processEvent($event->id);
$notification=$user->notifications()->where('staff_event_id',$event->id)->sole();
$deliveries=StaffNotificationDelivery::where('notification_id',$notification->id)->where('channel','web_push');
checkStaffPush($deliveries->count()===2,'two device leases, single staff notification, replay dedup');
$key=StaffPushDevices::recipientKey($devices->active($user->id,$first));
$delivery=(clone $deliveries)->where('recipient_key',$key)->sole();
$barrier=tempnam(sys_get_temp_dir(),'staff-push-race-'); $workers=[];
try {
    foreach([0,1] as $i) {
        $p=new Process([PHP_BINARY,__FILE__,'worker',(string)$delivery->id,$barrier,(string)$i],null,
            ['SYNTHETIC_STAFF_PUSH_PUBLIC'=>$keys['publicKey'],'SYNTHETIC_STAFF_PUSH_PRIVATE'=>$keys['privateKey']]);
        $p->setTimeout(25)->start(); $workers[]=$p;
    }
    waitStaffPush([$barrier.'.0.ready',$barrier.'.1.ready']); touch($barrier.'.go');
    foreach($workers as $p) { $p->wait(); if(!$p->isSuccessful()) throw new RuntimeException('Synthetic worker failed'); }
    checkStaffPush(is_file($barrier.'.calls') && file_get_contents($barrier.'.calls')==="call\n",'two workers exactly one fake staff Web Push send');
    checkStaffPush($delivery->fresh()->sent_at!==null && (int)$delivery->fresh()->attempts===1,'one terminal lease');
} finally { foreach($workers as $p) if($p->isRunning()) $p->stop(); foreach(glob($barrier.'*') as $file) unlink($file); }
$pending=(clone $deliveries)->whereNull('sent_at')->sole();
$devices->revokeDevice($second); deviceStaffPush($user,$devices,'new');
app()->instance(PushTransport::class,new class implements PushTransport { public function send(array $payload): string { throw new RuntimeException('Unexpected transport'); } });
$service->processDelivery($pending->id);
checkStaffPush($pending->fresh()->skipped_at!==null && $pending->fresh()->attempt_started_at===null,'stale generation skipped even after re-opt-in');
echo 'STAFF_WEB_PUSH_MYSQL_RACE_PASS'.PHP_EOL;
