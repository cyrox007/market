<?php

// Real concurrent Laravel HTTP kernels, isolated synthetic CI database only.
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\User;
use App\Services\NativePilot\CustomerSession;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\Process\Process;

final class NativeAndroidPilotRaceFailure extends RuntimeException {}
function check(bool $ok, string $reason): void { if (! $ok) { throw new NativeAndroidPilotRaceFailure($reason); } }
set_exception_handler(static function (Throwable $e): never {
    $label = $e instanceof NativeAndroidPilotRaceFailure ? $e->getMessage() : get_class($e);
    fwrite(STDERR, 'ANDROID_PILOT_RACE_ERROR '.$label."\n"); exit(1);
});
$connection = DB::connection();
check(getenv('CI') === 'true' && app()->environment('testing') && $connection->getDriverName() === 'mysql'
    && $connection->getConfig('host') === '127.0.0.1' && $connection->getDatabaseName() === 'activity_audit_ci'
    && (string) DB::selectOne('SELECT DATABASE() AS db')->db === 'activity_audit_ci' && empty($connection->getConfig('url')), 'Isolated CI only');
DB::statement('SET SESSION innodb_lock_wait_timeout = 15');
config(['native_pilot.enabled'=>true]); Http::preventStrayRequests(); Mail::fake(); Queue::fake();

if (($argv[1] ?? null) === '--worker') {
    $data = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    check(in_array($data['mode'] ?? null, ['login','me'], true), 'Invalid worker mode');
    $server = ['HTTP_ACCEPT'=>'application/json','CONTENT_TYPE'=>'application/json','REMOTE_ADDR'=>'127.0.0.1'];
    $login = $data['mode'] === 'login';
    if (! $login) { $server['HTTP_AUTHORIZATION']='Bearer '.$data['token']; }
    $request = Request::create('/api/v1/native-pilot/'.($login ? 'login' : 'me'), $login ? 'POST' : 'GET', [], [], [], $server,
        $login ? json_encode(['email'=>$data['email'],'password'=>'password'], JSON_THROW_ON_ERROR) : null);
    echo "READY\n"; flush();
    $response = $app->make(Kernel::class)->handle($request);
    echo 'STATUS '.$response->getStatusCode()."\n"; // Never output token, credential or response body.
    exit(0);
}

function worker(array $data): Process {
    $p = new Process([PHP_BINARY, __FILE__, '--worker'], null, null, json_encode($data, JSON_THROW_ON_ERROR), 30);
    $p->start(); return $p;
}
function ready(Process $p): void {
    $until = microtime(true)+10;
    while (microtime(true)<$until && $p->isRunning() && ! str_contains($p->getOutput(), 'READY')) { usleep(10000); }
    check(str_contains($p->getOutput(), 'READY') && $p->isRunning(), 'Worker not ready '.workerEvidence($p));
}
function workerEvidence(Process $p): string {
    $ready = str_contains($p->getOutput(), 'READY') ? 1 : 0;
    $status = preg_match('/^STATUS (\d{3})$/m', $p->getOutput(), $match) === 1 ? $match[1] : 'unset';
    return 'ready='.$ready.' status='.$status.' exit='.($p->getExitCode() ?? 'running');
}
function status(Process $p): int {
    $p->wait(); check($p->isSuccessful() && preg_match('/^STATUS (\d{3})$/m',$p->getOutput(),$m)===1,'Worker did not finish normally '.workerEvidence($p)); return (int)$m[1];
}
// The production issuer reads a locked, fully hydrated database row. Match that
// snapshot: a just-inserted Eloquent instance has not loaded auth_email_version=0.
$owner=User::factory()->create(['email'=>'android-race-'.bin2hex(random_bytes(6)).'@example.test'])->fresh();
check($owner->auth_email_version !== null && hash_equals(CustomerSession::name($owner), CustomerSession::name($owner->fresh())), 'Fresh synthetic issuer identity required');
$workers=[];
try {
    for ($i=0;$i<CustomerSession::MAX_SESSIONS-1;$i++) { $owner->createToken(CustomerSession::name($owner),[CustomerSession::ABILITY],now()->addMinutes(15)); }
    DB::beginTransaction(); User::query()->lockForUpdate()->findOrFail($owner->id);
    try {
        $a=worker(['mode'=>'login','email'=>$owner->email]); $workers[]=$a;
        $b=worker(['mode'=>'login','email'=>$owner->email]); $workers[]=$b;
        ready($a); ready($b); usleep(200000);
        check($a->isRunning() && $b->isRunning(), 'Both workers must wait on owner lock A '.workerEvidence($a).' B '.workerEvidence($b));
        DB::commit();
    } finally { if (DB::transactionLevel()) { DB::rollBack(); } }
    $codes=[status($a),status($b)]; sort($codes);
    $count = $owner->tokens()->count();
    check($codes === [200,429] && $count === CustomerSession::MAX_SESSIONS, 'Concurrent login cap failed statuses='.implode(',', $codes).' count='.$count);
    echo "ANDROID_PILOT_CONCURRENT_CAP_VERIFIED\n";
    CustomerSession::revoke($owner);
    $owner=$owner->fresh();
    $token=$owner->createToken(CustomerSession::name($owner),[CustomerSession::ABILITY],now()->addMinutes(15))->plainTextToken;
    check(hash_equals(CustomerSession::name($owner->fresh()), PersonalAccessToken::findToken($token)->name), 'Synthetic revocation token must match fresh issuer');
    DB::beginTransaction(); $locked=User::query()->lockForUpdate()->findOrFail($owner->id);
    try {
        $p=worker(['mode'=>'me','token'=>$token]);$workers[]=$p;ready($p);usleep(200000);
        check($p->isRunning(),'Request must wait on owner lock '.workerEvidence($p));
        $locked->password='changed-synthetic';$locked->save();DB::commit();
    } finally { if (DB::transactionLevel()) { DB::rollBack(); } }
    $code = status($p); $removed = PersonalAccessToken::findToken($token) === null;
    check($code===401 && $removed,'Concurrent security revocation failed status='.$code.' token_removed='.(int)$removed);
    echo "ANDROID_PILOT_MYSQL_RACE_PASS\n";
} finally {
    foreach($workers as $p) { if($p->isRunning()) { $p->stop(1); } }
    $owner->tokens()->delete(); $owner->delete();
}
