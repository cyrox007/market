import assert from 'node:assert/strict';
import { execFileSync, spawn } from 'node:child_process';
import { once } from 'node:events';
import { mkdirSync } from 'node:fs';
import { checkPrivatePriceClipboard, checkPrivatePriceComposition } from './private-price-copy-browser.mjs';
import { checkWeeklySchedule } from './weekly-schedule-browser.mjs';
import { checkPendingWarehouse } from './pending-warehouse-browser.mjs';

import { checkManualWarehouse } from './manual-warehouse-browser.mjs';
import { checkKitStock } from './admin-kit-stock-browser.mjs';

const origin = 'http://127.0.0.1:19845';
if (process.env.ADMIN_SESSION_BROWSER_SMOKE !== '1') throw new Error('Требуется изолированный стенд.');
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE);
const helper = 'tests/Manual/AdminSessionBrowserFixture.php';
const fixture = mode => JSON.parse(execFileSync('php', [helper, mode], { encoding: 'utf8' }));
const { edit, private_price_edit, warehouse_edit, store_edit } = fixture('seed');
assert.equal(new URL(edit).origin, origin);
const browser = await chromium.launch({ executablePath: process.env.CHROME_BIN });
let holder;
try {
  const page = await browser.newPage();
  page.on('pageerror', error => console.error('Ошибка страницы браузера:', error.message));
  const writes = [];
  const isSave = request => {
    if (request.method() !== 'POST' || !new URL(request.url()).pathname.includes('/livewire/update')) return false;
    return request.postDataJSON()?.components?.some(c => c.calls?.some(call => call.method === 'save')) ?? false;
  };
  page.on('request', request => { if (isSave(request)) writes.push(request); });
  await page.goto(origin + '/office/login');
  await page.locator('input[type=email]').fill('admin-session-smoke@example.test');
  await page.locator('input[type=password]').fill('browser-smoke-only');
  await Promise.all([
    page.waitForURL(url => !url.pathname.endsWith('/login')),
    page.locator('form button[type=submit]').click(),
  ]);
  await page.goto(edit);
  // This is the rendered field ID on EditProduct, not the Livewire state path.
  const title = page.locator('input[id="form.name"]:visible');
  const save = page.getByRole('button', { name: 'Сохранить', exact: true });
  const session = async () => {
    const response = await page.request.get(origin + '/office/session-status', { headers: { Accept: 'application/json' } });
    assert.equal(response.status(), 200);
    return response.json();
  };
  const initialSession = await session();
  const initialName = fixture('name');
  const edited = 'Тестовая карточка после явного повтора';
  await title.fill(edited);
  await title.press('Tab');
  await page.waitForLoadState('networkidle');

  holder = spawn('php', [helper, 'lock']);
  const holderExit = once(holder, 'exit');
  let ready = '';
  await new Promise((resolve, reject) => {
    const timer = setTimeout(() => reject(new Error('Не получен сигнал тестовой блокировки.')), 5000);
    holder.stdout.setEncoding('utf8').on('data', chunk => {
      ready += chunk;
      if (ready.includes('READY')) { clearTimeout(timer); resolve(); }
    });
    holder.once('exit', code => { clearTimeout(timer); reject(new Error('Держатель блокировки завершился: ' + code)); });
    holder.once('error', error => { clearTimeout(timer); reject(error); });
    holder.stderr.pipe(process.stderr);
  });

  async function clickSave() {
    const response = page.waitForResponse(item => isSave(item.request()));
    await save.click();
    return response;
  }

  const denied = await clickSave();
  assert.equal(denied.status(), 503);
  assert.equal(denied.headers()['retry-after'], '1');
  await page.getByText('Не удалось связаться с сервером.', { exact: false }).waitFor();
  assert.equal(await title.inputValue(), edited);
  assert.equal(fixture('name'), initialName);
  assert.deepEqual(await session(), initialSession);

  holder.stdin.end('release\n');
  assert.equal((await holderExit)[0], 0);
  holder = undefined;
  await page.waitForTimeout(1500);
  assert.equal(writes.length, 1, 'Нельзя автоматически повторять отклонённое сохранение.');
  assert.equal(fixture('name'), initialName);

  const repeated = await clickSave();
  assert.equal(repeated.status(), 200);
  assert.equal(writes.length, 2);
  assert.equal(fixture('name'), edited);
  assert.deepEqual(await session(), initialSession);
  console.log('PASS: Filament Chromium — 503, черновик и сессия/CSRF не изменились, автоповтора нет, ручное сохранение прошло.');
  await checkPrivatePriceClipboard(page, origin, private_price_edit, () => fixture('private-link-snapshot'));
  await checkPrivatePriceComposition(page, origin, private_price_edit, () => fixture('private-link-state'));
  // The real sidebar must use SVG icons rather than the grouped fallback dot.
  const visibleSidebar = page.locator('aside.fi-main-sidebar');
  for (const label of ['Обращения покупателей','Заявки на отмену','Возвраты после отмены','Цены по закрытым ссылкам']) {
    const item = visibleSidebar.locator('.fi-sidebar-item').filter({has:page.getByText(label,{exact:true})});
    await item.scrollIntoViewIfNeeded();
    assert.equal(await item.locator('svg.fi-sidebar-item-icon').count(),1,label);
    assert.equal(await item.locator('svg.fi-sidebar-item-icon').isVisible(),true,label);
    assert.equal(await item.locator('.fi-sidebar-item-grouped-border').count(),0,label);
  }
  const ordersGroup = visibleSidebar.locator('.fi-sidebar-group').filter({
    has: page.getByText('Возвраты после отмены',{exact:true}),
  });
  await ordersGroup.scrollIntoViewIfNeeded();
  mkdirSync('/tmp/staff-notifications-browser',{recursive:true});
  await ordersGroup.screenshot({path:'/tmp/staff-notifications-browser/order-navigation-icons.png',animations:'disabled'});
  const salesGroup = visibleSidebar.locator('.fi-sidebar-group').filter({
    has: page.getByText('Цены по закрытым ссылкам',{exact:true}),
  });
  await salesGroup.scrollIntoViewIfNeeded();
  await salesGroup.screenshot({path:'/tmp/staff-notifications-browser/sales-navigation-icons.png',animations:'disabled'});
  console.log('PASS: real order and sales menu SVG icons, original sidebar groups, no placeholder dots.');
  await checkWeeklySchedule(page, warehouse_edit, store_edit, fixture);
  await checkPendingWarehouse(page, warehouse_edit, fixture);

  await checkManualWarehouse(page, warehouse_edit, fixture);
  await checkKitStock(page, fixture);
} finally {
  if (holder) holder.stdin.end('release\n');
  await browser.close();
}
