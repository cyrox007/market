<?php

use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\PrivatePriceLinks\PrivatePriceLinkResource;
use App\Models\Pricing\PrivatePriceLink;
use App\Models\Product\Product;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$fail = static function (Throwable $failure): never {
    $cause = $failure instanceof \Illuminate\Database\QueryException ? $failure->getPrevious() : $failure;
    $info = $cause instanceof PDOException ? ($cause->errorInfo ?? []) : [];
    $sqlstate = preg_match('/\A[A-Z0-9]{5}\z/', (string) ($info[0] ?? '')) ? $info[0] : 'none';
    $driver = is_int($info[1] ?? null) ? (string) $info[1] : 'none';
    fwrite(STDERR, 'N05_LOCK_FIXTURE_FAIL '.$failure::class.' at '.basename($failure->getFile()).':'.$failure->getLine()
        .' SQLSTATE='.$sqlstate.' driver='.$driver.PHP_EOL);
    exit(1);
};
$app->afterBootstrapping(LoadConfiguration::class, static function (): void {
    // Те же параметры изолированной SQLite fixture, что у HTTP stand и
    // прочих CLI. Не изменяем настройки рабочего приложения.
    if (getenv('ADMIN_SESSION_BROWSER_SMOKE') === '1' && getenv('APP_ENV') === 'local'
        && getenv('DB_CONNECTION') === 'sqlite'
        && str_ends_with((string) getenv('DB_DATABASE'), '/market-admin-session-smoke.sqlite')) {
        config(['database.connections.sqlite.transaction_mode' => 'IMMEDIATE',
            'database.connections.sqlite.busy_timeout' => 5000]);
    }
});
try { $app->make(Kernel::class)->bootstrap(); } catch (Throwable $failure) { $fail($failure); }
set_exception_handler($fail);

if (getenv('ADMIN_SESSION_BROWSER_SMOKE') !== '1' || ! $app->environment('local')
    || config('app.url') !== 'http://127.0.0.1:19845'
    || DB::connection()->getDriverName() !== 'sqlite'
    || ! str_ends_with(DB::connection()->getDatabaseName(), '/market-admin-session-smoke.sqlite')
    || config('cache.default') !== 'database' || config('session.driver') !== 'database') {
    throw new RuntimeException('Требуется изолированная локальная база сценария.');
}

$email = 'admin-session-smoke@example.test';
$sku = 'ADMIN-SESSION-SMOKE';
$operation = $argv[1] ?? '';
if ($operation === 'seed') {
    $user = User::factory()->create(['email' => $email, 'password' => 'browser-smoke-only']);
    $user->assignRole(Role::findOrCreate('super_admin', 'web'));
    $product = Product::factory()->create(['name' => 'Исходная тестовая карточка', 'sku' => $sku]);
    $privateLink = PrivatePriceLink::create(['name' => 'Тестовая ссылка для копирования', 'product_id' => $product->id,
        'price' => 27123, 'is_active' => true, 'starts_at' => now(), 'expires_at' => now()->addDay()]);
    $privateLink->rotateToken();
    Product::factory()->create(['name' => 'Синтетический второй товар', 'sku' => 'AVITO-SMOKE-SECOND',
        'price' => 9000, 'is_variable' => false]);
    $site = \App\Models\Inventory\PhysicalSite::create(['name'=>'Синтетическая площадка','address'=>'Тестовая улица, 10',
        'city'=>'Тестовый город','address_external_id'=>'123','address_snapshot'=>['selectionId'=>'123::10','path'=>[
            ['kind'=>'locality','name'=>'Тестовый город','label'=>'Тестовый город']]],'latitude'=>52.6,'longitude'=>39.6]);
    $warehouse = \App\Models\Inventory\Warehouse::create(['name'=>'Тестовый склад (график)','source_type'=>'physical','stock_mode'=>'quantity',
        'physical_site_id'=>$site->id,'pickup_enabled'=>true,'pickup_timezone'=>'Europe/Moscow','pickup_opening_hours'=>[
            ['day'=>5,'is_closed'=>false,'intervals'=>[['opens'=>'09:00','closes'=>'12:00'],['opens'=>'13:00','closes'=>'17:30']]],
            ['day'=>7,'is_closed'=>true,'intervals'=>[]]],'pickup_opening_exceptions'=>[
            ['date'=>'2027-01-02','is_closed'=>false,'intervals'=>[['opens'=>'10:00','closes'=>'14:00']]]]]);
    // Two further isolated physical warehouses for the list's native bulk action.
    foreach ([2, 3] as $number) {
        \App\Models\Inventory\Warehouse::create([
            'name'=>"Тестовый склад (массовый {$number})",
            'source_type'=>'physical','stock_mode'=>'quantity','physical_site_id'=>$site->id,
            'pickup_enabled'=>true,'pickup_timezone'=>$number === 2 ? 'Asia/Yekaterinburg' : null,
            'pickup_opening_hours'=>$number === 2 ? [['day'=>1,'is_closed'=>true,'intervals'=>[]]] : null,
            'pickup_opening_exceptions'=>$number === 2 ? [
                ['date'=>'2027-01-02','is_closed'=>false,'intervals'=>[['opens'=>'08:00','closes'=>'13:00']]],
            ] : null,
        ]);
    }
    $store = \App\Models\Page\Store::create(['name'=>'Тестовый магазин (график)','slug'=>'weekly-browser-smoke','phone'=>'+79000000000',
        'city'=>$site->city,'address'=>$site->address,'physical_site_id'=>$site->id,'warehouse_id'=>$warehouse->id,'timezone'=>'Europe/Moscow']);
    echo json_encode(['edit' => ProductResource::getUrl('edit', ['record' => $product], panel: 'admin_sv'),
        'private_price_edit' => PrivatePriceLinkResource::getUrl('edit', ['record' => $privateLink], panel: 'admin_sv'),
        'warehouse_edit'=>\App\Filament\Resources\Shipping\Warehouses\WarehouseResource::getUrl('edit',['record'=>$warehouse],panel:'admin_sv'),
        'store_edit'=>\App\Filament\Resources\Stores\StoreResource::getUrl('edit',['record'=>$store],panel:'admin_sv')], JSON_THROW_ON_ERROR);
    exit(0);
}

if ($operation === 'kit-stock-seed') {
    $kit = Product::factory()->create(['name' => 'Синтетический комплект остатки', 'sku' => null, 'is_variable' => true, 'is_sellable_bundle' => true, 'stock' => 0]);
    $group = Product::factory()->create(['name' => 'Синтетические составляющие', 'sku' => null, 'is_variable' => true, 'sold_only_in_bundle' => true]);
    $top = Product::factory()->create(['name' => 'Синтетическая общая составляющая', 'sold_only_in_bundle' => true, 'price' => 6870]);
    $kit->sellableBundleGroups()->attach([$group->id => ['sort_order' => 0], $top->id => ['sort_order' => 1]]);
    $warehouse = \App\Models\Inventory\Warehouse::create(['name' => 'Липецк тест', 'source_type' => 'physical', 'stock_mode' => 'quantity', 'is_active' => true]);
    $warehouse->productStocks()->create(['product_id' => $top->id, 'quantity' => 243]);
    foreach ([110,187,213] as $i => $count) {
        $part = Product::factory()->create(['parent_product_id' => $group->id, 'sku' => 'SMOKE-PHYSICAL-'.($i+1), 'price' => 25470]);
        $offer = Product::factory()->create(['name' => 'Синтетическое ТП '.($i+1), 'parent_product_id' => $kit->id, 'sku' => 'SMOKE-KIT-'.($i+1), 'stock' => 0]);
        app(\App\Services\Product\SellableBundle::class)->saveOfferComposition($offer, [
            ['group_id' => $group->id, 'product_id' => $part->id, 'quantity' => 1],
            ['group_id' => $top->id, 'product_id' => $top->id, 'quantity' => 1],
        ]);
        $warehouse->productStocks()->create(['product_id' => $part->id, 'quantity' => $count]);
    }
    echo json_encode(['index' => ProductResource::getUrl('index', panel: 'admin_sv'), 'edit' => ProductResource::getUrl('edit', ['record' => $kit], panel: 'admin_sv')], JSON_THROW_ON_ERROR);
    exit(0);
}

$product = Product::query()->where('sku', $sku)->sole();
if ($operation === 'private-link-snapshot') {
    $link = PrivatePriceLink::query()->where('product_id', $product->id)->sole();
    // Compare the entire synthetic record without printing the link or token.
    echo json_encode(hash('sha256', json_encode($link->getRawOriginal(), JSON_THROW_ON_ERROR)), JSON_THROW_ON_ERROR);
    exit(0);
}
if ($operation === 'private-link-state') {
    $link = PrivatePriceLink::query()->where('product_id', $product->id)->sole();
    echo json_encode(['prepared' => $link->is_prepared, 'url_hash' => hash('sha256', $link->shareUrl()),
        'rows' => $link->items()->with('product')->get()->map(fn($row) => [
            'sku' => $row->product->sku, 'price' => $row->price, 'quantity' => (int)$row->quantity,
        ])->all()], JSON_THROW_ON_ERROR);
    exit(0);
}
if ($operation === 'pending-warehouse-state') {
    $warehouse = \App\Models\Inventory\Warehouse::where('name', 'Тест склада без адреса')->first();
    echo json_encode($warehouse ? ['address' => $warehouse->address, 'pending' => $warehouse->addressPending(),
        'pickup_enabled' => $warehouse->pickup_enabled, 'profile_count' => $warehouse->deliveryProfiles()->count(),
        'edit' => \App\Filament\Resources\Shipping\Warehouses\WarehouseResource::getUrl('edit', ['record' => $warehouse], panel: 'admin_sv')] : null, JSON_THROW_ON_ERROR);
    exit(0);
}
if ($operation === 'manual-warehouse-mysql-json-order') {
    // Reproduce MySQL binary JSON's order-independent object storage on the isolated SQLite browser fixture.
    $warehouse = \App\Models\Inventory\Warehouse::where('name', 'Тест ручного склада')->sole();
    $snapshot = $warehouse->address_snapshot;
    $snapshot['manualSelection'] = array_reverse($snapshot['manualSelection'], true);
    $warehouse->update(['address_snapshot' => $snapshot]);
    echo json_encode(true, JSON_THROW_ON_ERROR);
    exit(0);
}
if ($operation === 'manual-warehouse-state') {
    $warehouse = \App\Models\Inventory\Warehouse::where('name', 'Тест ручного склада')->first();
    echo json_encode($warehouse ? $warehouse->only(['address', 'latitude', 'longitude', 'address_external_id', 'gar_guid', 'kladr_code', 'address_snapshot', 'pickup_opening_hours']) + ['pending' => $warehouse->addressPending(), 'pickup_enabled' => $warehouse->pickup_enabled, 'edit' => \App\Filament\Resources\Shipping\Warehouses\WarehouseResource::getUrl('edit', ['record' => $warehouse], panel: 'admin_sv')] : null, JSON_THROW_ON_ERROR);
    exit(0);
}

if ($operation === 'weekly-warehouse-state' || $operation === 'weekly-store-state') {
    $schedule = $operation === 'weekly-warehouse-state'
        ? \App\Models\Inventory\Warehouse::query()->where('name','Тестовый склад (график)')->sole()->pickup_opening_hours
        : \App\Models\Page\Store::query()->where('slug','weekly-browser-smoke')->sole()->opening_hours;
    echo json_encode($schedule, JSON_THROW_ON_ERROR);
    exit(0);
}

if ($operation === 'holiday-warehouse-state' || $operation === 'holiday-store-state') {
    $exceptions = $operation === 'holiday-warehouse-state'
        ? \App\Models\Inventory\Warehouse::query()->where('name','Тестовый склад (график)')->sole()->pickup_opening_exceptions
        : \App\Models\Page\Store::query()->where('slug','weekly-browser-smoke')->sole()->opening_exceptions;
    echo json_encode($exceptions, JSON_THROW_ON_ERROR);
    exit(0);
}

if ($operation === 'bulk-warehouse-state') {
    $warehouses = \App\Models\Inventory\Warehouse::query()
        ->whereIn('name', ['Тестовый склад (график)', 'Тестовый склад (массовый 2)', 'Тестовый склад (массовый 3)'])
        ->orderBy('id')->get();
    echo json_encode([
        'url'=>\App\Filament\Resources\Shipping\Warehouses\WarehouseResource::getUrl('index',panel:'admin_sv'),
        'records'=>$warehouses->map(fn($warehouse)=>[
            'id'=>(string) $warehouse->id,'name'=>$warehouse->name,
            'edit'=>\App\Filament\Resources\Shipping\Warehouses\WarehouseResource::getUrl('edit',['record'=>$warehouse],panel:'admin_sv'),
            'weekly'=>$warehouse->pickup_opening_hours,'exceptions'=>$warehouse->pickup_opening_exceptions,
            'timezone'=>$warehouse->pickup_timezone,'pickup_enabled'=>$warehouse->pickup_enabled,
        ])->all(),
        'store'=>\App\Models\Page\Store::query()->where('slug','weekly-browser-smoke')->sole()->opening_exceptions,
    ], JSON_THROW_ON_ERROR);
    exit(0);
}

if ($operation === 'name') {
    echo json_encode($product->name, JSON_THROW_ON_ERROR);
    exit(0);
}

if ($operation === 'cookie-name') {
    echo json_encode(config('session.cookie'), JSON_THROW_ON_ERROR);
    exit(0);
}

if (! in_array($operation, ['lock', 'lock-cookie', 'probe-lock-cookie'], true)) {
    throw new InvalidArgumentException('Неизвестный шаг теста.');
}

$user = User::query()->where('email', $email)->sole();
$sessions = DB::table('sessions')->where('user_id', $user->id);
if (in_array($operation, ['lock-cookie', 'probe-lock-cookie'], true)) {
    try {
        $encrypted = rawurldecode(trim((string) fgets(STDIN)));
        $encrypter = app('encrypter');
        $sessionId = CookieValuePrefix::validate(
            (string) config('session.cookie'),
            $encrypter->decryptString($encrypted),
            $encrypter->getAllKeys(),
        );
        if (! is_string($sessionId) || ! preg_match('/\A[a-zA-Z0-9]{40}\z/', $sessionId)) {
            throw new RuntimeException('Не удалось проверить cookie сессии.');
        }
        $sessions->where('id', $sessionId);
        $session = $sessions->sole();
    } catch (Throwable $failure) {
        $fail($failure);
    }
} else {
    $session = $sessions->sole();
}
$lockKey = 'session:'.$session->id;
$proof = static fn (string $owner): string => hash_hmac('sha256', $lockKey.':'.$owner, (string) config('app.key'));
if ($operation === 'probe-lock-cookie') {
    // Только изолированный SQLite/DB cache стенд. Проверяем фактический
    // key и владельца, не выводя ни cookie, ни session ID, ни owner.
    $expected = trim((string) fgets(STDIN));
    $connection = config('cache.stores.database.lock_connection') ?: config('cache.stores.database.connection');
    $row = DB::connection($connection)->table(config('cache.stores.database.lock_table') ?: 'cache_locks')
        ->where('key', Cache::getStore()->getPrefix().$lockKey)->first(['owner', 'expiration']);
    $remaining = $row ? max(0, (int) $row->expiration - time()) : 0;
    echo json_encode(['matching_holder' => $row && hash_equals($expected, $proof($row->owner)),
        'remaining_seconds' => $remaining], JSON_THROW_ON_ERROR);
    exit(0);
}
$lock = Cache::lock($lockKey, 15);
if (! $lock->get()) {
    if ($operation !== 'lock-cookie') {
        throw new RuntimeException('Не удалось занять блокировку тестовой сессии.');
    }
    // В N05 реальный POST уже перехвачен до сервера. Предыдущий
    // независимый запрос может ещё владеть lock, а SQLite — не дать
    // немедленно вставить новый. Ждём обычного освобождения через тот
    // же контракт Laravel Lock, не удаляем lock и не меняем тайм-аут
    // приложения; проверяем точного владельца отдельным probe ниже.
    $connection = config('cache.stores.database.lock_connection') ?: config('cache.stores.database.connection');
    $previous = DB::connection($connection)->table(config('cache.stores.database.lock_table') ?: 'cache_locks')
        ->where('key', Cache::getStore()->getPrefix().$lockKey)->first(['expiration']);
    $remaining = $previous ? max(0, (int) $previous->expiration - time()) : null;
    echo 'WAIT '.json_encode(['lock_present' => $previous !== null, 'remaining_seconds' => $remaining], JSON_THROW_ON_ERROR).PHP_EOL;
    fflush(STDOUT);
    if ($remaining !== null && $remaining <= 4) {
        throw new RuntimeException('Прежняя блокировка близка к истечению; тест не должен ждать её TTL.');
    }
    $lock->betweenBlockedAttemptsSleepFor(50)->block(3);
}
try {
    echo "READY ".$proof($lock->owner())."\n";
    fflush(STDOUT);
    if (trim((string) fgets(STDIN)) !== 'release') {
        throw new RuntimeException('Не получен сигнал снятия тестовой блокировки.');
    }
} finally {
    $lock->release();
}
