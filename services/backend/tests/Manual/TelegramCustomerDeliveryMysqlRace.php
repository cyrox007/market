<?php

use App\Models\CustomerNotificationDelivery;
use App\Models\CustomerNotificationEvent;
use App\Models\Order\Order;
use App\Models\Order\OrderStatus;
use App\Models\TelegramDialogue;
use App\Services\CustomerNotifications\CustomerMailSender;
use App\Services\CustomerNotifications\Deliveries;
use App\Services\CustomerNotifications\OrderFacts;
use App\Services\Telegram\TelegramOrderChannel;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';
$app=require __DIR__.'/../../bootstrap/app.php'; $app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $e): never { fwrite(STDERR,'TELEGRAM_CUSTOMER_DELIVERY_RACE_FAIL '.$e::class.' '.$e->getLine().PHP_EOL); exit(1); });
if (!app()->environment('testing') || DB::connection()->getDriverName()!=='mysql' || DB::connection()->getDatabaseName()!=='activity_audit_ci'
    || (string)config('database.connections.mysql.host')!=='127.0.0.1') { throw new RuntimeException('Isolated MySQL CI only.'); }
Http::preventStrayRequests(); Queue::fake(); Mail::fake();
config(['telegram.enabled'=>true,'customer_notifications.telegram_enabled'=>true,'customer_notifications.mail.status'=>true,
    'telegram.bots.test'=>['id'=>999125,'token'=>'999125:synthetic_token_not_real_abcdefghijklmnop','secret'=>'synthetic_webhook_secret_never_real_xyz'], 'telegram.bots.production'=>['id'=>null,'token'=>null,'secret'=>null]]);
function check(bool $ok,string $label): void { if (!$ok) throw new RuntimeException($label); echo 'PASS '.$label.PHP_EOL; }
function awaitFiles(array $files): void {
    $deadline=microtime(true)+10;
    do { clearstatcache(); if (count(array_filter($files,'is_file'))===count($files)) return; usleep(10000); } while (microtime(true)<$deadline);
    throw new RuntimeException('Barrier timeout.');
}
if (isset($argv[1])) {
    [, $id,$barrier,$index,$clock]=$argv;
    Carbon::setTestNow(Carbon::parse($clock));
    Http::fake(['https://api.telegram.org/*'=>function () use ($barrier) { file_put_contents($barrier.'.calls',"call\n",FILE_APPEND|LOCK_EX); usleep(100000); return Http::response(['ok'=>true,'result'=>['message_id'=>1]]); }]);
    touch($barrier.'.'.$index.'.ready'); awaitFiles([$barrier.'.go']);
    app(Deliveries::class)->process((int)$id,app(CustomerMailSender::class)); Mail::assertNothingSent(); exit(0);
}
// Deliberately use the isolated ordinary order created by TelegramCheckoutMysqlRace in the previous CI step.
$order=Order::query()->where('source','telegram')->sole(); $dialogue=TelegramDialogue::where('bot_id',999125)->where('chat_id',100125)->sole();
$channel=app(TelegramOrderChannel::class);
check(DB::table('telegram_order_bindings')->where('order_id',$order->id)->count()===1,'actual checkout wrote one ownership edge');
Carbon::setTestNow($order->cooling_until->copy()->addSecond());
check(DB::transaction(fn()=>$channel->optIn($dialogue)),'explicit synthetic consent');
$order->changeStatus(OrderStatus::ASSEMBLING);
$event=CustomerNotificationEvent::where('order_id',$order->id)->where('type','order.preparing')->sole();
$transition=$order->statusHistory()->where('status','assembling')->sole();
DB::transaction(fn()=>app(OrderFacts::class)->transition($order,$transition->id,'manager_processing'));
$delivery=$event->deliveries()->where('channel','telegram')->sole();
check($event->deliveries()->where('channel','mail')->count()===1,'shared event has one optional telegram and one independent mail delivery');
$barrier=tempnam(sys_get_temp_dir(),'telegram-customer-race-'); $workers=[];
try {
    foreach ([0,1] as $i) { $p=new Process([PHP_BINARY,__FILE__,(string)$delivery->id,$barrier,(string)$i,now()->toISOString()]); $p->setTimeout(25)->start(); $workers[]=$p; }
    awaitFiles([$barrier.'.0.ready',$barrier.'.1.ready']); touch($barrier.'.go');
    foreach ($workers as $p) { $p->wait(); if (!$p->isSuccessful()) throw new RuntimeException('Synthetic worker failed.'); }
    check(is_file($barrier.'.calls') && file_get_contents($barrier.'.calls')==="call\n",'two workers exactly one fake Bot API request');
    check($delivery->fresh()->state==='sent' && (int)$delivery->fresh()->attempts===1,'one shared terminal lease');
    check($event->deliveries()->where('channel','mail')->sole()->state==='pending','mail delivery not acquired or changed');
} finally { foreach ($workers as $p) { if ($p->isRunning()) $p->stop(); } foreach (glob($barrier.'*') as $file) unlink($file); }
$order->changeStatus(OrderStatus::ASSEMBLED);
$stale=CustomerNotificationDelivery::where('channel','telegram')->where('id','!=',$delivery->id)->sole();
DB::transaction(fn()=>$channel->optOut($dialogue)); DB::transaction(fn()=>$channel->optIn($dialogue));
Http::fake(['https://api.telegram.org/*'=>Http::response(['ok'=>true,'result'=>['message_id'=>2]])]);
app(Deliveries::class)->process($stale->id,app(CustomerMailSender::class));
Http::assertNothingSent(); Mail::assertNothingSent();
check($stale->fresh()->state==='skipped','stale generation skipped even after re-opt-in');
echo 'TELEGRAM_CUSTOMER_DELIVERY_MYSQL_RACE_PASS'.PHP_EOL;
