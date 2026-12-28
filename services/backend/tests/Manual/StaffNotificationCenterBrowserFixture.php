<?php

use App\Filament\Resources\Products\ProductResource;
use App\Models\Product\Product;
use App\Models\User;
use App\Services\StaffNotifications\LinksStaffNotificationTarget;
use App\Services\StaffNotifications\StaffNotificationTarget;
use App\Services\StaffNotifications\StaffNotifications;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

function assertStaffBrowserEnvironment(): void
{
    if (getenv('ADMIN_SESSION_BROWSER_SMOKE') !== '1'
        || getenv('APP_ENV') !== 'local'
        || getenv('APP_URL') !== 'http://127.0.0.1:19845'
        || getenv('DB_CONNECTION') !== 'sqlite'
        || ! str_ends_with((string) getenv('DB_DATABASE'), '/market-admin-session-smoke.sqlite')) {
        throw new RuntimeException('Требуется локальный изолированный стенд для центра уведомлений.');
    }
}
assertStaffBrowserEnvironment();
require_once __DIR__.'/../../vendor/autoload.php';

final class StaffCenterBrowserEvent implements LinksStaffNotificationTarget
{
    public function code(): string { return 'staff.center-browser'; }

    public function definition(): array
    {
        return ['title' => 'Тест центра', 'description' => 'Синтетическое уведомление', 'category' => 'Каталог', 'channels' => []];
    }

    public function payload(array $input): array
    {
        return ['product' => (int) $input['product'], 'number' => (int) $input['number']];
    }

    public function recipients(array $payload): iterable
    {
        return User::query()->where('email', 'admin-session-smoke@example.test')->get();
    }

    public function allows(User $user, array $payload): bool
    {
        $product = Product::find($payload['product'] ?? 0);

        return $product !== null && Gate::forUser($user)->allows('update', $product);
    }

    public function target(array $payload): ?StaffNotificationTarget
    {
        return new StaffNotificationTarget(ProductResource::class, $payload['product'], 'edit');
    }

    public function message(array $payload): array
    {
        return ['title' => 'Уведомление центра: длинное русское название для проверки переноса на узком экране, запись '.$payload['number'],
            'body' => str_repeat('Длинный текст уведомления для проверки переноса. ', 12)];
    }
}

$app = require __DIR__.'/../../bootstrap/app.php';
// Event codes contain dots; assign the complete map instead of a nested config key.
$register = static function (): void {
    config(['staff_notifications.events' => array_merge(config('staff_notifications.events', []),
        ['staff.center-browser' => StaffCenterBrowserEvent::class])]);
};

if (PHP_SAPI === 'cli-server') {
    if (($_SERVER['REMOTE_ADDR'] ?? null) !== '127.0.0.1') {
        http_response_code(403);
        exit;
    }

    $path = realpath(__DIR__.'/../../public/'.ltrim((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/'));
    if ($path && str_starts_with($path, realpath(__DIR__.'/../../public').DIRECTORY_SEPARATOR)
        && is_file($path) && ! str_ends_with($path, '.php')) {
        return false;
    }

    define('LARAVEL_START', microtime(true));
    $historyQueries = 0;
    $app->afterBootstrapping(LoadConfiguration::class, static function (): void {
        // AppServiceProvider уже в boot() создаёт RateLimiter; настраиваем его до загрузки провайдеров.
        // Сессии и их блокировки по-прежнему используют SQLite.
        // Независимые процессы Chromium не должны наследовать счётчики входа
        // предыдущего теста. В пределах одного сценария лимиты остаются штатными,
        // включая повторный вход и несколько вкладок.
        $scenario = (string) ($_SERVER['HTTP_X_STAFF_SMOKE_SCENARIO'] ?? '');
        $suffix = preg_match('/\A[1-9]\z/', $scenario) === 1 ? $scenario : 'admin-session';
        config([
            // SQLite DEFERRED может получить SQLITE_BUSY при повышении read→write
            // в двух PHP-воркерах (наблюдалось на pivot save). На изолированном
            // браузерном стенде берём writer-lock в начале короткой транзакции.
            // Laravel 12.42 применяет этот режим при PHP >= 8.4; production и
            // отдельный тест реальной гонки MySQL не меняются.
            'database.connections.sqlite.transaction_mode' => 'IMMEDIATE',
            'database.connections.sqlite.busy_timeout' => 5000,
            'database.redis.client' => 'predis',
            'cache.stores.staff-smoke-limiter' => [
                'driver' => 'redis',
                'connection' => 'cache',
                'prefix' => 'market-staff-browser-limiter:'.$suffix.':',
            ],
            'cache.limiter' => 'staff-smoke-limiter',
        ]);
    });
    $app->booted(static function () use ($register, &$historyQueries): void {
        $register();
        if (($_SERVER['HTTP_X_P01_CHECKOUT_SMOKE'] ?? '') === '1' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) === '/api/v1/orders') {
            \Illuminate\Support\Facades\Http::preventStrayRequests();
            \Illuminate\Support\Facades\Http::fake(function ($request) {
                if ($request->method() !== 'GET' || basename(parse_url($request->url(),PHP_URL_PATH)) !== 'p01-house') {
                    throw new RuntimeException('Unexpected external request in isolated P01 checkout.');
                }
                return \Illuminate\Support\Facades\Http::response(['target'=>['kind'=>'building','source'=>'gar','externalId'=>'p01-house','name'=>'10','latitude'=>52.6,'longitude'=>39.6,'coordinatePrecision'=>'building'], 'path'=>[['kind'=>'region','externalId'=>'region48','name'=>'Липецкая область'],['kind'=>'locality','externalId'=>'city48','name'=>'Липецк']], 'label'=>'Липецк, тестовый дом 10']);
            });
        }
        if (($_SERVER['HTTP_X_MANUAL_WAREHOUSE_SMOKE'] ?? '') === '1') {
            $region = ['kind'=>'region','source'=>'kladr','externalId'=>'9900000000000','name'=>'Тестовая область','label'=>'Тестовая область'];
            $city = ['kind'=>'locality','source'=>'kladr','externalId'=>'9900100000000','name'=>'Тестовый город','label'=>'Тестовая область, Тестовый город','type'=>'г.','latitude'=>51.2,'longitude'=>39.2];
            $street = ['kind'=>'street','source'=>'kladr','externalId'=>'99001000000000100','name'=>'Тестовая','label'=>'Тестовая область, Тестовый город, ул. Тестовая','type'=>'ул.'];
            $house = ['kind'=>'building','source'=>'kladr','externalId'=>'9900100000000010001','name'=>'12','label'=>'Тестовая область, Тестовый город, ул. Тестовая, д. 12','latitude'=>51.21,'longitude'=>39.21,'coordinatePrecision'=>'building'];
            \Illuminate\Support\Facades\Http::preventStrayRequests();
            \Illuminate\Support\Facades\Http::fake(function ($request) use ($region, $city, $street, $house) {
                if ($request->method() !== 'GET' || ! str_contains(parse_url($request->url(), PHP_URL_PATH), '/api/v2/address/')) {
                    throw new RuntimeException('Unexpected request in isolated manual warehouse fixture.');
                }
                $payload = match (basename(parse_url($request->url(), PHP_URL_PATH))) {
                    'regions' => [$region], 'localities' => [$city], 'streets' => [$street], 'buildings' => [$house],
                    $region['externalId'] => ['target'=>$region,'path'=>[$region],'label'=>$region['label']],
                    $city['externalId'] => ['target'=>$city,'path'=>[$region,$city],'label'=>$city['label']],
                    $street['externalId'] => ['target'=>$street,'path'=>[$region,$city,$street],'label'=>$street['label']],
                    $house['externalId'] => ['target'=>$house,'path'=>[$region,$city,$street,$house],'label'=>$house['label']],
                    default => [],
                };
                return \Illuminate\Support\Facades\Http::response($payload);
            });
        }
        DB::listen(static function (QueryExecuted $query) use (&$historyQueries): void {
            // Отдельно считаем загрузку полных записей по ID. Проекция счётчика не входит.
            $sql = strtolower($query->sql);
            if (str_starts_with($sql, 'select * from "notifications"') && str_contains($sql, '"notifications"."id" in (')) {
                $historyQueries++;
            }
        });
    });
    $request = Request::capture();
    // Отдельная строго тестовая инъекция HTTP 429: на штатном Livewire update
    // нет лимита именно N05. Проверяем обработку ответа, а не утверждаем
    // существование production throttle для персональных настроек.
    if (getenv('STAFF_PREFERENCES_SMOKE') === '1' && $request->isMethod('POST')
        && $request->is('livewire/update') && $request->header('X-Staff-Smoke-Preference-Status') === '429'
        && in_array($request->header('X-Staff-Smoke-Scenario'), ['7', '8', '9'], true)) {
        $body = json_decode($request->getContent(), true);
        $preferenceCall = false;
        foreach (($body['components'] ?? []) as $component) {
            foreach (($component['calls'] ?? []) as $call) {
                if (in_array($call['method'] ?? '', ['setEvent', 'setChannel'], true)) {
                    $preferenceCall = true;
                }
            }
        }
        if ($preferenceCall) {
            http_response_code(429);
            header('Content-Type: application/json');
            header('Retry-After: 1');
            header('Cache-Control: no-store');
            echo json_encode(['message' => 'Изолированный тест HTTP 429'], JSON_THROW_ON_ERROR);
            return true;
        }
    }
    $coordination = getenv('STAFF_SMOKE_OVERLAP_DIR');
    $expectedDirectory = dirname((string) getenv('DB_DATABASE')).'/market-staff-overlap';
    if ($coordination !== $expectedDirectory || ! is_dir($coordination)) {
        $app->handleRequest($request);

        return true;
    }

    $kernel = $app->make(HttpKernel::class);
    $response = $kernel->handle($request);
    if ($request->is('up') && $response->getStatusCode() === 200) {
        $connection = DB::connection();
        $busy = (int) (array_values((array) $connection->selectOne('PRAGMA busy_timeout'))[0] ?? 0);
        if (PHP_VERSION_ID < 80400 || $connection->getConfig('transaction_mode') !== 'IMMEDIATE' || $busy !== 5000) {
            throw new RuntimeException('Браузерный SQLite-стенд требует PHP 8.4+, BEGIN IMMEDIATE и busy_timeout=5000.');
        }
        $response->headers->set('X-Staff-Smoke-SQLite-Mode', 'IMMEDIATE');
        $response->headers->set('X-Staff-Smoke-SQLite-Busy-Timeout', (string) $busy);
    }
    // Один безопасный диагноз стенда: не печатаем сообщение, SQL,
    // cookies, трассу, заголовки запроса или содержимое ответа.
    if ($response->getStatusCode() === 500) {
        $unread = $request->isMethod('GET') && $request->is('office/staff-notifications/unread');
        $error = $response->exception ?? null;
        $projectRoot = realpath(__DIR__.'/../..').DIRECTORY_SEPARATOR;
        $relativeLocation = static function (string $file, int $line) use ($projectRoot): string {
            return str_starts_with($file, $projectRoot) ? substr($file, strlen($projectRoot)).':'.$line : '[external]';
        };
        $safeCode = static function (string $code): string {
            return preg_match('/^[A-Z0-9]{1,10}$/D', $code) === 1 ? $code : 'none';
        };
        $trace = [];
        for ($cause = $error; $cause instanceof Throwable && count($trace) < 3; $cause = $cause->getPrevious()) {
            $frames = [];
            foreach (array_slice($cause->getTrace(), 0, 7) as $frame) {
                $frames[] = [
                    'at' => $relativeLocation((string) ($frame['file'] ?? ''), (int) ($frame['line'] ?? 0)),
                    'call' => ($frame['class'] ?? '').($frame['type'] ?? '').($frame['function'] ?? ''),
                ];
            }
            $trace[] = [
                'class' => $cause::class,
                'code' => $safeCode((string) $cause->getCode()),
                'sqlstate' => $cause instanceof PDOException ? $safeCode((string) ($cause->errorInfo[0] ?? '')) : null,
                'driver_code' => $cause instanceof PDOException && is_int($cause->errorInfo[1] ?? null)
                    ? $cause->errorInfo[1] : null,
                'at' => $relativeLocation($cause->getFile(), $cause->getLine()),
                'frames' => $frames,
            ];
        }
        $entry = json_encode(['status' => 500, 'exception' => $trace], JSON_INVALID_UTF8_SUBSTITUTE);
        error_log(($unread ? 'STAFF_SMOKE_UNREAD_500 ' : 'STAFF_SMOKE_HTTP_500 ').$entry);
        $artifact = '/tmp/staff-notifications-browser/'.($unread ? 'unread' : 'http').'-500.ndjson';
        if (is_dir(dirname($artifact)) && (! is_file($artifact) || filesize($artifact) < 32768)) {
            file_put_contents($artifact, $entry.PHP_EOL, FILE_APPEND | LOCK_EX);
        }
        $response->headers->set('X-Staff-Smoke-Error-Class', $trace[0]['class'] ?? 'none');
        $response->headers->set('X-Staff-Smoke-Error-Code', $trace[0]['code'] ?? 'none');
    }
    // После штатной авторизации и обработки удерживаем только ответ тестового GET.
    // Мьютекс сессии и транзакция БД в этом месте не удерживаются.
    if ($request->isMethod('GET') && $request->is('office/staff-notifications/unread')
        && $request->header('X-Staff-Smoke-Overlap') === 'count' && $response->getStatusCode() === 200) {
        if (DB::transactionLevel() !== 0) {
            throw new RuntimeException('Тест не должен ожидать внутри транзакции.');
        }
        file_put_contents($coordination.'/ready', (string) getmypid(), LOCK_EX);
        $until = hrtime(true) + 10_000_000_000;
        while (! is_file($coordination.'/release')) {
            if (hrtime(true) >= $until) {
                throw new RuntimeException('Стенд не завершил параллельное сохранение.');
            }
            usleep(20_000);
        }
    }
    $response->headers->set('X-Staff-Smoke-Worker', (string) getmypid());
    $response->headers->set('X-Staff-Smoke-History-Queries', (string) $historyQueries);
    $response->send();
    $kernel->terminate($request, $response);
    return true;
}

$app->make(Kernel::class)->bootstrap();
// Только CLI изолированного стенда: сохраняем причину исключения без SQL,
// аргументов, значений сессии и содержимого тестовых уведомлений.
set_exception_handler(static function (Throwable $error): never {
    $previous = $error instanceof \Illuminate\Database\QueryException ? $error->getPrevious() : $error;
    $info = $previous instanceof PDOException ? ($previous->errorInfo ?? []) : [];
    $code = preg_match('/^[A-Za-z0-9_-]{1,32}$/', (string) $error->getCode()) ? $error->getCode() : null;
    fwrite(STDERR, json_encode([
        'type' => $error::class,
        'code' => $code,
        'sqlstate' => $info[0] ?? null,
        'driver_code' => $info[1] ?? null,
        'database_locked' => str_contains(strtolower($error->getMessage()), 'database is locked'),
        'file' => basename($error->getFile()),
        'line' => $error->getLine(),
    ], JSON_INVALID_UTF8_SUBSTITUTE).PHP_EOL);
    exit(1);
});
$register();
if (in_array($argv[1] ?? null, ['revoke-panel', 'restore-panel'], true)) {
    $operator = User::query()->where('email', 'admin-session-smoke@example.test')->sole();
    if ($argv[1] === 'revoke-panel') {
        $operator->removeRole('super_admin');
    } else {
        $operator->assignRole('super_admin');
    }

    exit(0);
}
if (($argv[1] ?? null) === 'reset-unread') {
    // Только оператор из изолированной тестовой БД: между браузерными
    // сценариями сохраняем журнал и обнуляем начальный счетчик.
    User::query()->where('email', 'admin-session-smoke@example.test')->sole()
        ->unreadNotifications()->update(['read_at' => now()]);

    exit(0);
}
if (in_array($argv[1] ?? null, ['unsubscribe-orders', 'subscribe-orders'], true)) {
    $operator = User::query()->where('email', 'admin-session-smoke@example.test')->sole();
    app(\App\Services\StaffNotifications\StaffNotificationSubscriptions::class)->setEnabled(
        $operator, 'order.created', $argv[1] === 'subscribe-orders'
    );
    exit(0);
}
if (($argv[1] ?? null) === 'new-order') {
    $event = DB::transaction(static function () {
        $order = \App\Models\Order\Order::factory()->create();

        return app(StaffNotifications::class)->register('order.created', (string) $order->id, ['order_id' => $order->id]);
    });
    app(StaffNotifications::class)->processEvent($event->id);
    $order = \App\Models\Order\Order::findOrFail($event->payload['order_id']);
    echo json_encode(['id' => $order->id, 'number' => $order->number], JSON_THROW_ON_ERROR);
    exit(0);
}
$product = Product::query()->where('sku', 'ADMIN-SESSION-SMOKE')->sole();
$offset = (int) ($argv[1] ?? 0);
$count = (int) ($argv[2] ?? 0);
if ($offset < 1 || $count < 1 || $count > 100) {
    throw new InvalidArgumentException('Некорректный диапазон тестовых уведомлений.');
}
// Один момент для всех уведомлений проверяет переход по составному курсору.
\Illuminate\Support\Facades\Date::setTestNow(now()->startOfSecond());
$writer = $app->make(StaffNotifications::class);
for ($n = $offset; $n < $offset + $count; $n++) {
    $event = $writer->register('staff.center-browser', (string) $n, ['product' => $product->id, 'number' => $n]);
    $writer->processEvent($event->id);
}
