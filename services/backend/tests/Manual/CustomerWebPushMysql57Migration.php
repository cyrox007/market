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
function checkPushMigration(bool $ok,string $message): void { if (!$ok) throw new RuntimeException($message); }
$mode=DB::selectOne('SELECT VERSION() AS version, @@SESSION.explicit_defaults_for_timestamp AS explicit_defaults');
checkPushMigration(getenv('CI')==='true' && app()->environment('testing') && DB::connection()->getDriverName()==='mysql'
    && DB::connection()->getDatabaseName()==='legal_settings_ci' && config('database.connections.mysql.host')==='127.0.0.1'
    && str_starts_with($mode->version,'5.7.44') && (int)$mode->explicit_defaults===1,'Isolated MySQL 5.7.44 ON prerequisite');
Queue::fake();
$order=Order::factory()->create(['user_id'=>User::factory()->create()->id]);
$event=DB::transaction(function () use($order) {
    $event=app(OrderFacts::class)->created($order); app(Deliveries::class)->registerMail($event,$order);
    app(Deliveries::class)->registerTelegram($event,str_repeat('a',64)); return $event;
});
$before=DB::table('customer_notification_deliveries')->where('event_id',$event->id)->orderBy('id')->get()->map(fn($row)=>(array)$row)->all();
$migration=require database_path('migrations/2026_12_27_010000_add_customer_web_push.php');
// Complete only the new migration on an existing ON-initialized database. No global SQL mode or inherited migration alteration.
$migration->down();
try {
    DB::statement('SET SESSION explicit_defaults_for_timestamp=OFF');
    checkPushMigration((int)DB::selectOne('SELECT @@SESSION.explicit_defaults_for_timestamp AS explicit_value')->explicit_value===0,'OFF session actual');
    $migration->up();
    checkPushMigration(Schema::hasTable('customer_push_subscriptions'),'new device table missing');
    $after=DB::table('customer_notification_deliveries')->where('event_id',$event->id)->orderBy('id')->get()->map(fn($row)=>(array)$row)->all();
    checkPushMigration(count($after)===2 && $before==$after,'legacy rows or sentinel changed');
} finally { DB::statement('SET SESSION explicit_defaults_for_timestamp=ON'); }
// Verify ordinary rollback/reapply ON retains legacy entries as well.
$migration->down(); $migration->up();
checkPushMigration(DB::table('customer_notification_deliveries')->where('event_id',$event->id)->where('recipient_key','legacy')->count()===2,'legacy recipients after ON rollback/reapply');
echo 'CUSTOMER_WEB_PUSH_MYSQL57_EXISTING_SCHEMA_OFF_ON_PASS'.PHP_EOL;
