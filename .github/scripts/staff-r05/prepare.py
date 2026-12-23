"""Prepare temporary derivatives of existing CI fixtures; only copied test code is edited."""
from pathlib import Path
import sys

ROOT = Path("services/backend/tests/Manual") if Path("services/backend/tests/Manual").is_dir() else Path("tests/Manual")

def replace_once(text, old, new):
    if text.count(old) != 1:
        raise RuntimeError("Unexpected upstream fixture: " + old[:80])
    return text.replace(old, new)

def prepare_http():
    src = (ROOT / "StaffNotificationInboxHttpFixture.php").read_text()
    src = replace_once(src, "getenv('APP_ENV') !== 'testing'", "(getenv('APP_ENV') !== 'testing' && !(PHP_SAPI === 'cli-server' && getenv('APP_ENV') === 'local'))")
    src = replace_once(src, """    $started = hrtime(true);
    $request = Request::capture();
    if (! in_array($request->path(), ['up', 'office/staff-notifications/unread', 'office/editing-presence'], true)) {
        http_response_code(404);

        return;
    }""",
"""    if (($_SERVER['REMOTE_ADDR'] ?? null) !== '127.0.0.1') {
        http_response_code(403);
        return;
    }
    $public = realpath(__DIR__.'/../../public');
    $asset = realpath($public.'/'.ltrim((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/'));
    if ($asset && str_starts_with($asset, $public.DIRECTORY_SEPARATOR) && is_file($asset) && ! str_ends_with($asset, '.php')) {
        return false;
    }
    define('LARAVEL_START', microtime(true));
    $started = hrtime(true);
    // As in the existing Chromium fixture, let real Laravel routes serve
    // all dynamically registered Livewire/Filament assets on this loopback
    // disposable database, instead of guessing version-specific JS paths.
    $request = Request::capture();""")
    src = replace_once(src, """    // Count SQL across the actual route/middleware once the application has bootstrapped.
    $queryCount = $lockQueries = 0;
    DB::listen(static function ($query) use (&$queryCount, &$lockQueries): void {
        $queryCount++;
        $lockQueries += (int) str_contains($query->sql, 'cache_locks');
    });
    $response = $kernel->handle($request);""",
"""    // Test instrumentation, no SQL bindings, notification payloads, cookies or actors in trace.
    $tag = (string) $request->header('X-Staff-R05-Request', '');
    $traceFile = (string) getenv('STAFF_R05_TRACE');
    $traced = preg_match('/\\A[a-z0-9-]{1,80}\\z/', $tag) === 1 && $traceFile !== '';
    $trace = static function (string $phase, array $fields = []) use ($traced, $traceFile, $tag, $request): void {
        if ($traced) {
            $kind = match ($request->path()) {
                'office/staff-notifications/unread' => 'poll',
                'office/editing-presence' => 'presence',
                default => 'admin',
            };
            file_put_contents($traceFile, json_encode(['tag'=>$tag,'kind'=>$kind,'phase'=>$phase,
                'pid'=>getmypid(),'ns'=>hrtime(true)]+$fields, JSON_THROW_ON_ERROR).PHP_EOL, FILE_APPEND | LOCK_EX);
        }
    };
    $handlers = static fn () => array_column(DB::select("SHOW SESSION STATUS LIKE 'Handler_read%'"), 'Value', 'Variable_name');
    $before = $traced ? $handlers() : [];
    $queryCount = $lockQueries = 0;
    $sqlMs = 0.0;
    $handled = $terminated = false;
    $trace('start', ['start_ns'=>$started]);
    register_shutdown_function(static function () use ($trace, &$handled, &$terminated): void {
        $trace('shutdown', ['handled'=>$handled,'terminated'=>$terminated,'connection_status'=>connection_status(),
            'aborted'=>connection_aborted()===1]);
    });
    DB::listen(static function ($query) use (&$queryCount, &$lockQueries, &$sqlMs): void {
        $queryCount++;
        $lockQueries += (int) str_contains($query->sql, 'cache_locks');
        $sqlMs += (float) $query->time;
    });
    $response = $kernel->handle($request);
    $handled = true;
    $finished = hrtime(true);
    $metrics = ['status'=>$response->getStatusCode(),'queries'=>$queryCount,'lock_sql'=>$lockQueries,
        'sql_ms'=>$sqlMs,'handle_ms'=>($finished-$started)/1e6];
    if ($traced) {
        $after = $handlers();
        $reads = [];
        foreach ($before as $key=>$value) $reads[$key] = (int) ($after[$key] ?? $value) - (int) $value;
        $trace('handled', $metrics+['handler_reads'=>$reads,'handle_finish_ns'=>$finished]);
    }
    // Preserve original header contract; instrumentation SHOW is excluded.
    $queryCount=$metrics['queries'];
    $lockQueries=$metrics['lock_sql'];""")
    src = replace_once(src, """    $response->send();
    $kernel->terminate($request, $response);

    return;""",
"""    $response->send();
    $kernel->terminate($request, $response);
    $terminated = true;
    $trace('terminated', ['connection_status'=>connection_status(),'aborted'=>connection_aborted()===1]);

    return;""")
    src = replace_once(src, """function profileSeed(Role $role, string $kind, int $size): array""",
                       """function profileSeed(Role $role, string $kind, int $size, int $actorCount = 10): array""")
    src = replace_once(src, "for ($i = 1; $i <= 10; $i++)", "for ($i = 1; $i <= $actorCount; $i++)")
    src = replace_once(src, "$kind === 'large' && $number > $size / 4",
                       "in_array($kind, ['large','r05'], true) && $number > $size / 4")
    src = replace_once(src, "'updated_at' => $now, 'read_at' => null];",
                       "'updated_at' => $now, 'read_at' => $kind === 'r05' && $number % 5 === 0 ? $now : null];")
    src = replace_once(src, """if ($action === 'seed') {""",
"""if ($action === 'seed-r05') {
    $role = Role::findOrCreate('super_admin', 'web');
    Permission::findOrCreate(StaffInboxHttpProfileEvent::PERMISSION, 'web');
    $product = \\App\\Models\\Product\\Product::factory()->create(['name'=>'R05: тестовая карточка','sku'=>'R05-SYNTHETIC']);
    echo json_encode(['mysql'=>DB::selectOne('SELECT VERSION() AS version')->version,
        'expected'=>20000,'history'=>100000,'actors'=>profileSeed($role,'r05',100000,4),
        'ordinary'=>profileSeed($role,'ordinary',100,1)[0],'product'=>$product->getKey()], JSON_THROW_ON_ERROR).PHP_EOL;
} elseif ($action === 'r05-db-status') {
    echo json_encode(array_column(DB::select("SHOW GLOBAL STATUS WHERE Variable_name IN ('Questions','Threads_running','Innodb_buffer_pool_reads','Innodb_buffer_pool_read_requests','Innodb_row_lock_time')"),'Value','Variable_name'), JSON_THROW_ON_ERROR).PHP_EOL;
} elseif ($action === 'seed') {""")
    (ROOT / "StaffNotificationInboxR05Fixture.php").write_text(src)

def prepare_recovery():
    src = (ROOT / "StaffNotificationRecoveryBenchmark.php").read_text()
    src = replace_once(src, """    $pendingSet = match (getenv('N06_BENCH_PENDING') ?: 'all') {
        'small' => [0,1,10,100], 'large' => [500,550], 'all' => [0,1,10,100,500,550],
        default => throw new RuntimeException('Неизвестная группа кандидатов.'),
    };""",
"""    [$pendingSet, $temperatures] = match ($size.'/'.$mode) {
        'M/redis' => [[100,550], ['cold']],
        'XL/database' => [[500], ['warm']],
        default => throw new RuntimeException('Неизвестный целевой профиль R07.'),
    };""")
    src = replace_once(src, "foreach(['cold','warm'] as $temperature)", "foreach($temperatures as $temperature)")
    (ROOT / "StaffNotificationRecoveryBenchmarkR07.php").write_text(src)

if __name__ == "__main__":
    {"http": prepare_http, "recovery": prepare_recovery}[sys.argv[1]]()
