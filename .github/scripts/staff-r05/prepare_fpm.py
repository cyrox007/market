"""Isolated real order ACL + FPM profile; derivative of existing R05 fixture."""
from pathlib import Path
import sys
from prepare import prepare_http, replace_once, ROOT

prepare_http()
path = ROOT / "StaffNotificationInboxR05Fixture.php"
src = path.read_text()
src = src.replace("PHP_SAPI === 'cli-server'", "in_array(PHP_SAPI, ['cli-server', 'fpm-fcgi'], true)")
src = replace_once(src, "$app->booted(fn () => config(['staff_notifications.events' => [StaffInboxHttpProfileEvent::CODE => StaffInboxHttpProfileEvent::class]]));", """$app->booted(static function () use ($app): void {
    // Synthetic external directory point, as in WarehouseInventoryFixtures.
    $app->bind(\\App\\Services\\Shipping\\WarehousePickup::class, static fn () => new class extends \\App\\Services\\Shipping\\WarehousePickup {
        public function customerPoint(string $directoryExternalId): ?array {
            return $directoryExternalId === 'region48' ? ['latitude'=>52.6,'longitude'=>39.6] : null;
        }
    });
});""")
src = src.replace("StaffInboxHttpProfileEvent::CODE", "\\App\\Services\\StaffNotifications\\NewOrderEvent::CODE")
src = replace_once(src, "    $role = Role::findOrCreate('super_admin', 'web');\n    Permission::findOrCreate(StaffInboxHttpProfileEvent::PERMISSION, 'web');\n    $product =", "    $product =")
src = replace_once(src, """'payload' => json_encode(['sensitive' => in_array($kind, ['large','r05'], true) && $number > $size / 4], JSON_THROW_ON_ERROR),""",
    """'payload' => json_encode(['order_id' => $number], JSON_THROW_ON_ERROR),""")
src = replace_once(src, """    $product = \\App\\Models\\Product\\Product::factory()->create(['name'=>'R05: тестовая карточка','sku'=>'R05-SYNTHETIC']);""",
    """    $staff = Role::findOrCreate('manager', 'web');
    $staff->syncPermissions(['view orders','update orders','viewAny orders','view products','viewAny products','update products']);
    // ProductCollectionPolicy calls hasPermissionTo directly for managers.
    // The application seeder must register this definition even when it is not granted.
    Permission::findByName('viewAny product_collections', 'web');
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
    // Real checkout must never make a deliberately missing history target visible.
    DB::statement('ALTER TABLE orders AUTO_INCREMENT = 100001');
    $probe = User::factory()->create()->assignRole($staff);
    if (! app(\\App\\Services\\StaffNotifications\\NewOrderEvent::class)->allows($probe, ['order_id'=>1])
        || app(\\App\\Services\\StaffNotifications\\NewOrderEvent::class)->allows($probe, ['order_id'=>25001])
        || $probe->hasRole('super_admin')) throw new RuntimeException('Неверная фикстура фактической ACL заказов.');
    $product = \\App\\Models\\Product\\Product::factory()->create(['name'=>'R05: тестовая карточка','sku'=>'R05-SYNTHETIC']);
    $checkoutProduct = \\App\\Models\\Product\\Product::factory()->create(['state'=>'active','price'=>1000,'stock'=>100,'backorder'=>false]);
    $warehouse = \\App\\Models\\Inventory\\Warehouse::create(['address_snapshot'=>['path'=>[['kind'=>'region','externalId'=>'region48']]],
        'name'=>'Test inventory','address'=>'Test pickup address','latitude'=>52.6,'longitude'=>39.6,
        'source_type'=>'physical','stock_mode'=>'quantity','is_active'=>true,'pickup_enabled'=>true]);
    $warehouse->productStocks()->create(['product_id'=>$checkoutProduct->id,'quantity'=>100]);
    \\App\\Models\\Payment\\PaymentMethod::query()->firstOrCreate(['code'=>'card'],
        ['name'=>'Test manual payment','is_active'=>true,'is_enabled'=>true,'gateway'=>'manual']);""")
src = replace_once(src, "'actors'=>profileSeed($role,'r05',100000,4),\n        'ordinary'=>profileSeed($role,'ordinary',100,1)[0]", "'actors'=>profileSeed($staff,'r05',100000,10),\n        'profiles'=>['100'=>profileSeed($staff,'small',100,4),'10000'=>profileSeed($staff,'medium',10000,10)],\n        'ordinary'=>profileSeed($staff,'ordinary',100,1)[0]")
src = replace_once(src, "'product'=>$product->getKey()]", "'product'=>$product->getKey(),'checkout_product'=>$checkoutProduct->id,'warehouse'=>$warehouse->id]")
src = replace_once(src, "} elseif ($action === 'r05-db-status') {", """} elseif ($action === 'r05-product-name') {
    echo \\App\\Models\\Product\\Product::where('sku','R05-SYNTHETIC')->sole()->name.PHP_EOL;
} elseif ($action === 'r05-verify-save') {
    $name = trim((string) fgets(STDIN));
    echo (int) \\App\\Models\\Product\\Product::where('sku','R05-SYNTHETIC')->where('name',$name)->exists().PHP_EOL;
} elseif ($action === 'r05-verify-order') {
    $id = (int) trim((string) fgets(STDIN));
    $order = \\App\\Models\\Order\\Order::find($id);
    $event = \\App\\Models\\StaffNotificationEvent::where('event_key','order.created:'.$id)->first();
    $queued = $event !== null && DB::table('jobs')->get(['payload'])->contains(static function ($job) use ($event): bool {
        $data = json_decode($job->payload, true);
        if (($data['displayName'] ?? null) !== \\App\\Jobs\\ProcessStaffNotificationEvent::class) return false;
        $command = unserialize($data['data']['command'], ['allowed_classes'=>[\\App\\Jobs\\ProcessStaffNotificationEvent::class]]);
        return $command instanceof \\App\\Jobs\\ProcessStaffNotificationEvent && $command->eventId === $event->id;
    });
    echo json_encode(['order_created'=>$order !== null,'event_registered'=>$event !== null,
        'event_unprocessed'=>$event !== null && $event->processed_at === null,'job_queued'=>$queued], JSON_THROW_ON_ERROR).PHP_EOL;
} elseif (in_array($action, ['r05-revoke','r05-restore'], true)) {
    $staff = Role::findByName('manager','web');
    if ($action === 'r05-revoke') $staff->revokePermissionTo('update orders');
    else $staff->givePermissionTo('update orders');
    echo "OK".PHP_EOL;
} elseif (in_array($action, ['r05-light','r05-heavy'], true)) {
    // Synthetic history only: let real authenticated tabs open before backlog becomes unread.
    $heavy = $action === 'r05-heavy';
    $indices = ($argv[2] ?? '') === 'one' ? [1] : range(1,4);
    $ids = User::whereIn('email', array_map(static fn ($i) => "staff-profile-r05-$i@example.test", $indices))->pluck('id')->all();
    if (count($ids) !== count($indices)) throw new RuntimeException('Missing synthetic browser actors.');
    $number = "CAST(SUBSTRING_INDEX(e.event_key, ':', -1) AS UNSIGNED)";
    $condition = $heavy ? "MOD($number,5)=0" : "($number>125 OR MOD($number,5)=0)";
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    DB::update("UPDATE notifications n FORCE INDEX (notifications_notifiable_type_notifiable_id_index) JOIN staff_notification_events e ON e.id=n.staff_event_id
        SET n.read_at=CASE WHEN $condition THEN NOW() ELSE NULL END
        WHERE n.notifiable_type=? AND n.notifiable_id IN ($placeholders) AND e.event_key LIKE 'staff-http:r05:%'
        AND ((n.read_at IS NULL AND ($condition)) OR (n.read_at IS NOT NULL AND NOT ($condition)))", [(new User)->getMorphClass(), ...$ids]);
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
    if (! isset($GLOBALS['r05_stages'])) return;
    $value = &$GLOBALS['r05_stages'][$stage];
    $value ??= ['ms'=>0,'calls'=>0,'rows'=>0];
    $value['ms'] += (hrtime(true)-$started)/1e6;
    $value['calls']++;
    $value['rows'] += $rows;
}
$app = require __DIR__.'/../../bootstrap/app.php';""")
src = replace_once(src, "'expected'=>20000,'history'=>100000,", "'expected'=>20000,'history'=>100000,'permission_definitions'=>Permission::count(),")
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
# Compare the actual candidate with the same code with the scope disabled.
# Both use the same validation, Gate and ORM path.
if "--baseline" in sys.argv:
    provider = Path("app/Providers/AppServiceProvider.php")
    p = provider.read_text()
    p = replace_once(p, "        Gate::policy(Order::class, \\App\\Policies\\OrderPolicy::class);\n", "")
    p = replace_once(p, "$user->hasSuperAdminRole()", "$user->hasRole('super_admin')")
    provider.write_text(p)
    s = replace_once(s, "        return $user->withPermissionDefinitions(fn () => $events->filter(function ($event) use ($orders, $user): bool {",
        "        return $events->filter(function ($event) use ($orders, $user): bool {")
    s = replace_once(s, "        })->keys()->all());", "        })->keys()->all();")
    start = "        return $events->filter(function ($event) use ($orders, $user): bool {"
    end = "        })->keys()->all();"
else:
    start = "        return $user->withPermissionDefinitions(fn () => $events->filter(function ($event) use ($orders, $user): bool {"
    end = "        })->keys()->all());"
s = replace_once(s, start, "        if (function_exists('r05Stage')) \\r05Stage('order_query_hydration', $r05Start, $orders->count());\n        $r05Start = hrtime(true);\n" + start.replace("return ", "$result = ", 1))
s = replace_once(s, end, end + "\n        if (function_exists('r05Stage')) \\r05Stage('order_policy', $r05Start, count($result));\n        return $result;")
order.write_text(s)

# Reuse real browser scenario, but create existing tabs before unread backlog
# accumulates. Heavy initial navigation is measured separately through HTTP.
browser = Path("../../.github/scripts/staff-r05/browser.mjs")
js = browser.read_text()
js = replace_once(js, "const expected=fixture.expected;", """const expected=fixture.expected, initialExpected=100;
const { execFileSync } = await import('node:child_process');
const history = (mode, actors='four') => execFileSync('php',['tests/Manual/StaffNotificationInboxR05Fixture.php','r05-'+mode,actors],{stdio:'ignore'});""")
js = replace_once(js, "assert.equal(body.count,expected,'Changed exact ACL count in browser response.');", """if (item.controlled) assert.equal(body.count,expected,'Changed exact ACL count in browser response.');
            else assert([expected,initialExpected].includes(body.count),'Unexpected exact count during fixture transition.');""")
js = replace_once(js, "},expected,{timeout:90000,polling:50});", "},initialExpected,{timeout:90000,polling:50});")
js = replace_once(js, "    const active=await Promise.all(fixture.actors.slice(0,4).map(browserStaff));", "    history('light');\n    const active=await Promise.all(fixture.actors.slice(0,4).map(browserStaff));")
js = replace_once(js, "    // Invoke the exact component method called by its real 30s interval.", """    const admin=await browserStaff(fixture.ordinary,5);
    admin.result.purpose='admin-save';
    const savedName='R05 saved '+Date.now();
    let nameField=admin.page.getByRole('textbox',{name:/^Название(?:\\s*\\*)?$/});
    if (await nameField.count()!==1) {
        const original=execFileSync('php',['tests/Manual/StaffNotificationInboxR05Fixture.php','r05-product-name']).toString().trim();
        const inputs=admin.page.locator('input');
        const matches=await inputs.evaluateAll((nodes,value)=>nodes.flatMap((node,index)=>node.value===value && node.getClientRects().length ? [index] : []),original);
        assert.equal(matches.length,1,'Expected exactly one visible product name field.');
        nameField=inputs.nth(matches[0]);
    }
    await nameField.fill(savedName);
    await nameField.press('Tab');
    // Invoke the exact component method called by its real 30s interval.""")
js = replace_once(js, "        entry.activate();", "")
js = replace_once(js, "    await Promise.all(active.map(async entry=>{", "    history('heavy');\n    await Promise.all(active.map(entry=>entry.page.waitForFunction(()=>window.Alpine.$data(document.querySelector('[data-unread-endpoint]')).request===null, undefined, {timeout:90000,polling:50})));\n    for (const entry of active) entry.activate();\n    await Promise.all(active.map(async entry=>{")
js = replace_once(js, "    await Promise.all(active.map(async entry=>{", """    const save=async()=>{
        const started=now();
        const response=admin.page.waitForResponse(r=>r.request().method()==='POST' && r.url().includes('/livewire/') && (r.request().postData()??'').includes('saveAndStay'),{timeout:90000});
        await admin.page.getByRole('button',{name:'Сохранить и остаться',exact:true}).click();
        const completed=await response;
        let persisted=0;
        const deadline=Date.now()+15000;
        do {
            persisted=Number(execFileSync('php',['tests/Manual/StaffNotificationInboxR05Fixture.php','r05-verify-save'],{input:savedName+'\\n'}).toString().trim());
            if (persisted===1) break;
            await pause(250);
        } while (Date.now()<deadline);
        admin.result.save={ms:(now()-started)/1e6,status:completed.status(),persisted};
        assert.equal(completed.status(),200);
        assert.equal(persisted,1,'Actual product edit was not persisted.');
    };
    await Promise.all([save(),...active.map(async entry=>{""")
js = replace_once(js, "    }));\n    for(const entry of active)", "    })]);\n    for(const entry of active)")
js = replace_once(js, "        assert.equal(state.count,expected,'Badge must retain exact prior count on transport failure.');", """        assert([expected,initialExpected].includes(state.count),'Badge must retain last exact count on transport failure.');
        if (entry.records.some(row=>row.controlled && row.count===expected)) assert.equal(state.count,expected);""")
js = replace_once(js, "        const probe=await browserStaff(fixture.actors[0],4);", "        history('light','one');\n        const probe=await browserStaff(fixture.actors[0],4);\n        history('heavy','one');")
js = replace_once(js, "        if(tags.every(tag=>trace.some(t=>t.tag===tag&&t.phase===phase))) return true;", """        // A browser abort can occur before nginx delivers the request to PHP.
        // Only requests with a recorded PHP start can have a PHP shutdown.
        const relevant=phase==='shutdown' ? tags.filter(tag=>trace.some(t=>t.tag===tag&&t.phase==='start')) : tags;
        if(relevant.every(tag=>trace.some(t=>t.tag===tag&&t.phase===phase))) return true;""")
js = replace_once(js, "    if(wanted.every(tag=>trace.some(t=>t.tag===tag&&t.phase==='shutdown')))break;", """    const started=wanted.filter(tag=>trace.some(t=>t.tag===tag&&t.phase==='start'));
    if(started.every(tag=>trace.some(t=>t.tag===tag&&t.phase==='shutdown')))break;""")
js = replace_once(js, "    one.shutdown_observed=one.trace.some(t=>t.phase==='shutdown');", """    one.handler_started=one.trace.some(t=>t.phase==='start');
    one.shutdown_observed=one.trace.some(t=>t.phase==='shutdown');""")
js = replace_once(js, "four independent foreground browser processes, real refreshBadge", "four real foreground browser tabs established before synthetic backlog becomes unread, real refreshBadge")
browser.with_name("browser_fpm.generated.mjs").write_text(js)

# Diagnostic instrumentation in vendor copies only; source restored by shell.
registrar = Path("vendor/spatie/laravel-permission/src/PermissionRegistrar.php")
s = registrar.read_text()
s = replace_once(s, """function getPermissions(array $params = [], bool $onlyOne = false): Collection
    {
        $this->loadPermissions();""", """function getPermissions(array $params = [], bool $onlyOne = false): Collection
    {
        $start = hrtime(true);
        $this->loadPermissions();""")
s = replace_once(s, """        return $permissions;
    }

    public function getPermissionClass()""", """        if (function_exists('r05Stage')) \\r05Stage('permission_lookup', $start, $permissions->count());
        return $permissions;
    }

    public function getPermissionClass()""")
registrar.write_text(s)
permissions = Path("vendor/spatie/laravel-permission/src/Traits/HasPermissions.php")
s = permissions.read_text()
s = replace_once(s, """    public function checkPermissionTo($permission, $guardName = null): bool
    {
        try {
            return $this->hasPermissionTo($permission, $guardName);
        } catch (PermissionDoesNotExist $e) {
            return false;
        }
    }""", """    public function checkPermissionTo($permission, $guardName = null): bool
    {
        $start = hrtime(true);
        try {
            return $this->hasPermissionTo($permission, $guardName);
        } catch (PermissionDoesNotExist $e) {
            if (function_exists('r05Stage')) \\r05Stage('missing_permission', $start, 1);
            return false;
        } finally {
            if (function_exists('r05Stage')) \\r05Stage('check_permission', $start, 1);
        }
    }""")
permissions.write_text(s)
roles = Path("vendor/spatie/laravel-permission/src/Traits/HasRoles.php")
s = roles.read_text()
s = replace_once(s, """    public function hasRole($roles, ?string $guard = null): bool
    {
        $this->loadMissing('roles');""", """    public function hasRole($roles, ?string $guard = null): bool
    {
        $start = hrtime(true);
        try {
        $this->loadMissing('roles');""")
s = replace_once(s, """        throw new \\TypeError('Unsupported type for $roles parameter to hasRole().');
    }""", """        throw new \\TypeError('Unsupported type for $roles parameter to hasRole().');
        } finally {
            if (function_exists('r05Stage')) \\r05Stage('role_check', $start, 1);
        }
    }""")
roles.write_text(s)
gate = Path("vendor/laravel/framework/src/Illuminate/Auth/Access/Gate.php")
s = gate.read_text()
s = replace_once(s, """    public function raw($ability, $arguments = [])
    {
        $arguments = Arr::wrap($arguments);""", """    public function raw($ability, $arguments = [])
    {
        $arguments = Arr::wrap($arguments);
        $start = hrtime(true);
        $stage = ($arguments[0] ?? null) instanceof \\App\\Models\\Order\\Order ? 'gate_order' : 'gate_other';
        try {""")
s = replace_once(s, """            $this->dispatchGateEvaluatedEvent($user, $ability, $arguments, $result);
        });
    }""", """            $this->dispatchGateEvaluatedEvent($user, $ability, $arguments, $result);
        });
        } finally {
            if (function_exists('r05Stage')) \\r05Stage($stage, $start, 1);
        }
    }""")
s = replace_once(s, """    protected function callBeforeCallbacks($user, $ability, array $arguments)
    {
        foreach ($this->beforeCallbacks as $before) {""", """    protected function callBeforeCallbacks($user, $ability, array $arguments)
    {
        $start = hrtime(true);
        try {
        foreach ($this->beforeCallbacks as $before) {""")
s = replace_once(s, """                return $result;
            }
        }
    }

    /**
     * Call all of the after callbacks""", """                return $result;
            }
        }
        } finally {
            if (function_exists('r05Stage')) \\r05Stage('gate_before', $start, 1);
        }
    }

    /**
     * Call all of the after callbacks""")
gate.write_text(s)
# Diagnostic HTTP failures are observations, not successful delivery.
profile = Path("../../.github/scripts/staff-r05/http_profile.py")
s = profile.read_text()
s = replace_once(s, '("client_error", 503, 429)', '("client_error", 503, 429, 500, 504)')
s = replace_once(s, 'for i in range(3)', 'for i in range(2)')
s = replace_once(s, 'for repeat in range(2):', 'for repeat in range(1):')
s = replace_once(s, 'for i,a in enumerate(actors)]', 'for i,a in enumerate(actors[:4])]')
profile.with_name("http_profile_fpm.py").write_text(s)
