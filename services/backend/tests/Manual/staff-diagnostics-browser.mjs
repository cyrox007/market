import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdirSync } from 'node:fs';

assert.equal(process.env.ADMIN_SESSION_BROWSER_SMOKE, '1');
assert.equal(process.env.STAFF_DIAGNOSTICS_SMOKE, '1');
const origin = 'http://127.0.0.1:19845';
const target = origin + '/office/staff-notification-diagnostics';
const fixture = 'tests/Manual/StaffDiagnosticsBrowserFixture.php';
const artifacts = '/tmp/staff-notifications-browser';
mkdirSync(artifacts, { recursive: true });
const cli = (...args) => execFileSync('php', [fixture, ...args], { encoding: 'utf8' });
const ids = JSON.parse(cli('seed'));
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE);
const browser = await chromium.launch({ executablePath: process.env.CHROME_BIN });
const contexts = [];
async function newPage(scenario) {
    const context = await browser.newContext({
        viewport: { width: 1440, height: 900 },
        extraHTTPHeaders: { 'X-Staff-Smoke-Scenario': String(scenario) },
    });
    contexts.push(context);
    const page = await context.newPage();
    page.setDefaultTimeout(12000);
    await page.addInitScript(() => { localStorage.setItem('theme', 'light'); });
    return page;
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
const row = (page, id) => page.getByTestId('staff-diagnostics-deliveries-row-' + id);
const isCall = (response, method) => {
    const request = response.request();
    if (request.method() !== 'POST' || !new URL(request.url()).pathname.includes('/livewire/update')) return false;
    try {
        return request.postDataJSON()?.components?.some(component => component.calls?.some(call => call.method === method));
    } catch { return false; }
};
async function action(page, element, method, status = 200) {
    const response = page.waitForResponse(item => isCall(item, method));
    // Присоединяем обработчик сразу: ошибка ожидания не должна остаться необработанной.
    const observed = response.then(value => ({ value }), failure => ({ failure }));
    await element.click();
    const result = await observed;
    if (result.failure) throw result.failure;
    assert.equal(result.value.status(), status, 'N06: результат ' + method);
}
async function assertNoSecrets(page) {
    const document = await page.content();
    for (const canary of ['private-n06-canary', 'private-n06-secret', 'private-n06-title', 'private-n06-body']) {
        assert(!document.includes(canary), 'N06: секрет не должен попадать в HTML или Livewire snapshot');
    }
}
try {
    const page = await newPage(9);
    await page.goto(target);
    await page.waitForURL(url => url.pathname.endsWith('/login'));
    await login(page, 'n06-diagnostics-smoke@example.test');
    await page.goto(origin + '/office');
    const nav = page.locator('a[href$="/office/staff-notification-diagnostics"]').first();
    // Одинаковая точка входа для уполномоченного сотрудника; личная
    // диагностика не загружается на обычной странице.
    assert.equal(await page.getByTestId('staff-diagnostics').count(), 0);
    if (!await nav.isVisible()) await page.getByText('Аудит и безопасность', { exact: true }).first().click();
    await nav.click();
    await page.getByTestId('staff-diagnostics').waitFor();
    assert.match(await page.getByTestId('staff-diagnostics-recovery-result').innerText(), /Частично выполнено/);
    assert.equal((await page.getByTestId('staff-diagnostics-recovery-dispatch_initiated').innerText()).trim(), '4');
    assert.equal((await page.getByTestId('staff-diagnostics-recovery-dispatch_errors').innerText()).trim(), '1');
    assert.match(await page.getByTestId('staff-diagnostics-last-recovery').innerText(), /Необработанные доставки сохранены/);
    assert.match(await page.getByTestId('staff-diagnostics-last-recovery').innerText(), /не гарантируют создание новых заданий/);
    await page.getByTestId('staff-diagnostics-last-recovery').screenshot({ path: artifacts + '/n06-r01-partial-recovery.png' });
    console.log('N06_R01_PARTIAL_UI_PASS');
    await row(page, ids.sent.delivery).waitFor();
    assert.equal(await row(page, ids.uncertain.delivery).count(), 0);
    await assertNoSecrets(page);
    await page.getByTestId('staff-diagnostics-filter-event_id').fill(String(ids.sent.event));
    await action(page, page.getByTestId('staff-diagnostics-apply'), 'applyFilters');
    await page.getByTestId('staff-diagnostics-events-row-' + ids.sent.event).waitFor();
    assert.equal(await page.getByTestId('staff-diagnostics-events-row-' + ids.uncertain.event).count(), 0);
    await action(page, page.getByTestId('staff-diagnostics-deliveries-detail-' + ids.sent.delivery), 'showDelivery');
    await page.getByTestId('staff-diagnostics-detail').waitFor();
    await assertNoSecrets(page);
    assert.equal(await page.getByRole('button', { name: /Повторить отправку|Восстановить доставку|Отправить письмо/i }).count(), 0);
    await page.screenshot({ path: artifacts + '/n06-diagnostics-desktop.png', fullPage: true });

    await page.setViewportSize({ width: 390, height: 840 });
    await page.getByTestId('staff-diagnostics-filter-event_id').scrollIntoViewIfNeeded();
    assert(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth),
        'N06: нет горизонтального переполнения мобильного интерфейса');
    await page.screenshot({ path: artifacts + '/n06-diagnostics-mobile.png', fullPage: true });

    // Доступ к карантину отделён от доступа к списку. Не держим
    // активную вкладку во время служебного изменения тестового ACL.
    await page.waitForLoadState('networkidle');
    await page.goto('about:blank');
    cli('grant-quarantine');
    await page.goto(target);
    await row(page, ids.uncertain.delivery).waitFor();
    await action(page, page.getByTestId('staff-diagnostics-deliveries-detail-' + ids.uncertain.delivery), 'showDelivery');
    await page.getByTestId('staff-diagnostics-detail').waitFor();
    await assertNoSecrets(page);

    const other = await newPage(8);
    await login(other, 'n06-no-diagnostics-smoke@example.test');
    const unauthorized = await other.goto(target);
    assert.equal(unauthorized.status(), 403, 'N06: сотрудник без выделенного права');
    await other.close();

    await page.waitForLoadState('networkidle');
    cli('revoke');
    await action(page, page.getByTestId('staff-diagnostics-refresh'), 'refreshDiagnostics', 403);
    console.log('N06_DIAGNOSTICS_BROWSER_PASS');
} finally {
    for (const context of contexts) await context.close();
    await browser.close();
}
