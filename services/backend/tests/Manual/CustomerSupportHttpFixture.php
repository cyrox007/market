<?php

use App\Models\Inventory\Warehouse;
use App\Models\Payment\PaymentMethod;
use App\Models\Product\Product;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! app()->environment('testing') || DB::connection()->getDriverName() !== 'mysql'
    || DB::connection()->getDatabaseName() !== 'activity_audit_ci' || (string) config('database.connections.mysql.host') !== '127.0.0.1') { throw new RuntimeException('Требуется изолированная локальная MySQL CI.'); }
Http::preventStrayRequests(); Queue::fake();
// Тот же реальный путь самовывоза, что в P01PresenceFixture; только синтетические данные.
$sku = Product::factory()->create(['name'=>'Support HTTP checkout SKU','price'=>1000,'stock'=>5,'backorder'=>false]);
$warehouse = Warehouse::create(['address_snapshot'=>['path'=>[['kind'=>'region','externalId'=>'region48']]],'name'=>'Support HTTP warehouse','address'=>'Тестовый склад','latitude'=>52.6,'longitude'=>39.6,'source_type'=>'physical','stock_mode'=>'quantity','is_active'=>true,'pickup_enabled'=>true]);
$warehouse->productStocks()->create(['product_id'=>$sku->id,'quantity'=>5]);
PaymentMethod::updateOrCreate(['code'=>'cash'],['name'=>'Наличные','gateway'=>'manual','is_active'=>true,'is_enabled'=>true]);
$admin = User::factory()->create(['name'=>'Тестовый оператор','email'=>'support-http-admin@example.test','password'=>'synthetic-http-fixture-only']);
// Как в P01PresenceFixture: определение для бокового меню Filament, без выдачи менеджеру лишнего права.
Permission::findOrCreate('viewAny product_collections', 'web');
$admin->assignRole(Role::findOrCreate('manager','web'));
foreach (['viewAny orders','view orders','update orders'] as $permission) { $admin->givePermissionTo(Permission::findOrCreate($permission,'web')); }
echo json_encode(['checkout'=>['contact_name'=>'Тестовый покупатель','contact_phone'=>'+79001234567','contact_email'=>'support-http-buyer@example.test','payment_method'=>'cash','delivery_type'=>'pickup','pickup_directory_external_id'=>'support-probe-house','warehouse_id'=>$warehouse->id,'items'=>[['product_id'=>$sku->id,'quantity'=>1]],'accept_offer'=>true,'accept_personal_data'=>true], 'admin_email'=>$admin->email, 'admin_password'=>'synthetic-http-fixture-only'], JSON_THROW_ON_ERROR);
