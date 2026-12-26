<?php

use App\Models\CustomerNotificationEvent;
use App\Models\Order\Order;
use App\Models\Payment\PaymentMethod;
use App\Models\Payment\PaymentRefund;
use App\Models\User;
use App\Services\CustomerNotifications\ConfirmedRefund;
use App\Services\Order\ManualOrderPayment;
use App\Services\Order\OperatorOrder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $e): never { fwrite(STDERR, 'EXTENDED_CUSTOMER_FACTS_RACE_FAIL '.$e::class.' '.$e->getLine().PHP_EOL); exit(1); });
if (! app()->environment('testing') || DB::connection()->getDriverName() !== 'mysql'
    || DB::connection()->getDatabaseName() !== 'activity_audit_ci' || (string) config('database.connections.mysql.host') !== '127.0.0.1') { throw new RuntimeException('Требуется изолированная локальная MySQL CI.'); }
Http::preventStrayRequests(); Queue::fake();
config(['customer_notifications.mail.extended' => true, 'mail.default' => 'array']);
function check(bool $ok, string $test): void { if (! $ok) throw new RuntimeException($test); echo 'PASS '.$test.PHP_EOL; }
function awaitFiles(array $files): void {
    $deadline = microtime(true) + 10;
    do { clearstatcache(); if (count(array_filter($files, 'is_file')) === count($files)) return; usleep(10000); } while (microtime(true) < $deadline);
    throw new RuntimeException('Барьер не открыт.');
}
if (isset($argv[1])) {
    [, $phase, $orderId, $subject, $barrier, $index] = $argv;
    touch($barrier.'.'.$index.'.ready'); awaitFiles([$barrier.'.go']);
    if ($phase === 'payment') {
        try { app(ManualOrderPayment::class)->record((int)$orderId, (int)$subject, true); echo 'verified'; }
        catch (ValidationException) { echo 'already'; }
    } elseif ($phase === 'refund') {
        app(ConfirmedRefund::class)->persist(Order::findOrFail((int)$orderId), PaymentRefund::findOrFail((int)$subject)); echo 'verified';
    } else {
        Auth::setUser(User::findOrFail((int)$subject));
        app(OperatorOrder::class)->reviewCancellation((int)$orderId, ['status' => 'resolved', 'resolution' => 'Тестовое решение']); echo 'verified';
    }
    exit(0);
}
function race(string $phase, int $orderId, array $subjects): array {
    $barrier = tempnam(sys_get_temp_dir(), 'extended-facts-'); $workers = [];
    try {
        foreach ($subjects as $i => $subject) { $p = new Process([PHP_BINARY, __FILE__, $phase, (string)$orderId, (string)$subject, $barrier, (string)$i]); $p->setTimeout(20)->start(); $workers[] = $p; }
        awaitFiles([$barrier.'.0.ready', $barrier.'.1.ready']); touch($barrier.'.go');
        $out = []; foreach ($workers as $p) { $p->wait(); if (!$p->isSuccessful()) throw new RuntimeException('worker failed '.$p->getErrorOutput()); $out[] = $p->getOutput(); }
        return $out;
    } finally { foreach ($workers as $p) { if ($p->isRunning()) $p->stop(); } foreach (glob($barrier.'*') as $file) unlink($file); }
}
function oneFact(Order $order, string $type): bool {
    $events = CustomerNotificationEvent::where('order_id', $order->id)->where('type', $type)->get();
    return $events->count() === 1 && $events->sole()->deliveries()->count() === 1;
}
$method = PaymentMethod::create(['code'=>'cash-ext-race','name'=>'Тестовая оплата','gateway'=>'manual']);
$order = Order::factory()->create(['payment_method'=>$method->code, 'status'=>'manager_processing','total'=>1000,'contact_email'=>'facts@example.test']);
$payment = $order->payments()->create(['payment_method_id'=>$method->id,'currency'=>'RUB','amount'=>1000,'amount_paid'=>0,'status'=>'pending']);
$out = race('payment', $order->id, [$payment->id,$payment->id]); sort($out);
check($out === ['already','verified'] && oneFact($order,'order.paid') && (float)$payment->fresh()->amount_paid === 1000.0, 'two payment writers one committed fact');
$refund = PaymentRefund::create(['payment_id'=>$payment->id,'refund_id'=>'EXT-CI-REFUND','amount'=>400,'status'=>'in_progress','gateway'=>'manual']);
$out = race('refund',$order->id,[$refund->id,$refund->id]);
check($out === ['verified','verified'] && $refund->fresh()->isCompleted() && oneFact($order,'order.refund_confirmed'), 'two confirmed refund writers one fact');
$request = $order->cancellationRequest()->create(['reason'=>'Тестовая заявка','status'=>'new']);
$managers = [];
foreach ([0,1] as $i) { $manager = User::factory()->create(); $manager->assignRole(Role::findOrCreate('super_admin','web')); $managers[] = $manager->id; }
$out = race('review',$order->id,$managers);
check($out === ['verified','verified'] && $request->fresh()->status === 'resolved' && oneFact($order,'order.cancellation_reviewed'), 'two cancellation reviewers one fact');
check($order->fresh()->status === 'manager_processing','business order status unchanged');
echo 'EXTENDED_CUSTOMER_FACTS_MYSQL_RACE_PASS'.PHP_EOL;
