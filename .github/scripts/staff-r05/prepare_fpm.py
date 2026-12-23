"""Isolated real order ACL + FPM profile; derivative of existing R05 fixture."""
from pathlib import Path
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
} elseif ($action === 'r05-db-status') {""")
# Per-request totals only; no payload/bindings/credentials.
src = replace_once(src, "    $response = $kernel->handle($request);", """    $GLOBALS['r05_stages'] = [];
    $cpuBefore = getrusage();
    $response = $kernel->handle($request);
    $cpuAfter = getrusage();""")
src = replace_once(src, "'sql_ms'=>$sqlMs,'handle_ms'=>($finished-$started)/1e6];",
    """'sql_ms'=>$sqlMs,'handle_ms'=>($finished-$started)/1e6,
        'stages'=>$GLOBALS['r05_stages'],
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
order.write_text(s)
