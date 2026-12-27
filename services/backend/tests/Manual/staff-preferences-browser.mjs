import assert from 'node:assert/strict';
import { execFileSync, spawn } from 'node:child_process';
import { once } from 'node:events';
import { mkdirSync } from 'node:fs';

assert.equal(process.env.ADMIN_SESSION_BROWSER_SMOKE, '1');
assert.equal(process.env.STAFF_PREFERENCES_SMOKE, '1');
const origin = 'http://127.0.0.1:19845';
const target = origin + '/office/staff-notification-preferences';
const fixture = 'tests/Manual/StaffPreferenceBrowserFixture.php';
const sessionFixture = 'tests/Manual/AdminSessionBrowserFixture.php';
const artifacts = '/tmp/staff-notifications-browser';
mkdirSync(artifacts, { recursive: true });
const cli = (...args) => execFileSync('php', [fixture, ...args], { encoding: 'utf8' });
const state = actor => JSON.parse(cli('state', actor));
const expected = (event, database, mail) => ({ event, database, mail });
const assertState = (actor, values) => {
    const { rows, ...actual } = state(actor);
    assert.deepEqual(actual, values);
    return rows;
};
const selectors = {
    event: 'staff-preferences-event-order.created',
    database: 'staff-preferences-channel-order.created-database',
    mail: 'staff-preferences-channel-order.created-mail',
};
const control = (page, key) => page.getByTestId(selectors[key]);
const error = page => page.getByTestId('staff-preferences-error');
const isMutation = request => {
    if (request.method() !== 'POST' || !new URL(request.url()).pathname.includes('/livewire/update')) return false;
    try {
        return request.postDataJSON()?.components?.some(component => component.calls?.some(call =>
            ['setEvent', 'setChannel'].includes(call.method))) ?? false;
    } catch { return false; }
};
const isStatus = response => new URL(response.url()).pathname === '/office/session-status';
const pause = ms => new Promise(resolve => setTimeout(resolve, ms));
const observe = promise => promise.then(value => ({ value }), failure => ({ failure }));
const observed = async waiter => { const result = await waiter; if (result.failure) throw result.failure; return result.value; };
function deferred() {
    let resolve, reject;
    const promise = new Promise((ok, fail) => { resolve = ok; reject = fail; });
    return { promise, resolve, reject };
}
async function bounded(promise, message) {
    let timer;
    try {
        return await Promise.race([promise, new Promise((_, reject) => {
            timer = setTimeout(() => reject(new Error(message)), 12000);
        })]);
    } finally { clearTimeout(timer); }
}

cli('seed');
assert.equal(assertState('first', expected(true, true, true)), 0);
assert.equal(assertState('second', expected(true, true, true)), 0);

const { chromium } = await import(process.env.PLAYWRIGHT_MODULE);
const browser = await chromium.launch({ executablePath: process.env.CHROME_BIN });
let lockHolder;
let lockProof;
let lockExit;
const contexts = [];
const pages = [];
const traces = new WeakMap();
async function newContext(scenario, width = 1440) {
    const ctx = await browser.newContext({
        viewport: { width, height: 900 },
        extraHTTPHeaders: { 'X-Staff-Smoke-Scenario': String(scenario) },
    });
    contexts.push(ctx);
    return ctx;
}
function watch(page) {
    const writes = [];
    page.on('request', request => { if (isMutation(request)) writes.push(request); });
    return writes;
}
function boundedPush(list, entry, maximum = 36) {
    list.push(entry);
    if (list.length > maximum) list.shift();
}
function safeRequest(request) {
    const path = new URL(request.url()).pathname;
    if (path !== '/office/session-status' && !path.includes('/livewire/')) return null;
    const methods = [];
    if (request.method() === 'POST') {
        try {
            for (const component of request.postDataJSON()?.components ?? []) {
                for (const call of component.calls ?? []) {
                    if (/^[A-Za-z_][A-Za-z0-9_]{0,60}$/.test(call.method ?? '')) methods.push(call.method);
                }
            }
        } catch { /* no raw payload */ }
    }
    return { path, method: request.method(), calls: methods.slice(0, 12) };
}
function safeErrorClass(message) {
    if (/Alpine Expression Error/i.test(message)) return 'alpine-expression';
    if (/SyntaxError|Unexpected token/i.test(message)) return 'syntax';
    if (/ReferenceError|is not defined/i.test(message)) return 'reference';
    if (/TypeError|is not a function/i.test(message)) return 'type';
    if (/preflight failed/i.test(message)) return 'session-preflight';
    if (/Livewire/i.test(message)) return 'livewire';
    const http = message.match(/status of ([45]\d\d)/i);
    return http ? 'http-' + http[1] : 'other';
}
async function newPage(ctx) {
    const page = await ctx.newPage();
    page.setDefaultTimeout(12000);
    const trace = { network: [], errors: [] };
    pages.push(page);
    traces.set(page, trace);
    page.on('request', request => {
        const description = safeRequest(request);
        if (description) boundedPush(trace.network, { stage: 'request', ...description });
    });
    page.on('response', response => {
        const description = safeRequest(response.request());
        if (description) boundedPush(trace.network, { stage: 'response', ...description, status: response.status() });
    });
    page.on('requestfailed', request => {
        const description = safeRequest(request);
        const reason = request.failure()?.errorText;
        if (description) boundedPush(trace.network, { stage: 'failed', ...description,
            reason: /^net::ERR_[A-Z_]{1,60}$/.test(reason ?? '') ? reason : 'other' });
    });
    page.on('console', message => {
        if (['error', 'warning'].includes(message.type())) {
            boundedPush(trace.errors, { kind: 'console-' + message.type(), category: safeErrorClass(message.text()) }, 12);
        }
    });
    page.on('pageerror', failure => {
        boundedPush(trace.errors, { kind: 'pageerror', category: safeErrorClass(failure.message) }, 12);
    });
    await page.addInitScript(() => {
        localStorage.setItem('theme', 'light');
        window.__n05NativeEvents = [];
        for (const type of ['keydown', 'keyup', 'click']) {
            document.addEventListener(type, event => {
                const node = event.target?.closest?.('[data-testid^="staff-preferences-"]');
                const id = node?.getAttribute('data-testid');
                if (!id || !/^staff-preferences-(event|channel)-[A-Za-z0-9_.-]+$/.test(id)) return;
                const entry = {
                    id, type, trusted: event.isTrusted, active: document.activeElement === node,
                    key: event.key === ' ' || event.key === 'Spacebar' ? 'Space'
                        : ['Enter', 'Tab'].includes(event.key) ? event.key : undefined,
                    disabled: node.matches(':disabled'), focused: document.hasFocus(),
                    visibility: document.visibilityState,
                };
                queueMicrotask(() => {
                    entry.prevented = event.defaultPrevented;
                    window.__n05NativeEvents.push(entry);
                    if (window.__n05NativeEvents.length > 24) window.__n05NativeEvents.shift();
                });
            }, true);
        }
    });
    return page;
}
async function assertActionReady(page, key) {
    await page.waitForFunction(id => {
        const control = document.querySelector('[data-testid="' + id + '"]');
        let owner = control;
        while (owner && !owner.hasAttribute('wire:id')) owner = owner.parentElement;
        if (!owner || !window.Livewire) return false;
        try { return !!window.Livewire.find(owner.getAttribute('wire:id')); } catch { return false; }
    }, selectors[key]);
    const expression = await control(page, key).getAttribute('wire:click');
    const method = key === 'event' ? 'setEvent' : 'setChannel';
    assert(typeof expression === 'string' && expression.trimStart().startsWith(method + '(') && !expression.includes('@js'),
        'Нативная кнопка должна иметь скомпилированный wire:click, без литеральной Blade-директивы');
}
async function reportPage(page) {
    const trace = traces.get(page);
    try {
        const dom = await page.evaluate(ids => {
            const controls = Object.entries(ids).map(([key, id]) => {
                const node = document.querySelector('[data-testid="' + id + '"]');
                if (!node) return { key, present: false };
                let owner = node;
                while (owner && !owner.hasAttribute('wire:id')) owner = owner.parentElement;
                let registered = false;
                try { registered = !!(owner && window.Livewire?.find(owner.getAttribute('wire:id'))); } catch {}
                const expression = node.getAttribute('wire:click') ?? '';
                return {
                    key, present: true, tag: node.tagName, role: node.getAttribute('role'),
                    checked: node.getAttribute('aria-checked'), disabled: node.matches(':disabled'),
                    method: expression.match(/^\s*(setEvent|setChannel)\(/)?.[1] ?? null,
                    literalBlade: expression.includes('@js'), knownEvent: expression.includes('order.created'),
                    expressionPresent: !!expression, registered, focused: document.activeElement === node,
                };
            });
            return { visibility: document.visibilityState, focus: document.hasFocus(),
                livewire: !!window.Livewire, alpine: !!window.Alpine,
                activeTag: document.activeElement?.tagName ?? null,
                controls, events: window.__n05NativeEvents ?? [] };
        }, selectors);
        console.error('N05_BROWSER_DIAG', JSON.stringify({ path: new URL(page.url()).pathname, ...trace, dom }));
    } catch (failure) {
        console.error('N05_BROWSER_DIAG', JSON.stringify({ ...trace, diagnosticUnavailable: true }));
    }
}
async function login(page, email) {
    await page.goto(origin + '/office/login');
    await page.locator('input[type=email]').fill(email);
    await page.locator('input[type=password]').fill('browser-smoke-only');
    await Promise.all([
        page.waitForURL(url => !url.pathname.endsWith('/login')),
        page.locator('form button[type=submit]').click(),
    ]);
}
async function openSettings(page, entry) {
    if (entry === 'tray') {
        await page.getByTestId('staff-notifications-trigger').click();
        await Promise.all([page.waitForURL(target), page.getByTestId('staff-preferences-tray-link').click()]);
    } else if (entry === 'menu') {
        await page.locator('.fi-user-menu-trigger').click();
        await Promise.all([page.waitForURL(target), page.getByTestId('staff-preferences-menu-link').click()]);
    } else {
        await page.goto(target);
    }
    await page.getByTestId('staff-preferences').waitFor();
}
async function expectSwitch(page, key, checked, disabled = false) {
    const element = control(page, key);
    await page.waitForFunction(({ id, checked, disabled }) => {
        const node = document.querySelector('[data-testid="' + id + '"]');
        return node?.getAttribute('role') === 'switch'
            && node.getAttribute('aria-checked') === String(checked)
            && node.disabled === disabled;
    }, { id: selectors[key], checked, disabled });
    assert.equal(await element.getAttribute('aria-checked'), String(checked));
}
async function expectSettings(page, values) {
    await expectSwitch(page, 'event', values.event);
    await expectSwitch(page, 'database', values.database, !values.event);
    await expectSwitch(page, 'mail', values.mail, !values.event);
}
async function toggle(page, key, value, keyboard = false) {
    await assertActionReady(page, key);
    if (keyboard) {
        // Настоящая клавиатурная активация в активном окне Chromium, а не
        // синтетический dispatchEvent на скрытой фоновой вкладке.
        await page.bringToFront();
        await page.waitForFunction(() => document.visibilityState === 'visible' && document.hasFocus());
    }
    const reply = observe(page.waitForResponse(response => isMutation(response.request())));
    if (keyboard) {
        await control(page, key).focus();
        assert.equal(await control(page, key).evaluate(node => document.activeElement === node), true);
        await page.keyboard.press('Space');
    } else {
        await control(page, key).click();
    }
    assert.equal((await observed(reply)).status(), 200);
    await expectSwitch(page, key, value);
    if (keyboard) {
        const events = await page.evaluate(id => (window.__n05NativeEvents ?? []).filter(entry => entry.id === id).slice(-3), selectors[key]);
        assert(events.some(entry => entry.type === 'keydown' && entry.key === 'Space' && entry.trusted && entry.active)
            && events.some(entry => entry.type === 'keyup' && entry.key === 'Space' && entry.trusted)
            && events.some(entry => entry.type === 'click' && entry.trusted),
            'Ожидается нативный доверенный keydown/keyup/click для кнопки');
        console.log('PASS N05: native keyboard', JSON.stringify(events));
    }
}
async function quiet(page) {
    await page.waitForLoadState('networkidle');
}
async function holdMutation(page, key) {
    await assertActionReady(page, key);
    const entered = deferred();
    const enteredResult = observe(entered.promise);
    const release = deferred();
    const done = deferred();
    const handler = async route => {
        if (!isMutation(route.request())) { await route.continue(); return; }
        try {
            const response = await route.fetch();
            entered.resolve(response.status());
            await release.promise;
            if (!page.isClosed()) await route.fulfill({ response });
        } catch (failure) {
            if (!page.isClosed()) entered.reject(failure);
        } finally { done.resolve(); }
    };
    await page.route('**/livewire/update', handler);
    await control(page, key).click();
    try {
        assert.equal(await bounded(observed(enteredResult), 'N05: сервер не завершил тестовую мутацию'), 200);
    } catch (failure) {
        release.resolve();
        throw failure;
    }
    return {
        async finish() {
            release.resolve();
            await bounded(done.promise, 'N05: тестовый ответ не завершён');
            if (!page.isClosed()) await page.unroute('**/livewire/update', handler);
        },
    };
}
async function failedMutation(page, key, status, writes, actor, values, handler = null, fixtureFailure = null) {
    await assertActionReady(page, key);
    // Filament commits these notifications to the session, then fetches them
    // via a separate Livewire event. A previous successful action followed
    // by reload can therefore display its toast in the next page. Establish
    // the empty baseline before injecting a fault, using normal dismissal.
    await quiet(page);
    const visibleSuccess = page.getByText("Настройки уведомлений сохранены", { exact: true }).filter({ visible: true });
    const priorVisible = await visibleSuccess.count();
    await visibleSuccess.first().waitFor({ state: "hidden", timeout: 12000 });
    await quiet(page);
    const beforeClick = await visibleSuccess.count();
    assert.equal(beforeClick, 0, "Предыдущие успешные уведомления должны исчезнуть до проверки отказа");
    const before = writes.length;
    const previous = state(actor);
    assert.equal(await error(page).isVisible(), false, 'Предыдущая ошибка должна быть очищена открытием страницы');
    const reply = observe(status === 'network'
        ? page.waitForEvent('requestfailed', { predicate: isMutation })
        : page.waitForResponse(response => isMutation(response.request())));
    const pending = fixtureFailure ? observe(Promise.race([observed(reply), fixtureFailure])) : reply;
    if (handler) await page.route('**/livewire/update', handler);
    try {
        await control(page, key).click();
        const result = await observed(pending);
        if (status !== 'network') {
            assert.equal(result.status(), status);
            if ([429, 503].includes(status)) assert.equal(result.headers()['retry-after'], '1');
        }
        await error(page).waitFor({ state: 'visible' });
        const afterFault = await visibleSuccess.count();
        console.log("N05_TOAST_BOUNDARY", JSON.stringify({ status, priorVisible, beforeClick, afterFault }));
        assert.equal(afterFault, 0, "Отклонённая мутация не создаёт успешное уведомление");
        assert.equal(await page.getByText('Настройки уведомлений сохранены', { exact: true }).first().isVisible(), false);
        await expectSettings(page, values);
        await pause(1500);
        assert.equal(writes.length - before, 1, 'Нельзя автоматически повторять отклонённую мутацию');
        assert.deepEqual(state(actor), previous, 'Отклонённая мутация не меняет настройки');
    } finally {
        if (handler) await page.unroute('**/livewire/update', handler);
    }
}
async function cookieFor(context) {
    const name = JSON.parse(execFileSync('php', [sessionFixture, 'cookie-name'], { encoding: 'utf8' }));
    const cookies = await context.cookies(origin);
    const cookie = cookies.find(item => item.name === name);
    assert(cookie?.value, 'Требуется текущая тестовая cookie');
    return cookie.value;
}
async function lockSession(cookie) {
    lockHolder = spawn('php', [sessionFixture, 'lock-cookie']);
    lockExit = once(lockHolder, 'exit');
    const ready = deferred();
    let data = '';
    let waitLogged = false;
    lockHolder.stdout.setEncoding('utf8').on('data', chunk => {
        data += chunk;
        const waited = data.match(/WAIT (\{[^\n]+\})\n/);
        if (waited && !waitLogged) {
            waitLogged = true;
            console.log('N05_LOCK_WAIT', JSON.stringify(JSON.parse(waited[1])));
        }
        const matched = data.match(/READY ([a-f0-9]{64})\n/);
        if (matched) {
            lockProof = matched[1];
            ready.resolve();
        }
    });
    let failure = '';
    lockHolder.stderr.setEncoding('utf8').on('data', chunk => { failure += chunk; });
    lockHolder.once('exit', code => {
        const safe = failure.match(/N05_LOCK_FIXTURE_FAIL [A-Za-z0-9_\\\\]+ at [A-Za-z0-9_.-]+:[0-9]+ SQLSTATE=[A-Z0-9a-z]+ driver=[0-9a-z]+/);
        ready.reject(new Error('N05 lock holder ended: ' + code + (safe ? ' · ' + safe[0] : '')));
    });
    lockHolder.once('error', ready.reject);
    lockHolder.stdin.write(cookie + '\n');
    await bounded(ready.promise, 'N05: не получена блокировка сессии');
}
async function unlockSession() {
    if (!lockHolder) return;
    if (!lockHolder.stdin.writableEnded && !lockHolder.stdin.destroyed) lockHolder.stdin.end('release\n');
    const [exit] = await bounded(lockExit, 'N05: блокировка не освобождена');
    lockHolder = undefined;
    assert.equal(exit, 0);
}
const firstEmail = 'admin-session-smoke@example.test';
const secondEmail = 'n05-preferences-smoke@example.test';
try {
    const first = await newContext(7);
    const page = await newPage(first);
    const writes = watch(page);
    const preferenceLoads = [];
    page.on('request', request => { if (new URL(request.url()).pathname === new URL(target).pathname) preferenceLoads.push(request); });
    await login(page, firstEmail);
    assert.equal(preferenceLoads.length, 0, 'Обычная страница не запрашивает интерфейс настроек');
    await openSettings(page, 'tray');
    assert.equal(preferenceLoads.length, 1, 'Настройки загружены только при открытии');
    await expectSettings(page, expected(true, true, true));
    const mailAvailability = page.getByTestId('staff-preferences-card-order.created').getByTestId('staff-preferences-system-mail');
    await mailAvailability.waitFor();
    assert.match(await mailAvailability.innerText(), /не актив|отключ|выключ/i);
    assert.equal(await control(page, 'mail').isEnabled(), true, 'Системное отключение не блокирует личное предпочтение');
    await page.screenshot({ path: artifacts + '/n05-desktop.png', fullPage: true });

    const second = await newContext(9, 390);
    const other = await newPage(second);
    const otherWrites = watch(other);
    await login(other, secondEmail);
    await openSettings(other, 'menu');
    await expectSettings(other, expected(true, true, true));
    assert.equal(await other.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 2), true);
    await other.screenshot({ path: artifacts + '/n05-mobile.png', fullPage: true });
    await toggle(other, 'mail', false, true);
    assertState('second', expected(true, true, false));
    assertState('first', expected(true, true, true));
    await toggle(other, 'mail', true, true);
    console.log('PASS N05: обе точки входа, системный Email, клавиатура и адаптивность');

    const tab = await newPage(first);
    await openSettings(tab);
    const independent = await newContext(8);
    const independentPage = await newPage(independent);
    await login(independentPage, firstEmail);
    await openSettings(independentPage, 'menu');
    await expectSettings(tab, expected(true, true, true));
    await expectSettings(independentPage, expected(true, true, true));
    await page.evaluate(() => { window.__n05NoReload = 'same-document'; });
    const inFlight = await holdMutation(page, 'mail');
    try {
        assert.equal(await control(page, 'mail').getAttribute('aria-checked'), 'true');
        assert.equal(await page.getByText('Настройки уведомлений сохранены', { exact: true }).first().isVisible(), false);
        assertState('first', expected(true, true, false));
    } finally { await inFlight.finish(); }
    await expectSwitch(page, 'mail', false);
    assert.equal(await page.evaluate(() => window.__n05NoReload), 'same-document', 'Сохранение не перезагружает страницу');
    await Promise.all([toggle(tab, 'database', false), toggle(independentPage, 'mail', false)]);
    await independentPage.reload();
    await expectSettings(independentPage, expected(true, false, false));
    assert.equal(assertState('first', expected(true, false, false)), 2);
    assertState('second', expected(true, true, true));
    await toggle(independentPage, 'database', true);
    await toggle(independentPage, 'event', false);
    await expectSettings(independentPage, expected(false, true, false));
    await independentPage.screenshot({ path: artifacts + '/n05-event-disabled.png', fullPage: true });
    await toggle(independentPage, 'event', true);
    await expectSettings(independentPage, expected(true, true, false));
    assert.equal(assertState('first', expected(true, true, false)), 3);

    await independentPage.locator('.fi-user-menu-trigger').click();
    await Promise.all([
        independentPage.waitForURL(url => url.pathname.endsWith('/login')),
        independentPage.locator('form[action$="/logout"] button').or(independentPage.getByRole('button', { name: /Выйти|Выход|Log out/i })).first().click(),
    ]);
    await login(independentPage, firstEmail);
    await openSettings(independentPage, 'menu');
    await expectSettings(independentPage, expected(true, true, false));
    await independent.close();
    await tab.close();
    console.log('PASS N05: конкурентные вкладки/сессии, отдельные каналы, состояние черновика и повторный вход');

    // Потеря права именно на тип события, с сохранением доступа к панели:
    // старый интерфейс не должен выполнить ранее разрешённое действие.
    await quiet(other);
    cli('revoke', 'second');
    try {
        await failedMutation(other, 'mail', 403, otherWrites, 'second', expected(true, true, true));
    } finally {
        await other.close();
        cli('restore', 'second');
    }
    const restored = await newPage(second);
    await openSettings(restored);
    await expectSettings(restored, expected(true, true, true));
    await second.close();
    console.log('PASS N05: реальный HTTP 403 после отзыва права и сохранение предпочтений');

    const values = expected(true, true, false);
    await page.reload();
    await expectSettings(page, values);
    await quiet(page);
    let actualLock = null;
    let holderReady = false;
    const fixtureFailure = deferred();
    // Реальный POST задержан только тестовым route до получения блокировки
    // именно его сессии. Preflight уже завершён; серверный 503 не подменяем.
    try {
        await failedMutation(page, 'mail', 503, writes, 'first', values, async route => {
            if (!isMutation(route.request())) { await route.continue(); return; }
            try {
                const name = JSON.parse(execFileSync('php', [sessionFixture, 'cookie-name'], { encoding: 'utf8' }));
                const headers = await route.request().allHeaders();
                const item = (headers.cookie ?? '').split(';').map(value => value.trim()).find(value => value.startsWith(name + '='));
                assert(item, 'N05: фактический запрос без cookie');
                const cookie = item.slice(name.length + 1);
                await lockSession(cookie);
                holderReady = true;
                actualLock = JSON.parse(execFileSync('php', [sessionFixture, 'probe-lock-cookie'], {
                    encoding: 'utf8', input: cookie + '\n' + lockProof + '\n',
                }));
                console.log('N05_LOCK_PROOF', JSON.stringify(actualLock));
                assert.equal(actualLock.matching_holder, true, '503 должен относиться к той же тестовой блокировке');
                assert(actualLock.remaining_seconds > 3, 'Блокировка должна действовать весь штатный тайм-аут 503');
                await route.continue();
            } catch (failure) {
                fixtureFailure.reject(failure);
                await route.abort();
            }
        }, fixtureFailure.promise);
        assert.equal(actualLock?.matching_holder, true);
    } finally {
        if (holderReady) await unlockSession();
        else if (lockHolder) {
            if (lockHolder.exitCode === null && !lockHolder.stdin.destroyed && !lockHolder.stdin.writableEnded) {
                lockHolder.stdin.end('release\n');
            }
            await bounded(lockExit, 'N05: завершение неудачной fixture');
            lockHolder = undefined;
        }
    }
    // Только явное повторное действие после освобождения подтверждённой
    // блокировки. Затем возвращаем исходный флаг для остальных сценариев.
    await page.reload();
    await expectSettings(page, values);
    await toggle(page, 'mail', true);
    assertState('first', expected(true, true, true));
    await toggle(page, 'mail', false);
    assertState('first', values);
    console.log('PASS N05: реальная блокировка сессии HTTP 503 без автоматического повтора, явное действие после release');
    
    await page.reload();
    await expectSettings(page, values);
    await failedMutation(page, 'mail', 419, writes, 'first', values, async route => {
        if (!isMutation(route.request())) { await route.continue(); return; }
        const body = route.request().postDataJSON();
        body._token = 'invalid-csrf-token-for-n05';
        await route.continue({ postData: JSON.stringify(body) });
    });
    console.log('PASS N05: штатный HTTP 419 с неверным CSRF после preflight');

    await page.reload();
    await expectSettings(page, values);
    await failedMutation(page, 'mail', 429, writes, 'first', values, async route => {
        if (!isMutation(route.request())) { await route.continue(); return; }
        await route.continue({ headers: { ...route.request().headers(), 'X-Staff-Smoke-Preference-Status': '429' } });
    });
    console.log('PASS N05: тестовый HTTP 429 от изолированного router, без повторного POST');

    await page.reload();
    await expectSettings(page, values);
    await failedMutation(page, 'mail', 'network', writes, 'first', values, async route => {
        if (!isMutation(route.request())) { await route.continue(); return; }
        await route.abort('failed');
    });
    console.log('PASS N05: сетевой обрыв до доставки запроса, нет повторной мутации');

    await page.reload();
    await expectSettings(page, values);
    await quiet(page);
    execFileSync('php', [fixture, 'expire', 'first'], { encoding: 'utf8', input: await cookieFor(first) + '\n' });
    const beforeExpired = writes.length;
    const expired = observe(page.waitForResponse(response => isStatus(response) && response.status() === 401));
    await control(page, 'mail').click();
    assert.equal((await observed(expired)).status(), 401);
    await page.getByText('Нужно подтвердить вход.', { exact: false }).waitFor();
    await pause(1500);
    assert.equal(writes.length, beforeExpired, 'Preflight 401 не отправляет изменяющий запрос');
    assertState('first', values);
    const reauth = await newPage(first);
    await login(reauth, firstEmail);
    await reauth.close();
    await toggle(page, 'mail', true);
    assertState('first', expected(true, true, true));
    console.log('PASS N05: настоящий 401 завершённой сессии, вход в другой вкладке и ручной повтор');

    // Сервер подтвердил save, но вкладка закрыта до получения ответа.
    // Другая вкладка читает единственное подтверждённое серверное состояние.
    const closing = await newPage(first);
    const closingWrites = watch(closing);
    await openSettings(closing);
    const closingResponse = await holdMutation(closing, 'database');
    try {
        await bounded(closing.close(), 'N05: вкладка не закрылась во время ожидания ответа');
    } finally { await closingResponse.finish(); }
    assert.equal(closingWrites.length, 1);
    assertState('first', expected(true, false, true));
    await page.reload();
    await expectSettings(page, expected(true, false, true));
    console.log('PASS N05: закрытие вкладки при подтверждённом, но не полученном ответе');
} catch (failure) {
    for (const page of pages.filter(page => !page.isClosed()).slice(-4)) await reportPage(page);
    throw failure;
} finally {
    try { await unlockSession(); } finally {
        for (const context of contexts) await context.close().catch(() => {});
        await browser.close();
    }
}
console.log('N05_PREFERENCES_BROWSER_PASS');
