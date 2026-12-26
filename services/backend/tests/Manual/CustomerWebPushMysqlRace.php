<?php

use App\Models\CustomerPushSubscription;
use App\Models\Order\Order;
use App\Models\User;
use App\Services\CustomerNotifications\CustomerMailSender;
use App\Services\CustomerNotifications\Deliveries;
use App\Services\CustomerNotifications\OrderFacts;
use App\Services\CustomerNotifications\WebPush\PushChannel;
use App\Services\CustomerNotifications\WebPush\PushTransport;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Minishlink\WebPush\VAPID;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';
$app=require __DIR__.'/../../bootstrap/app.php'; $app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $e): never { fwrite(STDERR,'CUSTOMER_WEB_PUSH_MYSQL_RACE_FAIL '.$e::class.' '.$e->getLine().PHP_EOL); exit(1); });
function checkPush(bool $ok,string $label): void { if (!$ok) throw new RuntimeException($label); echo 'PASS '.$label.PHP_EOL; }
checkPush(getenv('CI')==='true' && app()->environment('testing') && DB::connection()->getDriverName()==='mysql'
    && DB::connection()->getDatabaseName()==='activity_audit_ci' && config('database.connections.mysql.host')==='127.0.0.1', 'isolated CI only');
Http::preventStrayRequests(); Queue::fake(); Mail::fake();
function waitPushFiles(array $files): void {
    $deadline=microtime(true)+10;
    do { clearstatcache(); if (count(array_filter($files,'is_file'))===count($files)) return; usleep(10000); } while (microtime(true)<$deadline);
    throw new RuntimeException('Barrier timeout');
}
function configPush(array $keys): void {
    config(['customer_notifications.web_push.enabled'=>true,'customer_notifications.web_push.subject'=>'mailto:push@example.test',
        'customer_notifications.web_push.public_key'=>$keys['publicKey'],'customer_notifications.web_push.private_key'=>$keys['privateKey']]);
}
if (($argv[1]??null)==='worker') {
    [,,$id,$barrier,$index]=$argv;
    configPush(['publicKey'=>getenv('SYNTHETIC_PUSH_PUBLIC'),'privateKey'=>getenv('SYNTHETIC_PUSH_PRIVATE')]);
    app()->instance(PushTransport::class,new class($barrier) implements PushTransport {
        public function __construct(private readonly string $barrier) {}
        public function send(array $payload): string { file_put_contents($this->barrier.'.calls',"call\n",FILE_APPEND|LOCK_EX); usleep(100000); return 'sent'; }
    });
    touch($barrier.'.'.$index.'.ready'); waitPushFiles([$barrier.'.go']);
    app(Deliveries::class)->process((int)$id,app(CustomerMailSender::class)); Mail::assertNothingSent(); exit(0);
}
$keys=VAPID::createVapidKeys(); configPush($keys);
$user=User::factory()->create();
$channel=app(PushChannel::class);
function fixturePush(string $suffix): array { return ['endpoint'=>'https://fcm.googleapis.com/fcm/send/synthetic-'.$suffix,
    'keys'=>['p256dh'=>VAPID::createVapidKeys()['publicKey'],'auth'=>rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=')]]; }
$device=$channel->subscribe($user->id,null,fixturePush('one'));
$second=$channel->subscribe($user->id,null,fixturePush('two'));
$order=Order::factory()->create(['user_id'=>$user->id]);
$event=DB::transaction(function () use ($order) {
    $e=app(OrderFacts::class)->created($order); app(Deliveries::class)->registerMail($e,$order); return $e;
});
DB::transaction(fn()=>app(OrderFacts::class)->created($order));
checkPush($event->deliveries()->where('channel','web_push')->count()===2 && $event->deliveries()->where('channel','mail')->count()===1,'two distinct devices + one legacy mail; replay dedup');
$delivery=$event->deliveries()->where('channel','web_push')->orderBy('id')->firstOrFail();
$barrier=tempnam(sys_get_temp_dir(),'customer-push-race-'); $workers=[];
try {
    foreach ([0,1] as $i) {
        $p=new Process([PHP_BINARY,__FILE__,'worker',(string)$delivery->id,$barrier,(string)$i],null,
            ['SYNTHETIC_PUSH_PUBLIC'=>$keys['publicKey'],'SYNTHETIC_PUSH_PRIVATE'=>$keys['privateKey']]);
        $p->setTimeout(25)->start(); $workers[]=$p;
    }
    waitPushFiles([$barrier.'.0.ready',$barrier.'.1.ready']); touch($barrier.'.go');
    foreach ($workers as $p) { $p->wait(); if (!$p->isSuccessful()) throw new RuntimeException('Synthetic worker failed'); }
    checkPush(is_file($barrier.'.calls') && file_get_contents($barrier.'.calls')==="call\n",'two workers exactly one fake Web Push send');
    checkPush($delivery->fresh()->state==='sent' && (int)$delivery->fresh()->attempts===1,'one terminal lease');
    checkPush($event->deliveries()->where('channel','mail')->sole()->state==='pending','independent legacy mail untouched');
} finally { foreach ($workers as $p) { if ($p->isRunning()) $p->stop(); } foreach (glob($barrier.'*') as $file) unlink($file); }
$pending=$event->deliveries()->where('channel','web_push')->where('state','pending')->sole();
$channel->revokeDevice($device); $channel->revokeDevice($second);
$channel->subscribe($user->id,$device,fixturePush('new'));
app()->instance(PushTransport::class,new class implements PushTransport { public function send(array $payload): string { throw new RuntimeException('Unexpected transport'); } });
app(Deliveries::class)->process($pending->id,app(CustomerMailSender::class));
checkPush($pending->fresh()->state==='skipped','stale generation skipped even after re-opt-in');
$channel->revokeDevice($device); checkPush(CustomerPushSubscription::where('user_id',$user->id)->count()===0,'device credentials removed');
echo 'CUSTOMER_WEB_PUSH_MYSQL_RACE_PASS'.PHP_EOL;
