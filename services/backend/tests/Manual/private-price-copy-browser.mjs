import assert from 'node:assert/strict';

// Only the already authenticated local synthetic admin fixture is accepted.
export async function checkPrivatePriceClipboard(page, origin, edit, recordSnapshot) {
  assert.equal(origin, 'http://127.0.0.1:19845');
  assert.equal(process.env.ADMIN_SESSION_BROWSER_SMOKE, '1');
  assert.equal(new URL(edit).origin, origin);
  const initial = recordSnapshot();
  const writes = [];
  const observe = request => {
    if (request.method() !== 'POST' || !new URL(request.url()).pathname.includes('/livewire/update')) return;
    const calls = request.postDataJSON()?.components?.flatMap(component => component.calls || []) || [];
    if (calls.some(call => ['save', 'saveAndStay', 'saveAndRotateLink', 'rotateToken', 'create'].includes(call.method))) writes.push(request);
  };
  page.on('request', observe);
  try {
    await page.context().grantPermissions(['clipboard-read', 'clipboard-write'], { origin });
    await page.goto(edit);
    assert.equal(await page.evaluate(() => window.isSecureContext), true);
    const input = page.getByRole('textbox', { name: 'Ссылка для объявления', exact: true });
    const copy = page.getByRole('button', { name: 'Скопировать ссылку', exact: true });
    const expected = await input.inputValue();
    assert.ok(new URL(expected).origin === origin && new URL(expected).pathname.startsWith('/offer/'), 'Только синтетическая локальная ссылка');
    assert.equal(await copy.getAttribute('type'), 'button');
    const success = page.getByText('Ссылка скопирована', { exact: true });
    const manual = page.getByText(/Не удалось скопировать автоматически/);
    const sentinel = 'synthetic-clipboard-sentinel';

    // Actual secure-context Clipboard API, with a trusted browser click.
    await page.evaluate(value => navigator.clipboard.writeText(value), sentinel);
    await copy.click();
    await success.waitFor();
    assert.ok(await page.evaluate(() => navigator.clipboard.readText()) === expected, 'Реальный буфер содержит всю ссылку после клика');

    // Missing or rejected Clipboard API. A browser may support the fallback copy
    // command or require explicit manual copy. The status must match reality.
    for (const mode of ['unavailable', 'denied']) {
      await page.evaluate(async ({ value, mode }) => {
        await navigator.clipboard.writeText(value);
        Object.defineProperty(navigator, 'clipboard', { configurable: true, value: mode === 'unavailable' ? undefined : {
          writeText: async () => { throw new DOMException('Synthetic permission denial', 'NotAllowedError'); },
        } });
      }, { value: sentinel, mode });
      let copiedByFallback;
      try {
        await copy.click();
        await success.or(manual).waitFor();
        copiedByFallback = await success.isVisible();
        if (!copiedByFallback) {
          assert.equal(await input.evaluate(el => document.activeElement === el && el.selectionStart === 0 && el.selectionEnd === el.value.length), true);
        }
      } finally {
        await page.evaluate(() => { delete navigator.clipboard; });
      }
      assert.ok(await page.evaluate(() => navigator.clipboard.readText()) === (copiedByFallback ? expected : sentinel), 'Резервный режим не сообщает ложное копирование');
      console.log(`PASS: clipboard ${mode}, ${copiedByFallback ? 'legacy copy' : 'manual selection'}.`);
    }

    // Both mechanisms unavailable: do not claim success; select the URL for manual copying.
    await page.evaluate(async value => {
      await navigator.clipboard.writeText(value);
      Object.defineProperty(navigator, 'clipboard', { configurable: true, value: undefined });
      Object.defineProperty(document, 'execCommand', { configurable: true, value: () => false });
    }, sentinel);
    try {
      await copy.click();
      await manual.waitFor();
      assert.equal(await success.isVisible(), false);
      assert.equal(await input.evaluate(el => document.activeElement === el && el.selectionStart === 0 && el.selectionEnd === el.value.length), true);
    } finally {
      await page.evaluate(() => { delete navigator.clipboard; delete document.execCommand; });
    }
    assert.ok(await page.evaluate(() => navigator.clipboard.readText()) === sentinel, 'Неизменённый буфер при отказе обоих механизмов');
    assert.ok(await input.inputValue() === expected, 'Ссылка не изменена');
    assert.equal(writes.length, 0, 'Копирование не сохраняет форму и не перевыпускает ссылку');
    assert.equal(recordSnapshot(), initial, 'Копирование не изменяет запись');
    console.log('PASS: Filament Chromium — clipboard API, fallback, ручное копирование без ложного успеха и без сохранения/перевыпуска.');
  } finally {
    page.off('request', observe);
  }
}
