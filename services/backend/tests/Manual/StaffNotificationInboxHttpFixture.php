<?php

use App\Models\User;
use App\Services\StaffNotifications\BatchAuthorizesStaffNotifications;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

if (getenv('STAFF_INBOX_HTTP_PROFILE') !== '1' || getenv('APP_ENV') !== 'testing'
    || getenv('APP_URL') !== 'http://127.0.0.1:19847' || getenv('DB_CONNECTION') !== 'mysql'
    || getenv('DB_HOST') !== '127.0.0.1' || getenv('DB_DATABASE') !== 'activity_audit_ci'
    || getenv('SESSION_DRIVER') !== 'database' || getenv('CACHE_STORE') !== 'database') {
    throw new RuntimeException('Профиль HTTP допускается только на изолированной MySQL CI.');
}

require __DIR__.'/../../vendor/autoload.php';

final class StaffInboxHttpProfileEvent implements BatchAuthorizesStaffNotifications
{
    public const CODE = 'staff.inbox-http-profile';
    public const PERMISSION = 'staff.inbox-http-profile-sensitive';

    public function code(): string { return self::CODE; }
    public function definition(): array { return ['title' => 'Тест', 'description' => 'Тест', 'category' => 'Тест', 'channels' => []]; }
    public function payload(array $input): array { return $input; }
    public function recipients(array $payload): iterable { return []; }
    public function allows(User $user, array $payload): bool
    {
        return ! $payload['sensitive'] || $user->hasPermissionTo(self::PERMISSION);
    }
    public function message(array $payload): array { return ['title' => 'Тест', 'body' => 'Тест']; }
    public function allowedEventIds(User $user, Collection $events): array
    {
        $sensitive = $user->hasPermissionTo(self::PERMISSION);

        return $events->filter(fn ($row) => $sensitive || ! $row->payload['sensitive'])
            ->keys()->map(fn ($id) => (int) $id)->values()->all();
    }
}

$app = require __DIR__.'/../../bootstrap/app.php';
$app->booted(fn () => config(['staff_notifications.events' => [StaffInboxHttpProfileEvent::CODE => StaffInboxHttpProfileEvent::class]]));

if (PHP_SAPI === 'cli-server') {
    $started = hrtime(true);
    $request = Request::capture();
    if (! in_array($request->path(), ['up', 'office/staff-notifications/unread', 'office/editing-presence'], true)) {
        http_response_code(404);

        return;
    }
    $app->instance('request', $request);
    $kernel = $app->make(HttpKernel::class);
    $kernel->bootstrap();
    // Count SQL across the actual route/middleware once the application has bootstrapped.
    $queryCount = $lockQueries = 0;
    DB::listen(static function ($query) use (&$queryCount, &$lockQueries): void {
        $queryCount++;
        $lockQueries += (int) str_contains($query->sql, 'cache_locks');
    });
    $response = $kernel->handle($request);
    $response->headers->set('X-Staff-Profile-Queries', (string) $queryCount);
    $response->headers->set('X-Staff-Profile-Lock-Queries', (string) $lockQueries);
    $response->headers->set('X-Staff-Profile-Worker', (string) getmypid());
    $response->headers->set('X-Staff-Profile-Start', (string) $started);
    $response->headers->set('X-Staff-Profile-Finish', (string) hrtime(true));
    $response->send();
    $kernel->terminate($request, $response);

    return;
}

$app->make(ConsoleKernel::class)->bootstrap();
set_exception_handler(static function (Throwable $failure): never {
    // Не выводим SQL bindings или cookie/ID синтетических сессий.
    fwrite(STDERR, 'Не удалось подготовить профиль HTTP: '.$failure::class.PHP_EOL);
    exit(1);
});

function profileSeed(Role $role, string $kind, int $size): array
{
    $cookie = (string) config('session.cookie');
    $encrypter = app('encrypter');
    $session = app('session')->driver();
    $guardKey = auth()->guard('web')->getName();
    $actors = $credentials = [];
    for ($i = 1; $i <= 10; $i++) {
        $actor = User::factory()->create(['email' => "staff-profile-{$kind}-{$i}@example.test"])->assignRole($role);
        $actors[] = $actor;
        $session->flush();
        $session->migrate();
        $session->start();
        $session->regenerateToken();
        $session->put($guardKey, $actor->getAuthIdentifier());
        $session->save();
        $credentials[] = ['actor' => $actor->id, 'cookie' => $cookie.'='.rawurlencode($encrypter->encryptString(
            CookieValuePrefix::create($cookie, $encrypter->getKey()).$session->getId(),
        )), 'csrf' => $session->token(), 'session' => $session->getId()];
    }

    $now = now()->subDay();
    foreach (array_chunk(range(1, $size), 800) as $numbers) {
        $events = $notifications = [];
        foreach ($numbers as $number) {
            $events[] = ['event_key' => "staff-http:{$kind}:{$number}", 'type' => StaffInboxHttpProfileEvent::CODE,
                'payload' => json_encode(['sensitive' => $kind === 'large' && $number > $size / 4], JSON_THROW_ON_ERROR),
                'available_at' => $now, 'processed_at' => $now];
        }
        DB::table('staff_notification_events')->insert($events);
        $ids = DB::table('staff_notification_events')->whereIn('event_key', array_column($events, 'event_key'))->pluck('id', 'event_key');
        foreach ($numbers as $number) {
            foreach ($actors as $actor) {
                $notifications[] = ['id' => (string) Str::uuid(), 'type' => StaffInboxHttpProfileEvent::CODE,
                    'notifiable_id' => $actor->id, 'notifiable_type' => $actor->getMorphClass(),
                    'staff_event_id' => $ids["staff-http:{$kind}:{$number}"],
                    'data' => json_encode(['format' => 'filament', 'title' => 'Тест', 'body' => 'Тест профиля HTTP'], JSON_THROW_ON_ERROR),
                    'created_at' => $now->copy()->addSeconds(intdiv($number, 10)), 'updated_at' => $now, 'read_at' => null];
                if (count($notifications) === 800) {
                    DB::table('notifications')->insert($notifications);
                    $notifications = [];
                }
            }
        }
        if ($notifications !== []) {
            DB::table('notifications')->insert($notifications);
        }
    }

    return $credentials;
}

$action = $argv[1] ?? '';
if ($action === 'seed') {
    $role = Role::findOrCreate('super_admin', 'web');
    Permission::findOrCreate(StaffInboxHttpProfileEvent::PERMISSION, 'web');
    echo json_encode(['mysql' => DB::selectOne('SELECT VERSION() AS version')->version,
        'ordinary' => profileSeed($role, 'ordinary', 100),
        'large' => profileSeed($role, 'large', 10000)], JSON_THROW_ON_ERROR).PHP_EOL;
} elseif (in_array($action, ['sparse', 'heavy', 'revoked'], true)) {
    $role = Role::findByName('super_admin', 'web');
    $events = DB::table('staff_notification_events')->where('event_key', 'like', 'staff-http:large:%');
    $notifications = DB::table('notifications')->whereIn('staff_event_id', (clone $events)->select('id'));
    if ($action === 'sparse') {
        $role->givePermissionTo(StaffInboxHttpProfileEvent::PERMISSION);
        $notifications->update(['read_at' => now()]);
        $unread = (clone $events)->orderBy('id')->limit(20)->pluck('id');
        DB::table('notifications')->whereIn('staff_event_id', $unread)->update(['read_at' => null]);
    } elseif ($action === 'heavy') {
        $role->givePermissionTo(StaffInboxHttpProfileEvent::PERMISSION);
        $notifications->whereNotNull('read_at')->update(['read_at' => null]);
    } else {
        $role->revokePermissionTo(StaffInboxHttpProfileEvent::PERMISSION);
    }
} elseif ($action === 'hold' || $action === 'verify-write') {
    $id = trim((string) fgets(STDIN));
    if ($action === 'verify-write') {
        if (! Str::isUuid($id)) {
            throw new InvalidArgumentException('Неверное тестовое окно.');
        }
        echo DB::table('admin_panel_presence')->where('window_id', $id)->where('page_kind', 'dashboard')->count().PHP_EOL;
    } else {
        if (! preg_match('/\A[a-zA-Z0-9]{40}\z/', $id)) {
            throw new InvalidArgumentException('Неверная тестовая сессия.');
        }
        $lock = Cache::lock('session:'.$id, 15);
        if (! $lock->get()) {
            throw new RuntimeException('Не удалось получить контрольную блокировку.');
        }
        try {
            echo "READY\n";
            fflush(STDOUT);
            fgets(STDIN);
        } finally {
            $lock->release();
        }
    }
} else {
    throw new InvalidArgumentException('Неизвестный шаг профиля.');
}
