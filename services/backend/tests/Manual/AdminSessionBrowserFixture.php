<?php

use App\Filament\Resources\Products\ProductResource;
use App\Models\Product\Product;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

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
    echo json_encode(['edit' => ProductResource::getUrl('edit', ['record' => $product], panel: 'admin_sv')], JSON_THROW_ON_ERROR);
    exit(0);
}

$product = Product::query()->where('sku', $sku)->sole();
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
    } catch (Throwable) {
        // Не выводим cookie, ID сессии или подробности исключения.
        fwrite(STDERR, "Не найдена подтверждённая браузерная сессия тестового оператора.\n");
        exit(1);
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
    throw new RuntimeException('Не удалось занять блокировку тестовой сессии.');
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
