import assert from 'node:assert/strict';
import { execFileSync, spawn } from 'node:child_process';
import { once } from 'node:events';
import { mkdirSync } from 'node:fs';

const origin = 'http://127.0.0.1:19845';
assert.equal(process.env.ADMIN_SESSION_BROWSER_SMOKE, '1');
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE);
const helper = 'tests/Manual/AdminSessionBrowserFixture.php';
const fixture = 'tests/Manual/StaffNotificationCenterBrowserFixture.php';
const artifacts = '/tmp/staff-notifications-browser';
mkdirSync(artifacts, { recursive: true });

const browser = await chromium.launch({ executablePath: process.env.CHROME_BIN });
let lock;
try {
  const page = await browser.newPage({ viewport: { width: 1440, height: 950 } });
  const trigger = page.getByTestId('staff-notifications-trigger');
  // Filament's teleported outer wrapper has a zero-sized box; its native fixed window is visible.
  const tray = page.getByTestId('staff-notifications-tray').locator('.fi-modal-window');
  const badge = page.getByTestId('staff-notifications-count');
  const rows = page.getByTestId('staff-notification-row');
  const seenPolls = [];
  const isPoll = req => req.method() === 'GET' && new URL(req.url()).pathname === '/office/staff-notifications/unread';
  page.on('response', res => { if (isPoll(res.request())) seenPolls.push(res.status()); });
  const getSession = async () => {
    const response = await page.request.get(origin + '/office/session-status', { headers: { Accept: 'application/json' } });
    assert.equal(response.status(), 200);
    return response.json();
  };
  const waitBadge = async count => {
    if (count === 0) {
      await page.waitForFunction(() => {
        const el = document.querySelector('[data-testid=staff-notifications-count]');
        return !el || !el.getClientRects().length;
      });
    } else {
      await page.waitForFunction(n => document.querySelector('[data-testid=staff-notifications-count]')?.textContent.trim() === String(n), count);
    }
  };

  await page.addInitScript(() => {
    if (!localStorage.getItem('theme')) localStorage.setItem('theme', 'light');
  });
  await page.goto(origin + '/office/login');
  await page.locator('input[type=email]').fill('admin-session-smoke@example.test');
  await page.locator('input[type=password]').fill('browser-smoke-only');
  await Promise.all([page.waitForURL(url => !url.pathname.endsWith('/login')), page.locator('form button[type=submit]').click()]);
  // The N01 smoke seeded exactly this product and verified its real Filament edit page.
  await page.goto(origin + '/office/products/1/edit');
  const session = await getSession();
  await trigger.focus();
  await page.keyboard.press('Enter');
  await tray.waitFor({ state: 'visible' });
  await page.getByTestId('staff-notifications-empty').waitFor();
  await waitBadge(0);
  await page.screenshot({ path: artifacts + '/empty-1440.png' });
  await page.keyboard.press('Escape');
  await tray.waitFor({ state: 'hidden' });

  execFileSync('php', [fixture, '1', '40']);
  let oneNetworkFailure = false;
  await page.route('**/office/staff-notifications/unread', route => {
    if (!oneNetworkFailure) {
      oneNetworkFailure = true;
      return route.abort('failed');
    }
    return route.continue();
  });
  await waitBadge(40).catch(async () => {
    await page.waitForFunction(() => document.querySelector('[data-testid=staff-notifications-count]')?.textContent.trim() === '40', null, { timeout: 75000 });
  });
  assert(oneNetworkFailure && seenPolls.includes(200));
  await page.unroute('**/office/staff-notifications/unread');
  await trigger.focus();
  await page.keyboard.press('Enter');
  await tray.waitFor({ state: 'visible' });
  await rows.first().waitFor();
  const countFirst = await rows.count();
  assert(countFirst > 0 && countFirst < 40);

  const heading = 'Уведомление центра: длинное русское название для проверки переноса на узком экране';
  assert((await rows.first().textContent()).includes(heading));
  assert((await rows.first().textContent()).includes('Длинный текст уведомления для проверки переноса.'));
  async function captureTheme(theme) {
    assert.equal(await page.evaluate(() => document.documentElement.classList.contains('dark')), theme === 'dark');
    for (const width of [375, 768, 1024, 1440]) {
    await page.setViewportSize({ width, height: 950 });
    assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
      // Read geometry only after the native slide-over's entry transform settles.
      const windowSelector = '[data-testid=staff-notifications-tray] .fi-modal-window';
      try {
        await page.waitForFunction(({ viewport, selector }) => {
          const element = document.querySelector(selector);
          if (!element) return false;
          const box = element.getBoundingClientRect();
          return box.width > 0 && box.left >= 0 && box.right <= viewport + 1;
        }, { viewport: width, selector: windowSelector }, { timeout: 5000 });
      } catch (error) {
        throw new Error('Размер панели после анимации: ' + JSON.stringify({
          theme, width, bounds: await tray.boundingBox(),
        }), { cause: error });
      }
      assert(await tray.evaluate(el => el.scrollWidth <= el.clientWidth + 1));
      await page.screenshot({ path: artifacts + '/filled-' + theme + '-' + width + '.png' });
    }
  }
  await captureTheme('light');
  await page.evaluate(() => localStorage.setItem('theme', 'dark'));
  await page.reload();
  await waitBadge(40);
  await trigger.click();
  await tray.waitFor({ state: 'visible' });
  await rows.first().waitFor();
  await captureTheme('dark');

  const firstIds = await rows.evaluateAll(nodes => nodes.map(n => n.dataset.notificationId));
  assert(firstIds.every(Boolean) && new Set(firstIds).size === firstIds.length);
  await page.getByTestId('staff-notifications-more').click();
  await page.waitForFunction(previous => {
    const first = document.querySelector('[data-testid=staff-notification-row]');
    return first?.dataset.notificationId && first.dataset.notificationId !== previous;
  }, firstIds[0]);
  const ids = await rows.evaluateAll(nodes => nodes.map(n => n.dataset.notificationId));
  assert(ids.length > 0 && ids.length <= countFirst);
  assert(ids.every(Boolean) && new Set(ids).size === ids.length);
  assert(ids.every(id => !firstIds.includes(id)), 'Две страницы с одинаковой датой не перекрываются.');
  assert.equal(new Set([...firstIds, ...ids]).size, 40, 'Страницы покрывают все 40 уведомлений.');

  const cookieName = JSON.parse(execFileSync('php', [helper, 'cookie-name'], { encoding: 'utf8' }));
  const browserSession = (await page.context().cookies(page.url())).find(cookie => cookie.name === cookieName);
  assert(browserSession?.value, 'У тестового браузера должна быть cookie текущей сессии.');
  lock = spawn('php', [helper, 'lock-cookie']);
  const stopped = once(lock, 'exit');
  await new Promise((resolve, reject) => {
    const timer = setTimeout(() => reject(new Error('Стендовая блокировка не получена')), 5000);
    lock.stdout.on('data', chunk => {
      if (String(chunk).includes('READY')) { clearTimeout(timer); resolve(); }
    });
    lock.once('exit', code => { clearTimeout(timer); reject(new Error('Блокировка: '+code)); });
    lock.stderr.pipe(process.stderr);
    // Передаём синтетическую cookie только через stdin, не в аргументах и не в журнал.
    lock.stdin.write(browserSession.value + '\n');
  });
  let readRequests = 0;
  page.on('request', request => {
    if (request.method() === 'POST' && request.url().includes('/livewire/')
      && (request.postDataJSON()?.components ?? []).some(component => component.calls?.some(call => call.method === 'markRead'))) {
      readRequests++;
    }
  });
  const reading = page.getByTestId('staff-notification-read').first();
  const deniedPromise = page.waitForResponse(response => response.request().method() === 'POST'
    && response.url().includes('/livewire/') && response.status() === 503);
  await reading.click();
  assert.equal((await deniedPromise).headers()['retry-after'], '1');
  assert.deepEqual(await getSession(), session);
  lock.stdin.end('release\n');
  assert.equal((await stopped)[0], 0);
  lock = undefined;
  await waitBadge(40);
  await page.waitForTimeout(750);
  assert.equal(readRequests, 1, 'Отклонённая отметка не должна повторяться автоматически.');
  const current = await page.request.get(origin + '/office/staff-notifications/unread');
  assert.equal(current.status(), 200);
  assert.equal((await current.json()).count, 40);
  if (!(await tray.isVisible())) {
    await trigger.click();
    await tray.waitFor({ state: 'visible' });
  }
  await page.getByTestId('staff-notification-read').first().click();
  await waitBadge(39);
  await page.getByTestId('staff-notifications-read-all').click();
  await waitBadge(0);
  await page.reload();
  await waitBadge(0);
  await page.goto(origin + '/office');
  await trigger.click();
  await rows.first().waitFor();
  await page.getByTestId('staff-notification-target').first().click();
  await page.waitForURL(url => /\/office\/products\/1\/edit$/.test(url.pathname));
  assert.deepEqual(await getSession(), session);

  const productName = 'Товар после параллельного обновления центра';
  const name = page.locator('input[id="form.name"]');
  await name.fill(productName);
  await name.press('Tab');
  await page.waitForLoadState('networkidle');
  const saveResponse = page.waitForResponse(item => {
    const req = item.request();
    return req.method() === 'POST' && new URL(req.url()).pathname.includes('/livewire/update')
      && (req.postDataJSON()?.components ?? []).some(component => component.calls?.some(call => call.method === 'save'));
  });
  const [refresh, , saved] = await Promise.all([
    page.evaluate(async () => {
      const response = await fetch('/office/staff-notifications/unread', {
        credentials: 'same-origin', headers: { Accept: 'application/json' }, cache: 'no-store',
      });
      return { status: response.status, payload: await response.json() };
    }),
    page.getByRole('button', { name: 'Сохранить', exact: true }).click(),
    saveResponse,
  ]);
  assert.equal(refresh.status, 200);
  assert.equal(refresh.payload.count, 0);
  assert.equal(saved.status(), 200);
  assert.equal(JSON.parse(execFileSync('php', [helper, 'name'], { encoding: 'utf8' })), productName);
  assert.deepEqual(await getSession(), session);
  console.log('PASS: реальный центр Filament, Chromium, 375/768/1024/1440, polling после сбоя, история/прочтение/навигация, 503 с прежним CSRF.');
} finally {
  if (lock) lock.stdin.end('release\n');
  await browser.close();
}
