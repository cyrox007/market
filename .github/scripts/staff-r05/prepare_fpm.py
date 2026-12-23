"""Isolated real order ACL + FPM profile; derivative of existing R05 fixture."""
from pathlib import Path
import sys
from prepare import prepare_http, replace_once, ROOT

prepare_http()
path = ROOT / "StaffNotificationInboxR05Fixture.php"
src = path.read_text()
src = src.replace("PHP_SAPI === 'cli-server'", "in_array(PHP_SAPI, ['cli-server', 'fpm-fcgi'], true)")
src = replace_once(src, "$app->booted(fn () => config(['staff_notifications.events' => [StaffInboxHttpProfileEvent::CODE => StaffInboxHttpProfileEvent::class]]));", "")
src = src.replace("StaffInboxHttpProfileEvent::CODE", "\\App\\Services\\StaffNotifications\\NewOrderEvent::CODE")
src = replace_once(src, """'payload' => json_encode(['sensitive' => in_array($kind, ['large','r05'], true) && $number > $size / 4], JSON_THROW_ON_ERROR),""",
    """'payload' => json_encode(['order_id' => $number], JSON_THROW_ON_ERROR),""")
src = replace_once(src, """    $product = \\App\\Models\\Product\\Product::factory()->create(['name'=>'R05: тестовая карточка','sku'=>'R05-SYNTHETIC']);""",
    """    $staff = Role::findOrCreate('manager', 'web');
    foreach (['view orders','update orders','viewAny orders','view products','viewAny products','update products'] as $permission) {
        $staff->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }
    $buyer = User::factory()->create(['email'=>'r05-buyer@example.test']);
    // Explicitly synthetic fixture; deleted/missing orders remain in historical events.
    $stamp = now()->subDay();
    foreach (array_chunk(range(1,25000),500) as $numbers) {
        DB::table('orders')->insert(array_map(static fn ($n) => [
            'id'=>$n,'number'=>'R05-'.$n,'user_id'=>$buyer->id,'status'=>'new',
            'contact_name'=>'Тест','contact_phone'=>'+70000000000','contact_email'=>'synthetic@example.test',
            'created_at'=>$stamp,'updated_at'=>$stamp,
        ],$numbers));
    }
    $probe = User::factory()->create()->assignRole($staff);
    if (! app(\\App\\Services\\StaffNotifications\\NewOrderEvent::class)->allows($probe, ['order_id'=>1])
        || app(\\App\\Services\\StaffNotifications\\NewOrderEvent::class)->allows($probe, ['order_id'=>25001])
        || $probe->hasRole('super_admin')) throw new RuntimeException('Неверная фикстура фактической ACL заказов.');
    $product = \\App\\Models\\Product\\Product::factory()->create(['name'=>'R05: тестовая карточка','sku'=>'R05-SYNTHETIC']);""")
src = replace_once(src, "'actors'=>profileSeed($role,'r05',100000,4)", "'actors'=>profileSeed($staff,'r05',100000,4)")
src = replace_once(src, "} elseif ($action === 'r05-db-status') {", """} elseif (in_array($action, ['r05-revoke','r05-restore'], true)) {
    $staff = Role::findByName('manager','web');
    if ($action === 'r05-revoke') $staff->revokePermissionTo('update orders');
    else $staff->givePermissionTo('update orders');
    echo "OK".PHP_EOL;
} elseif (in_array($action, ['r05-light','r05-heavy'], true)) {
    // Synthetic history only: let real authenticated tabs open before backlog becomes unread.
    $heavy = $action === 'r05-heavy';
    $number = "CAST(SUBSTRING_INDEX(e.event_key, ':', -1) AS UNSIGNED)";
    $condition = $heavy ? "MOD($number,5)=0" : "($number>125 OR MOD($number,5)=0)";
    DB::update("UPDATE notifications n JOIN staff_notification_events e ON e.id=n.staff_event_id SET n.read_at=CASE WHEN $condition THEN NOW() ELSE NULL END WHERE e.event_key LIKE 'staff-http:r05:%'");
    echo "OK".PHP_EOL;
} elseif ($action === 'r05-db-status') {""")
# Per-request totals only; no payload/bindings/credentials.
src = replace_once(src, "    $response = $kernel->handle($request);", """    $GLOBALS['r05_stages'] = [];
    // Only exception class, basename, line and numeric code; never message or context.
    \\Illuminate\\Support\\Facades\\Log::listen(static function ($entry) use ($trace): void {
        $error = $entry->context['exception'] ?? null;
        if ($error instanceof Throwable) $trace('exception', ['class'=>$error::class,
            'file'=>basename($error->getFile()),'line'=>$error->getLine(),'code'=>(int)$error->getCode()]);
    });
    register_shutdown_function(static function () use ($trace): void {
        $error = error_get_last();
        if ($error && in_array($error['type'], [E_ERROR,E_PARSE,E_CORE_ERROR,E_COMPILE_ERROR,E_USER_ERROR], true))
            $trace('fatal', ['type'=>$error['type'],'file'=>basename($error['file']),'line'=>$error['line']]);
    });
    $cpuBefore = getrusage();
    $response = $kernel->handle($request);
    $cpuAfter = getrusage();""")
src = replace_once(src, "'sql_ms'=>$sqlMs,'handle_ms'=>($finished-$started)/1e6];",
    """'sql_ms'=>$sqlMs,'handle_ms'=>($finished-$started)/1e6,
        'stages'=>$GLOBALS['r05_stages'],'peak_bytes'=>memory_get_peak_usage(true),
        'cpu_ms'=>($cpuAfter['ru_utime.tv_sec']-$cpuBefore['ru_utime.tv_sec']+$cpuAfter['ru_stime.tv_sec']-$cpuBefore['ru_stime.tv_sec'])*1000
            +($cpuAfter['ru_utime.tv_usec']-$cpuBefore['ru_utime.tv_usec']+$cpuAfter['ru_stime.tv_usec']-$cpuBefore['ru_stime.tv_usec'])/1000];""")
src = replace_once(src, "$app = require __DIR__.'/../../bootstrap/app.php';", """function r05Stage(string $stage, int $started, int $rows): void {
    $value = &$GLOBALS['r05_stages'][$stage];
    $value ??= ['ms'=>0,'calls'=>0,'rows'=>0];
    $value['ms'] += (hrtime(true)-$started)/1e6;
    $value['calls']++;
    $value['rows'] += $rows;
}
$app = require __DIR__.'/../../bootstrap/app.php';""")
path.write_text(src)
inbox = Path("app/Services/StaffNotifications/StaffNotificationInbox.php")
s = inbox.read_text()
s = replace_once(s, "$batch = $page->limit(self::BATCH_SIZE)->get();", """$r05Start = hrtime(true);
            $batch = $page->limit(self::BATCH_SIZE)->get();
            if (function_exists('r05Stage')) \\r05Stage('range_query', $r05Start, $batch->count());""")
s = replace_once(s, "            if ($joinedCount) {\n                // Те же модели", "            $r05Start = hrtime(true);\n            if ($joinedCount) {\n                // Те же модели")
s = replace_once(s, "            if ($refreshRecipient) {", "            if (function_exists('r05Stage')) \\r05Stage('events_hydration', $r05Start, $events->count());\n            if ($refreshRecipient) {")
s = replace_once(s, "$allowed = $this->access->allowedEventIdSet($events, $recipient);", """$r05Start = hrtime(true);
            $allowed = $this->access->allowedEventIdSet($events, $recipient);
            if (function_exists('r05Stage')) \\r05Stage('acl_total', $r05Start, $events->count());
            $r05Start = hrtime(true);""")
s = replace_once(s, "            yield $visible;", "            if (function_exists('r05Stage')) \\r05Stage('visible_filter', $r05Start, count($visible));\n            yield $visible;")
inbox.write_text(s)
order = Path("app/Services/StaffNotifications/NewOrderEvent.php")
s = order.read_text()
s = replace_once(s, "$ids = $events->map(", "$r05Start = hrtime(true);\n        $ids = $events->map(")
s = replace_once(s, "        $orders = self::orderScope()", "        if (function_exists('r05Stage')) \\r05Stage('order_payload_ids', $r05Start, $ids->count());\n        $r05Start = hrtime(true);\n        $orders = self::orderScope()")
s = replace_once(s, "        return $events->filter(function ($event) use ($orders, $user): bool {", "        if (function_exists('r05Stage')) \\r05Stage('order_query_hydration', $r05Start, $orders->count());\n        $r05Start = hrtime(true);\n        $result = $events->filter(function ($event) use ($orders, $user): bool {")
s = replace_once(s, "        })->keys()->all();", "        })->keys()->all();\n        if (function_exists('r05Stage')) \\r05Stage('order_policy', $r05Start, count($result));\n        return $result;")
if "--gate-reuse" in sys.argv:
    # Same Gate API and per-order view/update calls; no permission-result cache.
    s = replace_once(s, "        $result = $events->filter(function ($event) use ($orders, $user): bool {",
        "        $gate = Gate::forUser($user);\n        $result = $events->filter(function ($event) use ($orders, $user, $gate): bool {")
    s = replace_once(s, "return $order !== null && $this->allowsOrder($user, $order);\n        })->keys()->all();",
        "return $order !== null && $this->allowsOrder($user, $order, $gate);\n        })->keys()->all();")
    s = replace_once(s, "private function allowsOrder(User $user, Order $order): bool\n    {\n        $gate = Gate::forUser($user);",
        "private function allowsOrder(User $user, Order $order, ?\\Illuminate\\Contracts\\Auth\\Access\\Gate $gate = null): bool\n    {\n        $gate ??= Gate::forUser($user);")
order.write_text(s)

# Reuse real browser scenario, but create existing tabs before unread backlog
# accumulates. Heavy initial navigation is measured separately through HTTP.
browser = Path("../../.github/scripts/staff-r05/browser.mjs")
js = browser.read_text()
js = replace_once(js, "const expected=fixture.expected;", """const expected=fixture.expected, initialExpected=100;
const { execFileSync } = await import('node:child_process');
const history = mode => execFileSync('php',['tests/Manual/StaffNotificationInboxR05Fixture.php','r05-'+mode],{stdio:'ignore'});""")
js = replace_once(js, "assert.equal(body.count,expected,'Changed exact ACL count in browser response.');", """if (item.controlled) assert.equal(body.count,expected,'Changed exact ACL count in browser response.');
            else assert([expected,initialExpected].includes(body.count),'Unexpected exact count during fixture transition.');""")
js = replace_once(js, "},expected,{timeout:90000,polling:50});", "},initialExpected,{timeout:90000,polling:50});")
js = replace_once(js, "    const active=await Promise.all(fixture.actors.slice(0,4).map(browserStaff));", "    history('light');\n    const active=await Promise.all(fixture.actors.slice(0,4).map(browserStaff));")
js = replace_once(js, "        entry.activate();", "")
js = replace_once(js, "    await Promise.all(active.map(async entry=>{", "    history('heavy');\n    for (const entry of active) {\n        await entry.page.waitForFunction(()=>window.Alpine.$data(document.querySelector('[data-unread-endpoint]')).request===null, undefined, {timeout:90000,polling:50});\n        entry.activate();\n    }\n    await Promise.all(active.map(async entry=>{")
js = replace_once(js, "        assert.equal(state.count,expected,'Badge must retain exact prior count on transport failure.');", """        assert([expected,initialExpected].includes(state.count),'Badge must retain last exact count on transport failure.');
        if (entry.records.some(row=>row.controlled && row.count===expected)) assert.equal(state.count,expected);""")
js = replace_once(js, "        const probe=await browserStaff(fixture.actors[0],4);", "        history('light');\n        const probe=await browserStaff(fixture.actors[0],4);\n        history('heavy');")
js = replace_once(js, "} finally {\n    await Promise.all(browserInstances.map(b=>b.close().catch(()=>{})));", "} finally {\n    await Promise.all(browserInstances.map(b=>b.close().catch(()=>{})));\n    history('heavy');")
js = replace_once(js, "four independent foreground browser processes, real refreshBadge", "four real foreground browser tabs established before synthetic backlog becomes unread, real refreshBadge")
browser.with_name("browser_fpm.generated.mjs").write_text(js)
