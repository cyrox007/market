<?php

use App\Models\User;
use App\Models\Product\Product;
use App\Models\Order\Order;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Models\Permission;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (getenv('ADMIN_SESSION_BROWSER_SMOKE') !== '1' || ! $app->environment('local')
    || config('app.url') !== 'http://127.0.0.1:19845'
    || DB::connection()->getDriverName() !== 'sqlite'
    || ! str_ends_with(DB::connection()->getDatabaseName(), '/market-admin-session-smoke.sqlite')) {
    throw new RuntimeException('Требуется изолированная локальная база сценария.');
}
$a = User::factory()->create(['name' => 'P01 Анна', 'email' => 'p01-a@example.test', 'password' => 'browser-smoke-only']);
$b = User::factory()->create(['name' => 'P01 Борис', 'email' => 'p01-b@example.test', 'password' => 'browser-smoke-only']);
// Production seeds this permission dictionary entry. The isolated browser
// database uses migrate without seed; ProductCollectionPolicy checks its existence
// for manager navigation. Create the permission, but do not grant it.
Permission::findOrCreate('viewAny product_collections', 'web');
$manager = Role::findOrCreate('manager', 'web');
$editor = Role::findOrCreate('editor', 'web');
// Isolated fixture: the roles provide panel admission only; the precise
// record permissions are granted to the test users below.
$manager->syncPermissions([]);
$editor->syncPermissions([]);
$a->assignRole($manager);
$b->assignRole($editor);
foreach (['viewAny products', 'view products', 'update products', 'viewAny orders', 'view orders'] as $name) {
    $permission = Permission::findOrCreate($name, 'web');
    $a->givePermissionTo($permission);
    $b->givePermissionTo($permission);
}
if ($a->can('viewAny product_collections') || $b->can('viewAny product_collections')) {
    throw new RuntimeException('P01 fixture must not grant access to unrelated product collections.');
}
if ($a->can('update orders') || $b->can('update orders')) {
    throw new RuntimeException('P01 fixture must have read-only access to orders for the view scenario.');
}
$product = Product::factory()->create(['name' => 'P01 товар']);
$order = Order::factory()->create();
echo json_encode(['product' => $product->id, 'order' => $order->id], JSON_THROW_ON_ERROR);
