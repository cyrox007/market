<?php

use App\Models\TelegramCallback;
use App\Models\TelegramDialogue;
use App\Models\TelegramReply;
use App\Models\TelegramUpdate;
use App\Services\Telegram\BotProfile;
use App\Services\Telegram\DialogueProcessor;
use App\Services\Telegram\IncomingUpdate;
use App\Services\Telegram\ReplyDelivery;
use App\Services\Telegram\TelegramTransport;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $e): never { fwrite(STDERR, 'TELEGRAM_ADAPTER_RACE_FAIL '.$e::class.' '.$e->getLine().PHP_EOL); exit(1); });
if (! app()->environment('testing') || DB::connection()->getDriverName() !== 'mysql'
    || DB::connection()->getDatabaseName() !== 'activity_audit_ci' || (string) config('database.connections.mysql.host') !== '127.0.0.1') { throw new RuntimeException('Isolated MySQL CI only.'); }
Http::preventStrayRequests(); Queue::fake();
config(['telegram.enabled' => true, 'telegram.bots.test' => [
    'id' => 999123, 'token' => '999123:synthetic_token_not_real_abcdefghijklmnop', 'secret' => 'synthetic_webhook_secret_never_real_xyz',
], 'telegram.bots.production' => ['id' => null, 'token' => null, 'secret' => null]]);
function check(bool $ok, string $test): void { if (!$ok) throw new RuntimeException($test); echo 'PASS '.$test.PHP_EOL; }
function awaitFiles(array $files): void {
    $deadline = microtime(true) + 10;
    do { clearstatcache(); if (count(array_filter($files, 'is_file')) === count($files)) return; usleep(10000); } while (microtime(true) < $deadline);
    throw new RuntimeException('Barrier timeout.');
}
if (isset($argv[1])) {
    [, $phase, $subject, $barrier, $index] = $argv;
    if ($phase === 'callback') {
        $token = file_get_contents($barrier.'.token');
    }
    touch($barrier.'.'.$index.'.ready'); awaitFiles([$barrier.'.go']);
    if ($phase === 'duplicate') {
        app(DialogueProcessor::class)->receive(BotProfile::fromConfig('test'), new IncomingUpdate(100, 444333, '/start', null, null, null));
    } elseif ($phase === 'callback') {
        app(DialogueProcessor::class)->receive(BotProfile::fromConfig('test'), new IncomingUpdate(101 + (int)$index, 444333, null, 'synthetic_'.$index, $token, 7));
    } elseif ($phase === 'delivery') {
        Http::fake(['https://api.telegram.org/*' => function () use ($barrier) {
            if (DB::transactionLevel() !== 0) { throw new RuntimeException('Transport under transaction.'); }
            file_put_contents($barrier.'.capture', "sent\n", FILE_APPEND | LOCK_EX); usleep(200000);
            return Http::response(['ok' => true, 'result' => ['message_id' => 7]]);
        }]);
        app(ReplyDelivery::class)->process((int)$subject, app(TelegramTransport::class));
    } else { throw new RuntimeException('Invalid fixture phase.'); }
    exit(0);
}
function race(string $phase, int $subject = 0, ?string $token = null): void {
    $barrier = tempnam(sys_get_temp_dir(), 'telegram-race-'); $workers = [];
    if ($phase === 'callback') { file_put_contents($barrier.'.token', $token); chmod($barrier.'.token', 0600); }
    try {
        foreach ([0,1] as $i) { $p = new Process([PHP_BINARY, __FILE__, $phase, (string)$subject, $barrier, (string)$i]); $p->setTimeout(20)->start(); $workers[] = $p; }
        awaitFiles([$barrier.'.0.ready', $barrier.'.1.ready']); touch($barrier.'.go');
        foreach ($workers as $p) { $p->wait(); if (!$p->isSuccessful()) throw new RuntimeException('Synthetic worker failed.'); }
        if ($phase === 'delivery') { check(is_file($barrier.'.capture') && file($barrier.'.capture', FILE_IGNORE_NEW_LINES) === ['sent'], 'exactly one fake transport call'); }
    } finally { foreach ($workers as $p) { if ($p->isRunning()) $p->stop(); } foreach (glob($barrier.'*') as $file) unlink($file); }
}
$before = \App\Models\Order\Order::count();
race('duplicate');
check(TelegramUpdate::where('bot_id', 999123)->count() === 1 && TelegramDialogue::where('bot_id', 999123)->count() === 1, 'two independent duplicate updates one ledger and dialogue');
$dialogue = TelegramDialogue::where('bot_id', 999123)->firstOrFail();
$reply = TelegramReply::where('dialogue_id', $dialogue->id)->firstOrFail();
check(TelegramReply::where('dialogue_id', $dialogue->id)->count() === 1 && $dialogue->revision === 1, 'one state transition and intent');
$token = $reply->parameters['keyboard']['inline_keyboard'][0][0]['callback_data'];
race('delivery', $reply->id);
race('callback', $reply->id, $token);
check($dialogue->fresh()->revision === 2 && TelegramCallback::where('dialogue_id', $dialogue->id)->count() === 0, 'two callback presses consume context once');
$edit = TelegramReply::where('dialogue_id', $dialogue->id)->where('method', 'edit')->sole();
race('delivery', $edit->id);
check($edit->fresh()->state === 'sent' && $edit->fresh()->attempts === 1, 'one lease and terminal delivery');
check(\App\Models\Order\Order::count() === $before, 'no order created');
echo 'TELEGRAM_ADAPTER_MYSQL_RACE_PASS'.PHP_EOL;
