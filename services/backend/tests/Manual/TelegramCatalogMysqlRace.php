<?php

use App\Models\Inventory\Warehouse;
use App\Models\Order\Order;
use App\Models\Product\Product;
use App\Models\Shipping\ShippingLocation;
use App\Models\TelegramCallback;
use App\Models\TelegramDialogue;
use App\Services\Telegram\BotProfile;
use App\Services\Telegram\DialogueProcessor;
use App\Services\Telegram\IncomingUpdate;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Process;
use Vanilo\Cart\Models\CartProxy;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $e): never { fwrite(STDERR, 'TELEGRAM_CATALOG_RACE_FAIL '.$e::class.' '.$e->getLine().PHP_EOL); exit(1); });
if (! app()->environment('testing') || DB::connection()->getDriverName() !== 'mysql'
    || DB::connection()->getDatabaseName() !== 'activity_audit_ci' || (string) config('database.connections.mysql.host') !== '127.0.0.1') { throw new RuntimeException('Isolated MySQL CI only.'); }
Http::preventStrayRequests(); Queue::fake();
config(['telegram.enabled' => true, 'telegram.bots.test' => [
    'id' => 999124, 'token' => '999124:synthetic_token_not_real_abcdefghijklmnop', 'secret' => 'synthetic_webhook_secret_never_real_xyz',
], 'telegram.bots.production' => ['id' => null, 'token' => null, 'secret' => null]]);
function check(bool $ok, string $test): void { if (!$ok) throw new RuntimeException($test); echo 'PASS '.$test.PHP_EOL; }
function awaitFiles(array $files): void {
    $deadline = microtime(true) + 10;
    do { clearstatcache(); if (count(array_filter($files, 'is_file')) === count($files)) return; usleep(10000); } while (microtime(true) < $deadline);
    throw new RuntimeException('Barrier timeout.');
}
if (isset($argv[1])) {
    [, $chat, $update, $barrier, $index] = $argv;
    $token = file_get_contents($barrier.'.'.$index.'.token');
    touch($barrier.'.'.$index.'.ready'); awaitFiles([$barrier.'.go']);
    app(DialogueProcessor::class)->receive(BotProfile::fromConfig('test'), new IncomingUpdate((int)$update, (int)$chat, null, 'syn_'.$update, $token, 7));
    Http::assertNothingSent(); exit(0);
}
function race(array $chats, array $updates, array $tokens): void {
    $barrier = tempnam(sys_get_temp_dir(), 'telegram-cart-race-'); $workers = [];
    try {
        foreach ([0,1] as $i) {
            file_put_contents($barrier.'.'.$i.'.token', $tokens[$i]); chmod($barrier.'.'.$i.'.token', 0600);
            $p = new Process([PHP_BINARY, __FILE__, (string)$chats[$i], (string)$updates[$i], $barrier, (string)$i]); $p->setTimeout(20)->start(); $workers[] = $p;
        }
        awaitFiles([$barrier.'.0.ready', $barrier.'.1.ready']); touch($barrier.'.go');
        foreach ($workers as $p) { $p->wait(); if (!$p->isSuccessful()) throw new RuntimeException('Synthetic worker failed.'); }
    } finally { foreach ($workers as $p) { if ($p->isRunning()) $p->stop(); } foreach (glob($barrier.'*') as $file) unlink($file); }
}
function fixtureButton(int $chat, int $region, int $sku): array {
    $dialogue = TelegramDialogue::create(['bot_id' => 999124, 'profile' => 'test', 'chat_id' => $chat, 'region_id' => $region, 'revision' => 1, 'last_update_id' => 1, 'stage' => 'catalog']);
    $token = bin2hex(random_bytes(16));
    TelegramCallback::create(['dialogue_id' => $dialogue->id, 'digest' => hash('sha256', $token), 'revision' => 1, 'message_id' => 7, 'action' => 'add', 'arguments' => ['id' => $sku, 'price' => '1000.00'], 'expires_at' => now()->addMinutes(15)]);
    return [$dialogue, $token];
}
$before = Order::count();
$region = ShippingLocation::factory()->create(['type' => 'region', 'is_active' => true, 'code' => '12345']);
$warehouse = Warehouse::create(['name' => 'Synthetic Telegram warehouse', 'source_type' => 'physical', 'stock_mode' => 'quantity', 'is_active' => true]);
config(['address_directory.base_url' => 'https://address.example.test']);
Http::fake(['https://address.example.test/api/v2/address/hierarchy/12345' => Http::response(['target' => ['kind' => 'region', 'externalId' => '12345', 'name' => 'Synthetic region', 'kladrCode' => '12345'], 'path' => [], 'label' => 'Synthetic region'])]);
$warehouse->deliveryProfiles()->create(['name' => 'Synthetic area', 'coverage_type' => 'locations', 'directory_territories' => [['kind' => 'region', 'externalId' => '12345']], 'base_price' => 50, 'service_tariffs' => [], 'delivery_days_min' => 1, 'delivery_days_max' => 3]);
$sku1 = Product::factory()->create(['name' => 'Synthetic duplicate SKU', 'price' => 1000, 'stock' => 0]);
$sku2 = Product::factory()->create(['name' => 'Synthetic last stock SKU', 'price' => 1000, 'stock' => 0]);
$warehouse->productStocks()->create(['product_id' => $sku1->id, 'quantity' => 3]);
$warehouse->productStocks()->create(['product_id' => $sku2->id, 'quantity' => 1]);
[$first, $token] = fixtureButton(100101, $region->id, $sku1->id);
race([100101,100101], [1001,1002], [$token,$token]);
$first->refresh(); $cart = CartProxy::findOrFail($first->cart_id);
check($first->revision === 2 && (int)$cart->items()->sole()->quantity === 1, 'two callback presses one actual Vanilo cart addition');
check((int)DB::table('cart_stock_reservations')->where('owner_hash', $first->reservation_owner)->sum('quantity') === 1, 'one reservation for one addition');
[$a,$tokenA] = fixtureButton(100102, $region->id, $sku2->id); [$b,$tokenB] = fixtureButton(100103, $region->id, $sku2->id);
race([100102,100103], [1003,1004], [$tokenA,$tokenB]);
$a->refresh(); $b->refresh();
$qty = 0;
foreach ([$a,$b] as $d) { if ($d->cart_id) { $qty += (int)CartProxy::findOrFail($d->cart_id)->items()->sum('quantity'); } }
check($qty === 1 && (int)DB::table('cart_stock_reservations')->where('product_id', $sku2->id)->sum('quantity') === 1, 'two guests cannot reserve the same last item');
check(! $a->cart_id || ! $b->cart_id || $a->cart_id !== $b->cart_id, 'guest carts never shared');
check(Order::count() === $before, 'no order created');
echo 'TELEGRAM_CATALOG_MYSQL_RACE_PASS'.PHP_EOL;
