<?php

// Isolated MySQL concurrency acceptance: both independent processes use the real
// service; a barrier proves the waiter reaches the ORDER locking read before
// the holder commits/rolls back. No network or real orders.
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Order\Order;
use App\Services\Integration\OneCOrderStatusUpdater;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Process\Process;

$db = DB::connection();
if (getenv('CI') !== 'true' || ! app()->environment('testing') || $db->getDriverName() !== 'mysql'
    || $db->getDatabaseName() !== 'activity_audit_ci' || $db->getConfig('host') !== '127.0.0.1'
    || $db->getConfig('username') !== 'audit_test' || ! empty($db->getConfig('url'))) {
    throw new RuntimeException('Expected isolated synthetic MySQL activity_audit_ci.');
}
Http::preventStrayRequests(); Queue::fake(); Mail::fake();
config(['services.integration_1c.enabled' => false]);
$check = static function (bool $ok, string $message): void { if (! $ok) throw new RuntimeException($message); };
$await = static function (string $file, ?Process $process = null): void {
    $deadline = hrtime(true) + 10_000_000_000;
    while (! is_file($file)) {
        if (hrtime(true) >= $deadline || ($process && ! $process->isRunning())) throw new RuntimeException('Independent process barrier not reached.');
        usleep(10000); clearstatcache();
    }
};
$service = app(OneCOrderStatusUpdater::class);
if (isset($argv[1])) {
    [, $mode, $stage, $number, $file] = $argv;
    DB::statement('SET SESSION innodb_lock_wait_timeout=10');
    if (in_array($mode, ['commit-holder', 'rollback-holder'], true)) {
        DB::beginTransaction();
        try {
            $result = $service->apply([$number], $stage);
            $check($result['marked_count'] === 1, 'holder did not record exactly one new phase');
            touch($file.'.holder-ready');
            $await($file.'.release');
            $mode === 'commit-holder' ? DB::commit() : DB::rollBack();
            echo json_encode(['holder' => $mode], JSON_THROW_ON_ERROR);
        } finally { if (DB::transactionLevel() > 0) DB::rollBack(); }
        exit(0);
    }
    $check($mode === 'waiter', 'invalid child mode');
    $db->beforeExecuting(static function ($sql) use ($file): void {
        if (str_contains(strtolower($sql), 'for update') && str_contains(strtolower($sql), '`orders`')) {
            touch($file.'.waiter-lock-attempt');
        }
    });
    try {
        $result = $service->apply([$number], $stage);
        echo json_encode(['status' => 200, 'marked' => $result['marked_count']], JSON_THROW_ON_ERROR);
    } catch (HttpExceptionInterface $e) {
        echo json_encode(['status' => $e->getStatusCode()], JSON_THROW_ON_ERROR);
    }
    exit(0);
}

$make = static fn () => Order::factory()->create(['status' => 'assembling', 'cooling_until' => now()->subHours(2), 'payment_method' => 'cash']);
$run = static function (Order $order, string $heldStage, bool $commit, string $waitStage, array $expected) use ($check, $await): void {
    $file = tempnam(sys_get_temp_dir(), 'onec-two-ack-');
    if ($file === false) throw new RuntimeException('Cannot create barrier');
    $holder = new Process([PHP_BINARY, __FILE__, $commit ? 'commit-holder' : 'rollback-holder', $heldStage, $order->number, $file]);
    $waiter = new Process([PHP_BINARY, __FILE__, 'waiter', $waitStage, $order->number, $file]);
    try {
        $holder->setTimeout(25)->start(); $await($file.'.holder-ready', $holder);
        $waiter->setTimeout(25)->start(); $await($file.'.waiter-lock-attempt', $waiter);
        usleep(200000);
        $check($waiter->isRunning(), 'waiter did not block while holder owned order row');
        $check($order->fresh()->payment_exported_to_1c === false, 'uncommitted payment flag visible');
        touch($file.'.release');
        $check($holder->wait() === 0, 'holder failed: '.$holder->getErrorOutput());
        $check($waiter->wait() === 0, 'waiter failed: '.$waiter->getErrorOutput());
        $check(json_decode($waiter->getOutput(), true, 16, JSON_THROW_ON_ERROR) === $expected, 'incorrect serialised second-phase response');
    } finally {
        if ($holder->isRunning()) $holder->stop(1); if ($waiter->isRunning()) $waiter->stop(1);
        foreach (['', '.holder-ready', '.waiter-lock-attempt', '.release'] as $suffix) if(is_file($file.$suffix)) unlink($file.$suffix);
    }
};

$first = $make(); $run($first, 'order', true, 'payment', ['status'=>200, 'marked'=>1]);
$check($first->fresh()->exported_to_1c && $first->fresh()->payment_exported_to_1c, 'both phases not committed');
$second = $make(); $run($second, 'order', false, 'payment', ['status'=>409]);
$check(!$second->fresh()->exported_to_1c && !$second->fresh()->payment_exported_to_1c, 'rollback falsely acknowledged payment');
$third = $make(); $service->apply([$third->number], 'order');
$run($third, 'payment', true, 'payment', ['status'=>200, 'marked'=>0]);
$check($third->fresh()->exported_to_1c && $third->fresh()->payment_exported_to_1c, 'duplicate payment phase lost');
echo 'ONEC_TWO_ACK_MYSQL_RACE_PASS'.PHP_EOL;
