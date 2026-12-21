<?php

use App\Filament\Resources\Products\ProductResource;
use App\Models\Product\Product;
use App\Models\User;
use App\Services\StaffNotifications\LinksStaffNotificationTarget;
use App\Services\StaffNotifications\StaffNotificationTarget;
use App\Services\StaffNotifications\StaffNotifications;
use Illuminate\Contracts\Console\Kernel;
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
    $app->booted($register);
    $app->handleRequest(Request::capture());
    return true;
}

$app->make(Kernel::class)->bootstrap();
$register();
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
