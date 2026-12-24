import assert from 'node:assert/strict';
import { execFileSync, spawn, spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { once } from 'node:events';
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';

const origin = 'http://127.0.0.1:19845';
assert.equal(process.env.ADMIN_SESSION_BROWSER_SMOKE, '1');
const selectedScenario = Number(process.env.STAFF_BROWSER_SCENARIO || 0);
if (!selectedScenario) {
  // A rejected Playwright waiter or a stuck browser must never hide the other
  // regressions. Use the same Laravel stand, but isolate each browser process.
  const failed = [];
  for (const id of [1, 2, 3, 4, 5, 6]) {
    const result = spawnSync(process.execPath, [fileURLToPath(import.meta.url)], {
      env: { ...process.env, STAFF_BROWSER_SCENARIO: String(id) },
      stdio: 'inherit',
      timeout: 180000,
    });
    if (result.status !== 0 || result.error) {
      failed.push(id);
      console.error('FAIL: процесс Chromium #' + id, result.error ?? result.signal ?? result.status);
    }
  }
  assert.deepEqual(failed, [], 'Независимые сценарии Chromium должны пройти все шесть проверок.');
  process.exit(0);
}
assert([1, 2, 3, 4, 5, 6].includes(selectedScenario), 'Неизвестный сценарий Chromium.');
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE);
const helper = 'tests/Manual/AdminSessionBrowserFixture.php';
const fixture = 'tests/Manual/StaffNotificationCenterBrowserFixture.php';
const artifacts = '/tmp/staff-notifications-browser';
mkdirSync(artifacts, { recursive: true });

const browser = await chromium.launch({ executablePath: process.env.CHROME_BIN });
const failures = [];
const isPoll = req => req.method() === 'GET' && new URL(req.url()).pathname === '/office/staff-notifications/unread';
const livewireUpdate = req => req.method() === 'POST' && req.url().includes('/livewire/');
const calls = (req, method) => livewireUpdate(req)
  && (req.postDataJSON()?.components ?? []).some(component => component.calls?.some(call => call.method === method));
const historyLoads = response => {
  const value = response.headers()['x-staff-smoke-history-queries'];
  assert.match(value, /^\d+$/, 'Стенд должен измерить SQL чтения истории.');
  return Number(value);
};

let scenarioIndex = 0;
async function scenario(name, seed, run) {
  if (++scenarioIndex !== selectedScenario) return;
  let context;
  const cleanup = [];
  try {
    if (seed) {
      // The fixture only touches the synthetic operator in the isolated DB.
      execFileSync('php', [fixture, 'reset-unread']);
      execFileSync('php', [fixture, ...seed]);
    }
    context = await browser.newContext({
      viewport: { width: 1440, height: 950 },
      extraHTTPHeaders: { 'X-Staff-Smoke-Scenario': String(selectedScenario) },
    });
    const page = await context.newPage();
    const trigger = page.getByTestId('staff-notifications-trigger');
    // Filament's teleported outer wrapper has a zero-sized box; its native fixed window is visible.
    const tray = page.getByTestId('staff-notifications-tray').locator('.fi-modal-window');
    const badge = page.getByTestId('staff-notifications-count');
    const rows = page.getByTestId('staff-notification-row');
    const seenPolls = [];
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

    const reads = { count: 0 };
    page.on('request', request => {
      if (request.method() === 'POST' && request.url().includes('/livewire/')
        && (request.postDataJSON()?.components ?? []).some(component => component.calls?.some(call => call.method === 'markRead'))) {
        reads.count++;
      }
    });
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

    await run({ context, page, trigger, tray, badge, rows, seenPolls, getSession, session, waitBadge, reads, onCleanup: fn => cleanup.push(fn) });
    console.log('PASS: ' + name);
  } catch (error) {
    failures.push(new Error(name, { cause: error }));
    console.error('FAIL: ' + name, error);
  } finally {
    for (const clean of cleanup.reverse()) {
      try {
        await clean();
      } catch (error) {
        failures.push(new Error(name + ': завершение вспомогательного процесса', { cause: error }));
      }
    }
    try {
      await context?.close();
    } catch (error) {
      failures.push(new Error(name + ': завершение браузерного контекста', { cause: error }));
    }
  }
}

async function closureTools({ page, trigger, rows, tray }) {
  const openHistory = async () => {
    const response = page.waitForResponse(item => calls(item.request(), 'openCenter'));
    await trigger.click();
    assert(historyLoads(await response) > 0, 'Открытый центр должен загрузить историю.');
    await tray.waitFor({ state: 'visible' });
    await rows.first().waitFor();
    assert.equal(await trigger.getAttribute('aria-expanded'), 'true',
      'Видимая панель должна объявляться открытой: ' + JSON.stringify(await page.evaluate(() => window.__staffSmokeFocusTrace)));
  };
  let wireRequests = 0;
  page.on('request', request => { if (livewireUpdate(request)) wireRequests++; });
  await page.evaluate(() => {
    window.__staffSmokeFocusTrace = [];
    for (const type of ['focusin', 'x-modal-opened', 'modal-closed', 'close-modal', 'keydown']) {
      window.addEventListener(type, event => {
        if (type === 'keydown' && event.key !== 'Escape') return;
        const active = document.activeElement;
        const bell = document.querySelector('[data-staff-trigger]');
        const rootEl = bell?.closest('[data-unread-endpoint]');
        const root = rootEl ? window.Alpine.$data(rootEl) : null;
        window.__staffSmokeFocusTrace.push([type, active?.tagName,
          active?.getAttribute('data-testid'), !!active?.closest('[data-testid=staff-notifications-tray]'),
          { disabled: bell?.disabled, inert: !!bell?.closest('[inert]'), expanded: root?.expanded,
            armed: root?.restoreTrayFocus, disposed: root?.disposed, modal: event.detail?.id }]);
        if (window.__staffSmokeFocusTrace.length > 30) window.__staffSmokeFocusTrace.shift();
      }, true);
    }
  });
  const assertClosedHistory = async (requestsBeforeClose = wireRequests, closeMethod = 'отметка в полёте') => {
    let step = 'панель скрылась';
    try {
      await tray.waitFor({ state: 'hidden', timeout: 8000 });
      step = 'кнопка объявлена закрытой';
      await page.waitForFunction(() => document.querySelector('[data-testid=staff-notifications-trigger]')
        ?.getAttribute('aria-expanded') === 'false', undefined, { timeout: 8000 });
      step = 'Livewire отложил opened=false';
      await page.waitForFunction(() => {
        const root = document.querySelector('[data-unread-endpoint]');
        return !!root && window.Livewire.find(root.getAttribute('wire:id')).$get('opened') === false;
      }, undefined, { timeout: 8000 });
      step = 'фокус вернулся на кнопку';
      await page.waitForFunction(() => document.activeElement === document.querySelector('[data-testid=staff-notifications-trigger]'),
        undefined, { timeout: 8000 });
    } catch (error) {
      const state = await page.evaluate(() => {
        const bell = document.querySelector('[data-testid=staff-notifications-trigger]');
        const root = document.querySelector('[data-unread-endpoint]');
        const active = document.activeElement;
        return { expanded: bell?.getAttribute('aria-expanded'),
          opened: root && window.Livewire.find(root.getAttribute('wire:id')).$get('opened'),
          focus: { isBell: active === bell, tag: active?.tagName, testid: active?.getAttribute('data-testid'),
            insideTray: !!active?.closest('[data-testid=staff-notifications-tray]') },
          trace: window.__staffSmokeFocusTrace };
      });
      throw new Error('Закрытие (' + closeMethod + '), не выполнено: ' + step + '; ' + JSON.stringify(state), { cause: error });
    }
    assert.equal(wireRequests, requestsBeforeClose, 'Закрытие не должно отправлять дополнительный POST.');
    const refresh = page.waitForResponse(item => livewireUpdate(item.request()));
    await trigger.evaluate(async button => {
      let root = button;
      while (root && !root.hasAttribute('wire:id')) root = root.parentElement;
      await window.Livewire.find(root.getAttribute('wire:id')).$refresh();
    });
    assert.equal(historyLoads(await refresh), 0);
    assert.equal(await rows.count(), 0);
  };

  return { openHistory, assertClosedHistory, wireRequests: () => wireRequests };
}

async function useTabs({ context, page, waitBadge }, expected) {
  // Browser timers run in Chromium. Advance its clock rather than shorten
  // production polling, Retry-After or AbortController timings.
  const other = await context.newPage();
  const otherBell = other.getByTestId('staff-notifications-trigger');
  const otherTray = other.getByTestId('staff-notifications-tray').locator('.fi-modal-window');
  const otherRows = other.getByTestId('staff-notification-row');
  const badgeOn = (expected, tab = other) => tab.waitForFunction(n => {
    const element = document.querySelector('[data-testid=staff-notifications-count]');
    return n === 0 ? !element?.getClientRects().length : element?.textContent.trim() === String(n);
  }, expected);
  const advance = async (ms = 30001) => {
    await context.clock.fastForward(ms);
    // Allow Chromium's network instrumentation to deliver a dispatched request.
    await new Promise(resolve => setTimeout(resolve, 75));
  };
  const countResponse = (status, tab = other) => tab.waitForResponse(res => isPoll(res.request()) && res.status() === status, { timeout: 8000 });
  const stage = async (promise, description) => {
    let timer;
    try {
      return await Promise.race([promise, new Promise((_, reject) => {
        timer = setTimeout(() => reject(new Error(description)), 6500);
      })]);
    } finally {
      clearTimeout(timer);
    }
  };
  let otherAttempts = 0;
  let mainAttempts = 0;
  let maxOtherInFlight = 0;
  const otherInFlight = new Set();
  page.on('request', req => { if (isPoll(req)) mainAttempts++; });
  other.on('request', req => {
    if (!isPoll(req)) return;
    otherAttempts++;
    otherInFlight.add(req);
    maxOtherInFlight = Math.max(maxOtherInFlight, otherInFlight.size);
  });
  other.on('requestfinished', req => otherInFlight.delete(req));
  other.on('requestfailed', req => otherInFlight.delete(req));
  const countRoute = '**/office/staff-notifications/unread';
  let responseMode;
  let heldPollStarted;
  let releaseHeldPoll;
  let heldPollBarrier;
  await other.route(countRoute, async route => {
    const mode = responseMode;
    if (!mode) return route.continue();
    responseMode = undefined;
    if (mode === 'timeout') {
      heldPollStarted();
      await heldPollBarrier;
      return route.abort().catch(() => {});
    }
    if (mode === 429) return route.fulfill({ status: mode, headers: { 'Retry-After': '65' }, json: {} });
    return route.fulfill({ status: mode, json: {} });
  });

  // The pinned Playwright clock is shared by all pages in this context.
  await context.clock.install();
  await page.reload();
  await waitBadge(expected);
  await other.goto(origin + '/office/products/1/edit');
  await other.bringToFront();
  await otherBell.waitFor();
  await badgeOn(expected);
  const waitIdle = () => other.waitForFunction(() =>
    window.Alpine.$data(document.querySelector('[data-unread-endpoint]')).request === null, undefined, { timeout: 6500 });

  return { other, otherBell, otherTray, otherRows, badgeOn, advance, countResponse, stage, waitIdle,
    mainAttempts: () => mainAttempts, otherAttempts: () => otherAttempts, maxOtherInFlight: () => maxOtherInFlight,
    setResponseMode: mode => { responseMode = mode; }, getResponseMode: () => responseMode,
    holdNextTimeout: () => {
      const held = new Promise(resolve => { heldPollStarted = resolve; });
      heldPollBarrier = new Promise(resolve => { releaseHeldPoll = resolve; });
      return { held, release: releaseHeldPoll };
    },
  };
}

try {
  await scenario('Filament Chromium: адаптивность, история, изменение товара и 503 без повтора', null,
    async ({ page, trigger, tray, badge, rows, seenPolls, getSession, session, waitBadge, reads, onCleanup }) => {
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
      const lock = spawn('php', [helper, 'lock-cookie']);
      const stopped = once(lock, 'exit');
      onCleanup(async () => { if (!lock.stdin.writableEnded && !lock.stdin.destroyed) lock.stdin.end('release\n'); await stopped; });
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
      const refreshUnderLock = await page.request.get(origin + '/office/staff-notifications/unread', {
        headers: { Accept: 'application/json' },
      });
      assert.equal(refreshUnderLock.status(), 200, 'GET счётчика не должен ждать блокировку записи сессии.');
      assert.equal((await refreshUnderLock.json()).count, 40);
      const reading = page.getByTestId('staff-notification-read').first();
      const deniedPromise = page.waitForResponse(response => response.request().method() === 'POST'
        && response.url().includes('/livewire/') && response.status() === 503);
      await reading.click();
      assert.equal((await deniedPromise).headers()['retry-after'], '1');
      assert.deepEqual(await getSession(), session);
      lock.stdin.end('release\n');
      assert.equal((await stopped)[0], 0);
      await waitBadge(40);
      await page.waitForTimeout(750);
      assert.equal(reads.count, 1, 'Отклонённая отметка не должна повторяться автоматически.');
      const current = await page.request.get(origin + '/office/staff-notifications/unread');
      assert.equal(current.status(), 200);
      assert.equal((await current.json()).count, 40);
      if (!(await tray.isVisible())) {
        await trigger.click();
        await tray.waitFor({ state: 'visible' });
      }
      const firstRead = page.getByTestId('staff-notification-read').first();
      const firstReadId = await firstRead.evaluate(button => button.closest('[data-notification-id]').dataset.notificationId);
      await firstRead.click();
      await waitBadge(39);
      // A Livewire event updates the badge before morphing the row. Wait for
      // the user-visible row commit before starting the next independent action.
      await rows.and(page.locator('[data-notification-id="' + firstReadId + '"][data-unread=false]')).waitFor();
      const markAllResponse = page.waitForResponse(item =>
        item.request().method() === 'POST' && item.request().url().includes('/livewire/')
          && (item.request().postDataJSON()?.components ?? [])
            .some(component => component.calls?.some(call => call.method === 'markAllRead')), { timeout: 8000 });
      await page.getByTestId('staff-notifications-read-all').click();
      const afterMarkAll = await markAllResponse;
      assert.equal(afterMarkAll.status(), 200, 'Массовая отметка должна завершиться HTTP 200.');
      const serverAfterMarkAll = await page.request.get(origin + '/office/staff-notifications/unread', {
        headers: { Accept: 'application/json' },
      });
      assert.equal(serverAfterMarkAll.status(), 200, 'GET после массовой отметки: ' + JSON.stringify({
        errorClass: serverAfterMarkAll.headers()['x-staff-smoke-error-class'],
        code: serverAfterMarkAll.headers()['x-staff-smoke-error-code'],
      }));
      assert.equal((await serverAfterMarkAll.json()).count, 0, 'После успешного POST серверный счётчик должен быть пуст.');
      const markAllPayload = await afterMarkAll.json();
      const dispatchedCount = markAllPayload.components
        ?.flatMap(component => component.effects?.dispatches ?? [])
        .find(event => event.name === 'staff-notification-count-updated')?.params?.count;
      assert.equal(dispatchedCount, 0, 'Успешная массовая отметка должна доставить клиенту событие с нулём.');
      try {
        await waitBadge(0);
      } catch (error) {
        const browserBadge = await trigger.evaluate(button => {
          let root = button;
          while (root && !root.hasAttribute('wire:id')) root = root.parentElement;
          const state = window.Alpine.$data(root);
          return {
            componentBadge: window.Livewire.find(root.getAttribute('wire:id')).$get('badge'),
            alpineCount: state.count,
            blocked: state.blocked,
            disposed: state.disposed,
            label: button.getAttribute('aria-label'),
          };
        });
        throw new Error('Счётчик сервера 0, но браузер сохранил видимый бейдж: ' + JSON.stringify({
          badge: await badge.allTextContents(),
          polls: seenPolls.slice(-5),
          browserBadge,
        }), { cause: error });
      }
      await page.reload();
      await waitBadge(0);
      await page.goto(origin + '/office');
      await trigger.click();
      await rows.first().waitFor();
      const targetResponse = page.waitForResponse(item =>
        item.request().method() === 'POST' && item.request().url().includes('/livewire/')
          && (item.request().postDataJSON()?.components ?? [])
            .some(component => component.calls?.some(call => call.method === 'openTarget')));
      await page.getByTestId('staff-notification-target').first().click();
      assert.equal((await targetResponse).headers()['x-staff-smoke-history-queries'], '0',
        'Переход к объекту не должен повторно читать историю.');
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
      const coordination = process.env.STAFF_SMOKE_OVERLAP_DIR;
      assert(coordination, 'Не настроена координация отдельных HTTP-воркеров.');
      const ready = coordination + '/ready';
      const release = coordination + '/release';
      let refreshFinished = false;
      const refreshPromise = page.evaluate(async () => {
        const response = await fetch('/office/staff-notifications/unread', {
          credentials: 'same-origin',
          headers: { Accept: 'application/json', 'X-Staff-Smoke-Overlap': 'count' },
          cache: 'no-store',
        });
        return { status: response.status, worker: response.headers.get('x-staff-smoke-worker'), payload: await response.json() };
      }).finally(() => { refreshFinished = true; });
      let saved;
      try {
        const deadline = Date.now() + 5000;
        while ((!existsSync(ready) || !readFileSync(ready, 'utf8').trim()) && Date.now() < deadline) {
          if (refreshFinished) break;
          await new Promise(resolve => setTimeout(resolve, 20));
        }
        assert(existsSync(ready) && !refreshFinished, 'Реальный GET должен обработаться и остаться незавершённым до сохранения.');
        await page.getByRole('button', { name: 'Сохранить', exact: true }).click();
        saved = await saveResponse;
        assert.equal(saved.status(), 200);
        const refreshPid = readFileSync(ready, 'utf8').trim();
        assert.match(refreshPid, /^\d+$/);
        assert.match(saved.headers()['x-staff-smoke-worker'], /^\d+$/);
        assert.notEqual(saved.headers()['x-staff-smoke-worker'], refreshPid);
        assert(!refreshFinished, 'Сохранение должно завершиться, пока реальный GET в полёте.');
      } finally {
        writeFileSync(release, '');
      }
      const refresh = await refreshPromise;
      assert.equal(refresh.worker, readFileSync(ready, 'utf8').trim());
      assert.equal(refresh.status, 200);
      assert.equal(refresh.payload.count, 0);
      assert.equal(saved.status(), 200);
      assert.equal(JSON.parse(execFileSync('php', [helper, 'name'], { encoding: 'utf8' })), productName);
      assert.deepEqual(await getSession(), session);


    });

  await scenario('Четыре пути закрытия, восстановление фокуса и отсутствие SQL истории', ['80', '3'], async env => {
    const { page, tray } = env;
    const { openHistory, assertClosedHistory, wireRequests } = await closureTools(env);
    for (const [label, close] of [
      ['кнопка', () => tray.locator('.fi-modal-close-btn').click()],
      ['Escape', () => page.keyboard.press('Escape')],
      ['внешний клик', async () => {
        if (!(await page.getByTestId('staff-notifications-tray').locator('.fi-modal-window-ctn.fi-clickable').count())) return false;
        await page.mouse.click(24, 240);
      }],
      ['штатное событие', () => page.evaluate(() => window.dispatchEvent(new CustomEvent('close-modal', {
        detail: { id: 'staff-notifications-center' },
      })))],
    ]) {
      await openHistory();
      const requestsBeforeClose = wireRequests();
      const didClose = await close();
      if (didClose === false) {
        await page.keyboard.press('Escape');
        console.log('SKIP: внешний клик закрытия отключён у Filament.');
      }
      await assertClosedHistory(requestsBeforeClose, label);
      console.log('PASS: закрытие (' + label + '), восстановление фокуса, SQL истории 0 при повторном рендере.');
    }


  });

  await scenario('Escape во время реальной отметки: одна мутация, фокус и закрытая история', ['101', '3'], async env => {
    const { page, tray, rows, waitBadge, reads } = env;
    const { openHistory, assertClosedHistory, wireRequests } = await closureTools(env);
    await openHistory();
    await waitBadge(3);
    assert((await rows.first().textContent()).match(/запись 10[123]/), 'После открытия виден вновь созданный набор.');

    // A read already accepted by the server may finish after the user closes the tray.
    // Hold only the HTTP response, not the database/session or actual Livewire action.
    let markStarted;
    let releaseMark;
    const markHeld = new Promise(resolve => { markStarted = resolve; });
    const heldMarkBarrier = new Promise(resolve => { releaseMark = resolve; });
    const holdMarkResponse = async route => {
      if (!calls(route.request(), 'markRead')) return route.continue();
      try {
        const response = await route.fetch();
        markStarted(response.status());
        await heldMarkBarrier;
        await route.fulfill({ response });
      } catch (error) {
        markStarted(error);
        throw error;
      }
    };
    await page.route('**/livewire/update', holdMarkResponse);
    const beforeRead = reads.count;
    const beforeRace = wireRequests();
    const markDone = page.waitForResponse(item => calls(item.request(), 'markRead'));
    try {
      await page.getByTestId('staff-notification-read').first().click();
      assert.equal(await Promise.race([markHeld, new Promise(resolve => setTimeout(() => resolve('timeout'), 7000))]), 200);
      await page.keyboard.press('Escape');
      await tray.waitFor({ state: 'hidden' });
    } finally {
      releaseMark();
    }
    assert.equal((await markDone).status(), 200);
    await page.unroute('**/livewire/update', holdMarkResponse);
    await assertClosedHistory(beforeRace + 1);
    assert.equal(reads.count - beforeRead, 1);
    await waitBadge(2);


  });

  await scenario('Две вкладки: устаревшие ответы, 429/503 и отмена зависшего GET', ['201', '2'], async env => {
    const { page } = env;
    const { other, otherBell, otherTray, badgeOn, advance, countResponse, stage, waitIdle,
      mainAttempts, otherAttempts, maxOtherInFlight, setResponseMode, holdNextTimeout } = await useTabs(env, 2);
    // Two tabs share the same login. Each active tab can reach the real endpoint.
    const pollActiveTab = async (tab, attempts, name) => {
      const statuses = [];
      const failedRequests = [];
      const onResponse = response => {
        if (isPoll(response.request())) statuses.push(response.status());
      };
      const onRequestFailed = request => {
        if (isPoll(request)) failedRequests.push(request.failure()?.errorText ?? 'UNKNOWN');
      };
      tab.on('response', onResponse);
      tab.on('requestfailed', onRequestFailed);
      let before = attempts();
      try {
        // Verify there is no previous request before arming the new observation.
        // bringToFront does not itself assert document.visibilityState, while
        // the production interval deliberately skips hidden/in-flight tabs.
        await tab.waitForFunction(() => {
          const root = document.querySelector('[data-unread-endpoint]');
          const state = root && window.Alpine?.$data(root);
          return state?.request === null && state.interval != null && !state.blocked && !state.disposed;
        }, undefined, { polling: 50, timeout: 6500 });
        before = attempts();
        const response = countResponse(200, tab).then(value => ({ value }), error => ({ error }));
        await tab.bringToFront();
        await tab.waitForFunction(() => document.visibilityState === 'visible' && !document.hidden,
          undefined, { timeout: 6500 });
        // The shared clock is running: a natural tick after activation is also
        // valid. Do not fast-forward a second tick if polling already started.
        if (attempts() === before) await advance();
        const outcome = await response;
        if (outcome.error) throw outcome.error;
        assert.equal((await outcome.value.json()).count, 2);
        assert.equal(attempts() - before, 1, 'Active tab must send exactly one poll.');
      } catch (error) {
        const state = await tab.evaluate(() => {
          const root = document.querySelector('[data-unread-endpoint]');
          const data = root ? window.Alpine?.$data(root) : null;
          return { visibility: document.visibilityState, hidden: document.hidden,
            initialized: Boolean(data), request: Boolean(data?.request),
            blocked: data?.blocked ?? null, retryAt: data?.retryAt ?? null };
        }).catch(() => ({ unavailable: true }));
        throw new Error('Опрос активной вкладки (' + name + '): ' + JSON.stringify({
          state, attempts: attempts() - before, statuses, failedRequests,
        }), { cause: error });
      } finally {
        tab.off('response', onResponse);
        tab.off('requestfailed', onRequestFailed);
      }
    };
    await pollActiveTab(page, mainAttempts, 'main');
    await pollActiveTab(other, otherAttempts, 'other');

    // An older HTTP count must not overwrite the newer count produced by a real
    // markRead action in that very component.
    await otherBell.click();
    await otherTray.waitFor({ state: 'visible' });
    const armOldResponse = () => other.evaluate(() => {
      // Let Chromium perform the real HTTP request and receive the real response.
      // Hold its resolution to the component at the JavaScript boundary only.
      const nativeFetch = window.fetch;
      const state = window.__staffSmokeStale = { captured: null, delivered: false, examined: false, release: null, signal: null, root: null, abortedAt: null };
      const gate = new Promise(resolve => { state.release = resolve; });
      window.fetch = async function (input, ...options) {
        const url = new URL(input instanceof Request ? input.url : input, location.href);
        if (url.pathname !== '/office/staff-notifications/unread') return nativeFetch.call(this, input, ...options);
        window.fetch = nativeFetch;
        state.root = document.querySelector('[data-unread-endpoint]');
        state.signal = options[0]?.signal;
        state.signal?.addEventListener('abort', () => { state.abortedAt = Date.now(); }, { once: true });
        const response = await nativeFetch.call(window, input, ...options);
        state.captured = { status: response.status, count: (await response.clone().json()).count };
        const nativeOk = Object.getOwnPropertyDescriptor(Response.prototype, 'ok').get;
        Object.defineProperty(response, 'ok', { get() {
          state.examined = true;
          return nativeOk.call(this);
        } });
        await gate;
        state.delivered = true;
        return response;
      };
    });
    const refreshInComponent = () => otherBell.evaluate(button => {
      const root = button.closest('[data-unread-endpoint]');
      void window.Alpine.$data(root).refreshBadge();
    });
    for (const liveMutation of [false, true]) {
      const label = liveMutation ? 'реальная отметка' : 'проверка epoch без Livewire morph';
      await waitIdle();
      await armOldResponse();
      const beforeStale = otherAttempts();
      let beforeDelivery;
      try {
        // Call the exact method used by regular polling; don't jump the clock
        // while deliberately holding this response at the browser JS boundary.
        await refreshInComponent();
        await other.waitForFunction(() => window.__staffSmokeStale.captured !== null, undefined, { timeout: 6500 });
        assert.deepEqual(await other.evaluate(() => window.__staffSmokeStale.captured), { status: 200, count: 2 });
        assert.equal(otherAttempts() - beforeStale, 1);
        if (liveMutation) {
          const marked = other.waitForResponse(item => calls(item.request(), 'markRead'), { timeout: 6500 });
          await other.getByTestId('staff-notification-read').first().click({ timeout: 6500 });
          assert.equal((await marked).status(), 200, 'Открытый центр должен успешно отметить одну запись.');
        } else {
          await otherBell.evaluate(button => {
            // Deliver the normal count-update event without replacing the component.
            button.dispatchEvent(new CustomEvent('staff-notification-count-updated', {
              bubbles: true, detail: { count: 1 },
            }));
          });
        }
        await stage(badgeOn(1), 'Новый результат не отрисован до отложенного GET: ' + label);
        beforeDelivery = await otherBell.evaluate(button => {
          const root = button.closest('[data-unread-endpoint]');
          const active = window.Alpine.$data(root).request;
          const held = window.__staffSmokeStale;
          return { sameRoot: held.root === root, requestPresent: active !== null,
            sameSignal: !!held.signal && active?.signal === held.signal,
            signalPresent: !!held.signal, oldAborted: held.signal?.aborted ?? null,
            abortedAt: held.abortedAt, delivered: held.delivered, examined: held.examined };
        });
        assert(beforeDelivery.signalPresent && !beforeDelivery.delivered && !beforeDelivery.examined,
          'Старый реальный GET ещё удерживается браузерной проверкой: ' + JSON.stringify(beforeDelivery));
        if (!liveMutation) {
          assert(beforeDelivery.sameRoot && beforeDelivery.sameSignal && !beforeDelivery.oldAborted,
            'Для независимой проверки epoch исходный запрос должен остаться жив: ' + JSON.stringify(beforeDelivery));
        }
      } finally {
        await other.evaluate(() => window.__staffSmokeStale.release());
      }
      await other.waitForFunction(requireExamination => {
        const root = document.querySelector('[data-unread-endpoint]');
        const held = window.__staffSmokeStale;
        return held.delivered && (held.examined || (!requireExamination && held.signal.aborted))
          && window.Alpine.$data(root).request === null;
      }, !liveMutation || !beforeDelivery.oldAborted, { timeout: 6500 });
      assert.equal((await other.getByTestId('staff-notifications-count').textContent()).trim(), '1',
        'Старый ответ не заменяет свежий счётчик: ' + label);
      if (!liveMutation) {
        // The client-side epoch test did not write anything. Read back 2 from
        // the actual server before testing a real Livewire mutation.
        await refreshInComponent();
        await badgeOn(2);
      } else {
        const actual = await other.request.get(origin + '/office/staff-notifications/unread', {
          headers: { Accept: 'application/json' },
        });
        assert.equal(actual.status(), 200);
        assert.equal((await actual.json()).count, 1);
      }
      console.log('PASS: устаревший счётчик (' + label + '), прежний запрос '
        + (beforeDelivery.oldAborted ? 'отменён при смене состояния' : 'доставлен и проверен без перезаписи') + '.');
    }

    setResponseMode(429);
    const throttled = countResponse(429);
    await advance();
    await throttled;
    const after429 = otherAttempts();
    await advance();
    await advance();
    assert.equal(otherAttempts(), after429, 'Retry-After: 65 должен подавить два регулярных опроса.');
    const afterThrottle = countResponse(200);
    await advance();
    await afterThrottle;
    assert.equal(otherAttempts() - after429, 1);
    console.log('PASS: HTTP 429 соблюдает Retry-After: 65 с без преждевременного GET.');

    setResponseMode(503);
    const unavailable = countResponse(503);
    await advance();
    await unavailable;
    await badgeOn(1);
    const afterUnavailable = countResponse(200);
    await advance();
    await afterUnavailable;
    console.log('PASS: HTTP 503 не блокирует следующий штатный GET.');

    const { held, release } = holdNextTimeout();
    setResponseMode('timeout');
    const timeoutFailure = other.waitForEvent('requestfailed', { predicate: isPoll, timeout: 8000 });
    try {
      await advance();
      await held;
      await advance(8001);
      assert.match((await timeoutFailure).failure()?.errorText, /ERR_ABORTED/);
    } finally {
      release();
    }
    const afterTimeout = countResponse(200);
    await advance();
    await afterTimeout;
    console.log('PASS: Chromium отменил зависший GET и выполнил следующий GET.');

    assert.equal(maxOtherInFlight(), 1, 'Один компонент не запускает параллельные чтения счётчика.');

  });

  await scenario('401/403 с удалением истории и 419 с подтверждением или отказом', ['301', '1'], async env => {
    const { other, otherBell, otherTray, otherRows, badgeOn, advance, countResponse, waitIdle,
      otherAttempts, maxOtherInFlight, getResponseMode, setResponseMode } = await useTabs(env, 1);
    // Terminal authorization response: history must disappear from the DOM,
    // not merely be obscured; subsequent polling stays suspended until reload.
    const denyAndVerify = async (status, requestDenial) => {
      if (!(await otherTray.isVisible())) {
        await otherBell.click();
        await otherTray.waitFor({ state: 'visible' });
      }
      await otherRows.first().waitFor();
      await other.bringToFront();
      await waitIdle();
      await requestDenial();
      const denied = countResponse(status);
      const processed = await otherBell.evaluate(async button => {
        const root = button.closest('[data-unread-endpoint]');
        const old = window.Alpine.$data(root);
        const nativeFetch = window.fetch;
        const probe = { received: null, statusReads: 0 };
        window.fetch = async (...args) => {
          window.fetch = nativeFetch;
          const response = await nativeFetch.call(window, ...args);
          const nativeStatus = Object.getOwnPropertyDescriptor(Response.prototype, 'status').get;
          probe.received = nativeStatus.call(response);
          Object.defineProperty(response, 'status', { get() {
            probe.statusReads++;
            return nativeStatus.call(this);
          } });
          return response;
        };
        try {
          await old.refreshBadge();
        } finally {
          window.fetch = nativeFetch;
        }
        const currentRoot = document.querySelector('[data-unread-endpoint]');
        const current = window.Alpine.$data(currentRoot);
        const currentBell = currentRoot.querySelector('[data-staff-trigger]');
        const currentBadge = currentBell.querySelector('[data-staff-badge]');
        return { ...probe, sameRoot: currentRoot === root, tabVisibility: document.visibilityState,
          old: { count: old.count, blocked: old.blocked, disposed: old.disposed, active: !!old.request },
          current: { count: current.count, blocked: current.blocked, disposed: current.disposed, active: !!current.request },
          badge: { hidden: currentBadge.hidden, rects: currentBadge.getClientRects().length, label: currentBell.getAttribute('aria-label') } };
      });
      const respondedWith = (await denied).status();
      assert.equal(respondedWith, status);
      assert(processed.received === status && processed.statusReads > 0 && getResponseMode() === undefined,
        'Штатный компонент должен получить и разобрать HTTP ' + status + ': ' + JSON.stringify(processed));
      assert(processed.current.blocked === status && processed.current.count === 0 && !processed.current.active
        && processed.badge.hidden && processed.badge.rects === 0,
      'Текущая панель должна скрыть счётчик после HTTP ' + status + ': ' + JSON.stringify(processed));
      await badgeOn(0);
      await otherTray.waitFor({ state: 'hidden' });
      await other.waitForFunction(() => !document.querySelector('[data-testid=staff-notification-row]'));
      const afterDenial = otherAttempts();
      await advance(90001);
      assert.equal(otherAttempts(), afterDenial, 'Старый компонент не возобновляет опрос сам.');
    };
    await denyAndVerify(401, () => { setResponseMode(401); });
    console.log('PASS: HTTP 401 очистил панель и остановил старый опрос.');
    await other.reload();
    await badgeOn(1);
    try {
      await denyAndVerify(403, () => execFileSync('php', [fixture, 'revoke-panel']));
    } finally {
      execFileSync('php', [fixture, 'restore-panel']);
    }
    const beforeRestoredReload = otherAttempts();
    await advance(60001);
    assert.equal(otherAttempts(), beforeRestoredReload);
    await other.reload();
    await badgeOn(1);
    const restored = countResponse(200);
    await advance();
    await restored;
    console.log('PASS: реальный HTTP 403, очистка панели и штатный GET после восстановления прав.');
    await otherBell.click();
    await otherRows.first().waitFor();

    setResponseMode(419);
    const expired = countResponse(419);
    const confirmReload = other.waitForEvent('dialog').then(async dialog => {
      assert.equal(dialog.type(), 'confirm', '419 запрашивает штатное подтверждение перезагрузки.');
      await dialog.accept();
    });
    const nativeReload = other.waitForEvent('framenavigated', {
      predicate: frame => frame === other.mainFrame(),
    });
    await advance();
    await expired;
    await confirmReload;
    await nativeReload;
    await other.waitForLoadState('load');
    await badgeOn(1);
    // The full navigation starts with a server-rendered badge. Do not advance
    // the injected clock until Alpine has actually installed the new interval.
    await other.waitForFunction(() => {
      const root = document.querySelector('[data-unread-endpoint]');
      const state = root && window.Alpine?.$data(root);
      return document.visibilityState === 'visible' && state?.interval != null && !state.blocked && !state.disposed;
    }, undefined, { timeout: 8000 });
    const beforeRecoveredPoll = otherAttempts();
    const recovered = countResponse(200);
    await advance();
    await recovered;
    await waitIdle();
    assert.equal(otherAttempts() - beforeRecoveredPoll, 1, 'Новый центр запускает один GET после перезагрузки.');
    console.log('PASS: HTTP 419, подтверждение, реальная навигация и штатный GET после загрузки.');
    setResponseMode(419);
    const refused = countResponse(419);
    const dismissReload = other.waitForEvent('dialog').then(async dialog => {
      assert.equal(dialog.type(), 'confirm');
      await dialog.dismiss();
    });
    let refusedNavigations = 0;
    other.on('framenavigated', frame => { if (frame === other.mainFrame()) refusedNavigations++; });
    await advance();
    await refused;
    await dismissReload;
    await badgeOn(0);
    const afterRefusal = otherAttempts();
    await advance(90001);
    assert.equal(otherAttempts(), afterRefusal, 'Отклонённая перезагрузка не запускает цикл 419.');
    assert.equal(refusedNavigations, 0);
    assert.equal(maxOtherInFlight(), 1, 'Один компонент не запускает параллельные чтения счётчика.');

  });
  await scenario('N03: новый заказ, подписка, история и переход', null, async ({ page, trigger, tray, rows, waitBadge }) => {
    execFileSync('php', [fixture, 'reset-unread']);
    async function seedOrder(subscription=null) {
      // Синтетическая CLI запись не должна конкурировать с heartbeat/poll SQLite.
      // Проверка N03 всегда загружала страницу заново после seed; сохраняем этот контракт.
      await page.waitForLoadState('networkidle');
      await page.goto('about:blank');
      await page.waitForLoadState('networkidle');
      if(subscription)execFileSync('php',[fixture,subscription]);
      const raw=execFileSync('php',[fixture,'new-order'],{encoding:'utf8'});
      let order;
      try{order=JSON.parse(raw);}catch(error){
        console.error('N03 fixture output diagnostic', JSON.stringify({
          json: false, laravelException: raw.includes('Illuminate'),
          sqlState: raw.match(/SQLSTATE\[([A-Za-z0-9]{5})\]/)?.[1] ?? null,
        }));
        throw new Error('N03: команда подготовки заказа не вернула JSON');
      }
      await page.goto(origin+'/office/products/1/edit');
      return order;
    }
    const first = await seedOrder();
    await waitBadge(1);
    await trigger.click();
    await tray.waitFor({ state: 'visible' });
    const row = rows.filter({ hasText: first.number });
    await row.waitFor();
    await page.screenshot({ path: artifacts + '/n03-order.png' });
    const ignored = await seedOrder('unsubscribe-orders');
    await waitBadge(1);
    await trigger.click();
    await tray.waitFor({ state: 'visible' });
    await row.waitFor();
    assert.equal(await rows.filter({ hasText: ignored.number }).count(), 0);
    const second = await seedOrder('subscribe-orders');
    await waitBadge(2);
    await trigger.click();
    await tray.waitFor({ state: 'visible' });
    const newest = rows.filter({ hasText: second.number });
    await newest.waitFor();
    const mark = page.waitForResponse(item => calls(item.request(), 'markRead'));
    await newest.getByTestId('staff-notification-read').click();
    assert.equal((await mark).status(), 200);
    await waitBadge(1);
    await Promise.all([
      page.waitForURL(url => url.pathname === '/office/orders/' + second.id && url.searchParams.get('staff_notification') === '1'),
      newest.getByTestId('staff-notification-target').click(),
    ]);
    await page.screenshot({ path: artifacts + '/n03-order-target.png' });
    const targetUrl = page.url();
    // Проверяем прямой вход без авторизации в действительно независимой сессии.
    // Очистка cookies у активной страницы гоняется с её in-flight session responses.
    await page.close();
    const anonymous = await browser.newContext({
      viewport: { width: 1440, height: 950 },
      extraHTTPHeaders: { 'X-Staff-Smoke-Scenario': String(selectedScenario) },
    });
    try {
      assert.equal((await anonymous.cookies()).length, 0, 'Контекст прямого входа должен быть новым');
      const session = await anonymous.request.get(origin + '/office/session-status', { headers: { Accept: 'application/json' } });
      assert.equal(session.status(), 401, 'Прямой вход проверяется без авторизации');
      const loginPage = await anonymous.newPage();
      await loginPage.addInitScript(() => { if (!localStorage.getItem('theme')) localStorage.setItem('theme', 'light'); });
      const navigation = await loginPage.goto(targetUrl);
      console.log('N03 анонимный переход:', JSON.stringify({status:navigation?.status(),path:new URL(loginPage.url()).pathname}));
      await loginPage.waitForURL(url => url.pathname.endsWith('/login'));
      await loginPage.locator('input[type=email]').fill('admin-session-smoke@example.test');
      await loginPage.locator('input[type=password]').fill('browser-smoke-only');
      const loginResponses = [];
      const observeLogin = response => {
        if (calls(response.request(), 'authenticate')) loginResponses.push(response.status());
      };
      loginPage.on('response', observeLogin);
      try {
        await Promise.all([
          loginPage.waitForURL(url => url.pathname === '/office/orders/' + second.id && url.searchParams.get('staff_notification') === '1'),
          loginPage.locator('form button[type=submit]').click(),
        ]);
      } catch (error) {
        console.error('N03 повторный вход:', JSON.stringify({
          path: new URL(loginPage.url()).pathname,
          statuses: loginResponses,
          alerts: (await loginPage.getByRole('alert').allTextContents()).map(text => text.trim().slice(0, 200)),
        }));
        await loginPage.screenshot({ path: artifacts + '/n03-login-failure.png' });
        throw error;
      } finally {
        loginPage.off('response', observeLogin);
      }
      await loginPage.screenshot({ path: artifacts + '/n03-order-login-return.png' });
    } finally {
      await anonymous.close();
    }

  });
  if (failures.length) throw new AggregateError(failures, 'Не прошли проверки Chromium: ' + failures.map(item => item.message).join('; '));
} finally {
  await browser.close();
}
