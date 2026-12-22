<?php

use App\Models\StaffNotificationPreference;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

if (getenv('ADMIN_SESSION_BROWSER_SMOKE') !== '1' || getenv('STAFF_PREFERENCES_SMOKE') !== '1'
    || getenv('APP_ENV') !== 'local' || getenv('APP_URL') !== 'http://127.0.0.1:19845'
    || getenv('DB_CONNECTION') !== 'sqlite'
    || ! str_ends_with((string) getenv('DB_DATABASE'), '/market-admin-session-smoke.sqlite')) {
    throw new RuntimeException('N05: требуется изолированный браузерный стенд.');
}

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->afterBootstrapping(LoadConfiguration::class, static function (): void {
    config([
        'database.connections.sqlite.transaction_mode' => 'IMMEDIATE',
        'database.connections.sqlite.busy_timeout' => 5000,
    ]);
});
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $failure): never {
    fwrite(STDERR, 'N05 fixture: '.$failure::class.' at '.basename($failure->getFile()).':'.$failure->getLine().PHP_EOL);
    exit(1);
});

$first = 'admin-session-smoke@example.test';
$second = 'n05-preferences-smoke@example.test';
$operation = $argv[1] ?? '';
if ($operation === 'seed') {
    $actor = User::query()->where('email', $first)->sole();
    if (! $actor->hasRole('super_admin')) {
        throw new RuntimeException('N05: тестовый оператор должен обладать доступом к панели.');
    }
    $other = User::factory()->create(['email' => $second, 'name' => 'Сотрудник N05', 'password' => 'browser-smoke-only']);
    $other->assignRole(Role::findOrCreate('viewer', 'web'));
    foreach (['viewAny orders', 'view orders', 'update orders'] as $name) {
        $other->givePermissionTo(Permission::findOrCreate($name, 'web'));
    }
    // Между независимыми браузерными сценариями сбрасываем только настройки
    // одного ранее созданного синтетического оператора. Историю не меняем.
    StaffNotificationPreference::query()->where('user_id', $actor->id)->where('event_type', 'order.created')->delete();
    exit(0);
}
$user = User::query()->where('email', match ($argv[2] ?? '') {
    'first' => $first, 'second' => $second,
    default => throw new RuntimeException('N05: неизвестный тестовый сотрудник.'),
})->sole();
if ($operation === 'state') {
    $rows = StaffNotificationPreference::query()->where('user_id', $user->id)->where('event_type', 'order.created')
        ->get(['channel', 'enabled'])->keyBy('channel');
    echo json_encode([
        'event' => (bool) ($rows->get('*')?->enabled ?? true),
        'database' => (bool) ($rows->get('database')?->enabled ?? true),
        'mail' => (bool) ($rows->get('mail')?->enabled ?? true),
        'rows' => $rows->count(),
    ], JSON_THROW_ON_ERROR);
    exit(0);
}
if ($operation === 'revoke' || $operation === 'restore') {
    if ($user->email !== $second) {
        throw new RuntimeException('N05: отзыв только у второго тестового сотрудника.');
    }
    if ($operation === 'revoke') {
        $user->revokePermissionTo('view orders');
    } else {
        $user->givePermissionTo('view orders');
    }
    if ($user->fresh()->can('view orders') !== ($operation === 'restore') || ! $user->fresh()->can('update orders')) {
        throw new RuntimeException('N05: точечное изменение права просмотра не подтверждено.');
    }
    exit(0);
}
if ($operation === 'expire') {
    // Завершаем только точную синтетическую браузерную сессию. Cookie
    // приходит по STDIN, не выводится, не передаётся в аргументах процесса.
    try {
        $encrypted = rawurldecode(trim((string) fgets(STDIN)));
        $encrypter = app('encrypter');
        $sessionId = CookieValuePrefix::validate((string) config('session.cookie'),
            $encrypter->decryptString($encrypted), $encrypter->getAllKeys());
        if (! is_string($sessionId) || ! preg_match('/\A[a-zA-Z0-9]{40}\z/', $sessionId)
            || DB::table('sessions')->where('id', $sessionId)->where('user_id', $user->id)->delete() !== 1) {
            throw new RuntimeException('N05: не найдена тестовая сессия.');
        }
    } catch (Throwable) {
        throw new RuntimeException('N05: не удалось подтвердить сессию для проверки 401.');
    }
    exit(0);
}
throw new RuntimeException('N05: неизвестная тестовая операция.');
