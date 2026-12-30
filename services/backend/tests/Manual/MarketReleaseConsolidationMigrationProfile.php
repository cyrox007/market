<?php

// Synthetic-only rehearsal: reproduce the exact #389 repository migration
// ledger (not an export of production data), then apply the integration tree.
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Inventory\Warehouse;
use App\Models\Mail\MailEvent;
use App\Models\Product\Product;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

set_exception_handler(static function (Throwable $e): never {
    fwrite(STDERR, 'MARKET_RELEASE_CONSOLIDATION_FAIL: '.$e->getMessage().PHP_EOL);
    exit(1);
});
function requireIntegration(bool $condition, string $message): void
{
    if (! $condition) throw new RuntimeException($message);
}
$db = DB::connection();
$driver = $db->getDriverName();
$local = $driver === 'sqlite' && $db->getDatabaseName() === ':memory:' && getenv('MARKET_RELEASE_INTEGRATION_LOCAL') === '1';
$mysql = getenv('CI') === 'true' && $driver === 'mysql' && $db->getConfig('host') === '127.0.0.1'
    && in_array([$db->getDatabaseName(), $db->getConfig('username')], [['market_timestamp_ci','timestamp_test'], ['activity_audit_ci','audit_test']], true)
    && DB::selectOne('SELECT DATABASE() AS db')->db === $db->getDatabaseName();
requireIntegration(app()->environment('testing') && ($local || $mysql), 'Isolated synthetic schema required');
if ($mysql) {
    $profile = DB::selectOne('SELECT VERSION() AS version, @@SESSION.explicit_defaults_for_timestamp AS explicit_defaults, @@SESSION.sql_mode AS sql_mode');
    requireIntegration(preg_match('/(^|,)STRICT_(ALL|TRANS)_TABLES(,|$)/', $profile->sql_mode) === 1, 'Strict SQL mode required');
    if ($db->getDatabaseName() === 'market_timestamp_ci') {
        requireIntegration(str_starts_with($profile->version, '5.7.44') && (int) $profile->explicit_defaults === (int) getenv('MARKET_MYSQL57_EXPLICIT_DEFAULTS'), 'Wrong MySQL 5.7 profile');
    } else {
        requireIntegration(str_starts_with($profile->version, '8.4'), 'Wrong MySQL 8.4 profile');
    }
}
Http::preventStrayRequests();
Queue::fake();
Mail::fake();
$migrator = app('migrator');
$repository = app('migration.repository');
$staff = '2026_12_27_020000_add_staff_web_push';
$checkpoint = '2026_12_28_230000_create_onec_order_stock_fences';
$fromRelease = static fn (string $name): bool => $name <= $checkpoint && $name !== $staff;
$repoFiles = array_filter($migrator->getMigrationFiles([database_path('migrations')]), $fromRelease, ARRAY_FILTER_USE_KEY);
$manifest = [];
foreach ($repoFiles as $path) {
    $bytes = file_get_contents($path);
    $manifest[] = sha1('blob '.strlen($bytes)."\0".$bytes).':'.basename($path);
}
requireIntegration(count($repoFiles) === 199 && hash('sha256', implode("\n", $manifest)) === '7b0e21d4142603c04c69dcd4a6379729301ab32bb0157b489775e3a046663be5', 'Existing #389 migration blobs differ');
$all = $migrator->getMigrationFiles([...$migrator->paths(), database_path('migrations')]);
$release = array_filter($all, $fromRelease, ARRAY_FILTER_USE_KEY);
$pending = array_diff_key($all, $release);
requireIntegration(isset($pending[$staff]) && isset($release[$checkpoint]), 'Expected production checkpoint and staff Push migration');
// Only the isolated guarded fixture can be wiped; no host/user data is read.
requireIntegration(Artisan::call('db:wipe', ['--force' => true]) === 0, 'Fixture reset failed');
$repository->createRepository();
$migrator->run(array_values($release));
requireIntegration($repository->getRan() === array_keys($release), 'Release ledger incomplete');
requireIntegration(!Schema::hasTable('staff_push_subscriptions') && !Schema::hasColumn('staff_notification_deliveries','recipient_key'), 'Expected pre-integration staff schema');
requireIntegration(Schema::hasColumn('products','onec_price_locked') && Schema::hasTable('onec_order_stock_fences'), 'Missing approved release protections');
requireIntegration(!Schema::hasTable('interior_room_preparations') && !Schema::hasTable('interior_generation_attempts'), 'Unpublished AI migrations must not enter historical release');

$product = Product::withoutEvents(fn () => Product::factory()->create(['external_id'=>'SYNTHETIC-CONSOLIDATION-SKU','price'=>1200,'stock'=>9,'onec_price_locked'=>true]));
$warehouse = Warehouse::withoutEvents(fn () => Warehouse::create(['external_id'=>'SYNTHETIC-CONSOLIDATION-WH','name'=>'Synthetic warehouse']));
$product->warehouseStocks()->create(['warehouse_id'=>$warehouse->id,'quantity'=>9]);
DB::table('product_warehouse_stocks')->where('product_id',$product->id)->where('warehouse_id',$warehouse->id)->update(['reserved_quantity'=>2]);
$stamp = '2026-03-04 05:06:07';
DB::table('onec_stock_refresh_states')->insert(['product_id'=>$product->id,'external_id'=>$product->external_id,'last_attempt_at'=>$stamp,'next_attempt_at'=>$stamp,'last_result'=>'success','last_price_result'=>'manual_lock','last_price_success_at'=>$stamp]);
$fence = DB::table('onec_order_stock_fences')->insertGetId(['order_id'=>900001,'warehouse_id'=>$warehouse->id,'product_id'=>$product->id,'warehouse_external_id'=>$warehouse->external_id,'product_external_id'=>$product->external_id,'movement_state'=>'consumed','recorded_at'=>$stamp]);
$template = MailEvent::query()->where('code','support.reply')->firstOrFail()->templates()->firstOrFail();
$template->update(['subject'=>'SYNTHETIC-EXISTING-SUPPORT-TEMPLATE']);
$user = User::withoutEvents(fn () => User::factory()->create());
$oldOrder = DB::table('orders')->insertGetId(['user_id'=>$user->id,'number'=>'ORD20260304000001','status'=>'assembling','contact_name'=>'Synthetic','contact_phone'=>'+79000000000','contact_email'=>'synthetic@example.test','exported_to_1c'=>true,'cooling_until'=>$stamp,'created_at'=>$stamp,'updated_at'=>$stamp]);
$pendingOrder = DB::table('orders')->insertGetId(['user_id'=>$user->id,'number'=>'ORD20260304000002','status'=>'assembling','contact_name'=>'Synthetic','contact_phone'=>'+79000000000','contact_email'=>'synthetic@example.test','exported_to_1c'=>false,'cooling_until'=>$stamp,'created_at'=>$stamp,'updated_at'=>$stamp]);
$staffEvent = DB::table('staff_notification_events')->insertGetId(['event_key'=>'synthetic:consolidation','type'=>'order.created','payload'=>'{}','available_at'=>$stamp]);
$notification = (string) Str::uuid();
DB::table('notifications')->insert(['id'=>$notification,'staff_event_id'=>$staffEvent,'type'=>'order.created','notifiable_type'=>$user->getMorphClass(),'notifiable_id'=>$user->id,'data'=>'{}']);
$delivery = DB::table('staff_notification_deliveries')->insertGetId(['notification_id'=>$notification,'channel'=>'mail','available_at'=>$stamp]);

$snapshot = static fn () => [
    'product'=>(array) DB::table('products')->where('id',$product->id)->first(['price','stock','onec_price_locked','external_id']),
    'stock'=>(array) DB::table('product_warehouse_stocks')->where('product_id',$product->id)->where('warehouse_id',$warehouse->id)->first(),
    'refresh'=>(array) DB::table('onec_stock_refresh_states')->where('product_id',$product->id)->first(),
    'fence'=>(array) DB::table('onec_order_stock_fences')->where('id',$fence)->first(),
    'template'=>(array) DB::table($template->getTable())->where('id',$template->id)->first(),
    'staff_event'=>(array) DB::table('staff_notification_events')->where('id',$staffEvent)->first(['event_key','type','payload','available_at']),
    'staff_delivery'=>(array) DB::table('staff_notification_deliveries')->where('id',$delivery)->first(['notification_id','channel','available_at','attempts','sent_at','failed_at','skipped_at']),
    'orders'=>DB::table('orders')->whereIn('id',[$oldOrder,$pendingOrder])->orderBy('id')->get(['number','status','exported_to_1c','updated_at','cooling_until'])->map(fn($r)=>(array)$r)->all(),
];
$before = $snapshot();
$oldLedger = DB::table('migrations')->orderBy('id')->get()->map(static fn ($row) => (array)$row)->all();
$migrator->run(array_values($all));
$actual = DB::table('migrations')->orderBy('id')->get()->map(static fn ($row) => (array)$row)->all();
requireIntegration(array_slice($actual, 0, count($oldLedger)) === $oldLedger, 'Historical release ledger was modified');
requireIntegration(array_column(array_slice($actual, count($oldLedger)), 'migration') === array_keys($pending), 'Pending migration set differs');
requireIntegration(Schema::hasTable('staff_push_subscriptions') && (int) DB::table('users')->where('id',$user->id)->value('staff_push_consent_revision')===0, 'Staff Push upgrade absent');
requireIntegration(DB::table('staff_notification_deliveries')->where('id',$delivery)->value('recipient_key')==='legacy', 'Legacy mail recipient was not preserved');
requireIntegration($snapshot() === $before, 'Existing stock/price lock/fence/template/staff rows changed');
requireIntegration(Schema::hasTable('interior_room_preparations') && Schema::hasTable('interior_generation_attempts') && DB::table('interior_room_preparations')->count() === 0 && DB::table('interior_generation_attempts')->count() === 0, 'AI migration must add empty private tables without creating tasks');
requireIntegration(Schema::hasColumn('orders','payment_exported_to_1c') && DB::table('orders')->where('id',$oldOrder)->value('payment_exported_to_1c')===null && (int) DB::table('orders')->where('id',$pendingOrder)->value('payment_exported_to_1c')===0, 'Historical 1C acknowledgement reconciliation failed');
$migrator->run(array_values($all));
requireIntegration(DB::table('migrations')->count() === count($all) && $snapshot() === $before, 'Repeated migrate changed release data');
// Only the new, empty AI tables may be rolled back on this synthetic fixture.
$ai = array_intersect_key($all, array_flip(['2026_12_30_231000_create_interior_room_preparations', '2026_12_30_232000_add_interior_generation']));
requireIntegration(count($ai) === 2 && array_slice(array_keys($all), -2) === array_keys($ai), 'Expected AI migrations at the end of the release');
$beforeAi = DB::table('migrations')->orderBy('id')->limit(count($all) - 2)->get()->map(static fn ($row) => (array) $row)->all();
$migrator->rollback(array_values($ai), ['step' => 2]);
requireIntegration(!Schema::hasTable('interior_room_preparations') && !Schema::hasTable('interior_generation_attempts'), 'Empty AI rollback incomplete');
requireIntegration(DB::table('migrations')->orderBy('id')->get()->map(static fn ($row) => (array) $row)->all() === $beforeAi && $snapshot() === $before, 'AI rollback modified earlier history or existing rows');
$migrator->run(array_values($ai));
$afterReapply = DB::table('migrations')->orderBy('id')->get()->map(static fn ($row) => (array) $row)->all();
// The real release ledger batches the older-dated staff migration only on upgrade;
// compare the exact historical rows and appended names rather than global filename order.
requireIntegration(array_slice($afterReapply, 0, count($beforeAi)) === $beforeAi
    && array_column(array_slice($afterReapply, count($beforeAi)), 'migration') === array_keys($ai), 'AI reapply modified earlier history');
requireIntegration(DB::table('interior_room_preparations')->count() === 0 && DB::table('interior_generation_attempts')->count() === 0 && $snapshot() === $before, 'AI reapply created state or modified existing rows');
echo 'MARKET_RELEASE_CONSOLIDATION_UPGRADE_PASS'.PHP_EOL;
