import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';

assert.equal(process.env.STAFF_MAIL_SMOKE, '1');
assert.equal(process.env.ADMIN_SESSION_BROWSER_SMOKE, '1');
const origin = 'http://127.0.0.1:19845';
const fixture = 'tests/Manual/StaffMailSmokeFixture.php';
const capturePath = process.env.STAFF_MAIL_SMOKE_CAPTURE;
assert(capturePath);
const cli = (...args) => execFileSync('php', [fixture, ...args.map(String)], { encoding: 'utf8' });
const order = JSON.parse(cli('send'));
const capture = readFileSync(capturePath, 'utf8').trim().split('\n').map(line => JSON.parse(line));
assert.equal(capture.length, 1, 'Два processDelivery: один SMTP DATA');
const message = capture[0];
assert.equal(message.accepted, true);
assert.equal(message.recipient_ok, true);
assert.equal(message.subject_order, order.number);
assert.equal(message.target, origin + '/office/orders/' + order.id + '?staff_notification=1');
assert.equal(message.text_link, true);
assert.equal(message.button, true);
assert.equal(message.shop_present, true);
assert.equal(message.date_present, true);
assert.equal(message.message_id_present, true);
assert.equal(message.no_buyer_data, true);
console.log('PASS N04 T12/T17/T23: SMTP 250, одно письмо, тема, безопасное содержание и абсолютная ссылка');

const { chromium } = await import(process.env.PLAYWRIGHT_MODULE);
const browser = await chromium.launch({ executablePath: process.env.CHROME_BIN });
const context = await browser.newContext({ viewport: { width: 1440, height: 950 } });
try {
    assert.equal((await context.cookies()).length, 0);
    const unauthenticated = await context.request.get(origin + '/office/session-status', { headers: { Accept: 'application/json' } });
    assert.equal(unauthenticated.status(), 401);
    let page = await context.newPage();
    await page.addInitScript(() => { localStorage.setItem('theme', 'light'); });
    await page.goto(message.target);
    await page.waitForURL(url => url.pathname.endsWith('/login'));
    await page.locator('input[type=email]').fill('n04-smtp-smoke@example.test');
    await page.locator('input[type=password]').fill('browser-smoke-only');
    await Promise.all([
        page.waitForURL(message.target),
        page.locator('form button[type=submit]').click(),
    ]);
    await page.waitForFunction(number => document.querySelector('h1')?.textContent.includes(number), order.number);
    await page.waitForLoadState('networkidle');
    assert.equal(page.url(), message.target, 'Открыт ViewOrder, не EditOrder');
    await page.close();
    assert.deepEqual(JSON.parse(cli('state', order.id)), order, 'Переход не изменил заказ');
    console.log('PASS N04 T13: чистая сессия, вход и возврат к ViewOrder без изменения заказа');

    cli('revoke', order.id);
    try {
        page = await context.newPage();
        const denied = await page.goto(message.target);
        assert.equal(denied.status(), 403, 'Отзыв view orders должен запрещать прямую ссылку');
        await page.waitForLoadState('networkidle');
        await page.close();
        assert.deepEqual(JSON.parse(cli('state', order.id)), order);
        console.log('PASS N04 T14: HTTP 403 после отзыва конкретного права');
    } finally {
        if (page && !page.isClosed()) await page.close();
        cli('restore', order.id);
    }
    cli('delete', order.id);
    page = await context.newPage();
    const missing = await page.goto(message.target);
    assert.equal(missing.status(), 404, 'Удалённый заказ недоступен');
    await page.close();
    console.log('PASS N04 T15: HTTP 404 после удаления');
} finally {
    await context.close();
    await browser.close();
}
console.log('N04_SMTP_BROWSER_PASS');
