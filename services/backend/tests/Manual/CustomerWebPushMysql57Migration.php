<?php

use App\Models\Order\Order;
use App\Models\User;
use App\Services\CustomerNotifications\Deliveries;
use App\Services\CustomerNotifications\OrderFacts;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

require __DIR__.'/../../vendor/autoload.php';
$app=require __DIR__.'/../../bootstrap/app.php'; $app->make(Kernel::class)->bootstrap();
// Laravel's console exception renderer may return success; this fixture must fail closed.
set_exception_handler(static function (Throwable $e): never { fwrite(STDERR,'CUSTOMER_WEB_PUSH_MYSQL57_FAIL '.$e::class.' '.$e->getLine().PHP_EOL); exit(1); });
function checkPushMigration(bool $ok,string $message): void { if (!$ok) throw new RuntimeException($message); }
$mode=DB::selectOne('SELECT VERSION() AS version, @@SESSION.explicit_defaults_for_timestamp AS explicit_defaults, CURRENT_USER() AS current_account');
checkPushMigration(getenv('CI')==='true' && app()->environment('testing') && DB::connection()->getDriverName()==='mysql'
    && DB::connection()->getDatabaseName()==='legal_settings_ci' && config('database.connections.mysql.host')==='127.0.0.1'
    && str_starts_with($mode->version,'5.7.44') && str_starts_with($mode->current_account,'legal_test@'),'isolated ordinary MySQL 5.7.44 account');
checkPushMigration(count($argv)===3 && in_array($argv[1],['prepare-on','apply-off','verify-on'],true),'expected phase and fixture path');
$phase=$argv[1]; $file=$argv[2];
checkPushMigration((int)$mode->explicit_defaults===($phase==='apply-off'?0:1),'actual fresh non-root session mode');
Queue::fake();
$migration=require database_path('migrations/2026_12_27_010000_add_customer_web_push.php');
function readRows(string $eventId): array {
    return DB::table('customer_notification_deliveries')->where('event_id',$eventId)->orderBy('id')->get()->map(fn($row)=>(array)$row)->all();
}
if ($phase==='prepare-on') {
    $order=Order::factory()->create(['user_id'=>User::factory()->create()->id]);
    $event=DB::transaction(function () use($order) {
        $event=app(OrderFacts::class)->created($order); app(Deliveries::class)->registerMail($event,$order);
        app(Deliveries::class)->registerTelegram($event,str_repeat('a',64)); return $event;
    });
    $rows=readRows((string)$event->id);
    checkPushMigration(count($rows)===2,'two legacy delivery rows');
    checkPushMigration(file_put_contents($file,json_encode(['event_id'=>(string)$event->id,'rows'=>$rows],JSON_THROW_ON_ERROR))!==false,'write synthetic fixture');
    $migration->down();
    checkPushMigration(!Schema::hasTable('customer_push_subscriptions') && !Schema::hasColumn('customer_notification_deliveries','recipient_key'),'legacy schema restored');
    echo 'CUSTOMER_WEB_PUSH_MYSQL57_PREPARE_ON_PASS'.PHP_EOL;
    exit(0);
}
checkPushMigration(is_file($file),'synthetic fixture missing');
$fixture=json_decode(file_get_contents($file),true,flags:JSON_THROW_ON_ERROR);
if ($phase==='apply-off') {
    // The job sets OFF on the disposable container before this new ordinary app connection.
    $migration->up();
    checkPushMigration(Schema::hasTable('customer_push_subscriptions'),'new device table missing');
    checkPushMigration($fixture['rows']==readRows($fixture['event_id']),'legacy rows or sentinel changed');
    echo 'CUSTOMER_WEB_PUSH_MYSQL57_EXISTING_SCHEMA_OFF_PASS'.PHP_EOL;
    exit(0);
}
// After job restores the disposable container to ON, verify ordinary rollback/reapply and legacy preservation again.
$migration->down(); $migration->up();
checkPushMigration($fixture['rows']==readRows($fixture['event_id']),'legacy recipients after ON rollback/reapply');
echo 'CUSTOMER_WEB_PUSH_MYSQL57_EXISTING_SCHEMA_OFF_ON_PASS'.PHP_EOL;
