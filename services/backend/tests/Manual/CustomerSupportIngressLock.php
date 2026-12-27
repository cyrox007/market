<?php

use App\Jobs\ObserveSupportBehavior;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

// Only the existing isolated MySQL CI; never a production lock or queue.
if (getenv('APP_ENV') !== 'testing' || getenv('DB_HOST') !== '127.0.0.1' || getenv('DB_DATABASE') !== 'activity_audit_ci') { exit(2); }
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! app()->environment('testing') || DB::connection()->getDriverName() !== 'mysql'
    || DB::connection()->getDatabaseName() !== 'activity_audit_ci'
    || (config('cache.stores.database.lock_table') && config('cache.stores.database.lock_table') !== 'cache_locks')) { exit(2); }

if (($argv[1] ?? '') === 'probe') {
    $ids = array_map('intval', array_slice($argv, 2));
    $jobs = DB::table('jobs')->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(payload,'$.displayName')) = ?", [ObserveSupportBehavior::class])->count();
    echo json_encode(['optional_jobs'=>$jobs, 'observations'=>DB::table('support_behavior_observations')->whereIn('conversation_id', $ids)->count(),
        'messages'=>DB::table('support_messages')->whereIn('conversation_id', $ids)->where('author','customer')->count()], JSON_THROW_ON_ERROR);
    exit(0);
}
if (($argv[1] ?? '') !== 'hold') { exit(2); }
$key = Cache::store('database')->getStore()->getPrefix().'support_behavior_ingress_v1';
$owner = 'synthetic-ingress-lock-'.bin2hex(random_bytes(6));
// Never take over an existing lock, even on the test database.
DB::table('cache_locks')->insert(['key'=>$key, 'owner'=>$owner, 'expiration'=>now()->timestamp+30]);
try {
    DB::beginTransaction();
    DB::table('cache_locks')->where('key',$key)->where('owner',$owner)->lockForUpdate()->sole();
    echo "READY\n"; fflush(STDOUT);
    // Parent holds stdin open during both HTTP sends; EOF also releases on test interruption.
    fgets(STDIN);
} finally {
    if (DB::transactionLevel()) { DB::rollBack(); }
    DB::table('cache_locks')->where('key',$key)->where('owner',$owner)->delete();
}
