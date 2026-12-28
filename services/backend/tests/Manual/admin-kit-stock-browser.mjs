import assert from 'node:assert/strict';
import { mkdirSync } from 'node:fs';

// Run after the original session-lock and warehouse browser scenarios.
export async function checkKitStock(page, fixture) {
  const { index, edit } = fixture('kit-stock-seed');
  const origin = new URL(index).origin;
  const context = await page.context().browser().newContext({
    storageState: await page.context().storageState(), viewport: { width: 1440, height: 1000 },
  });
  await context.route('**/*', route => new URL(route.request().url()).origin === origin ? route.continue() : route.abort());
  const tab = await context.newPage();
  try {
    await tab.goto(index);
    const search = tab.locator('.fi-ta-search-field input[type=search]:visible');
    const rows = tab.locator('tbody tr.fi-ta-row');
    const searchFor = async (value) => {
      // Initial page already contains the kit/parent summary, so visibility
      // alone is insufficient to know that the debounced search completed.
      const response = tab.waitForResponse(item => item.request().method() === 'POST'
        && new URL(item.url()).pathname.includes('/livewire/update')
        && item.request().postDataJSON()?.components?.some(component => component.updates?.tableSearch === value));
      await search.fill(value);
      const received = await response;
      assert.equal(received.status(), 200);
      await received.finished();
      await tab.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
      await tab.waitForFunction(() => document.querySelectorAll('tbody tr.fi-ta-row').length === 1);
    };
    await searchFor('SMOKE-KIT');
    const root = rows.filter({ hasText: 'Синтетический комплект остатки' });
    await root.getByText('макс. по ТП', { exact: true }).waitFor();
    assert.equal(await rows.count(), 1);
    await root.getByText('Липецк тест: 213', { exact: true }).waitFor();
    const dir = '/tmp/staff-notifications-browser';
    mkdirSync(dir, { recursive: true });
    await tab.screenshot({ path: `${dir}/kit-stock-parent.png`, animations: 'disabled' });
    await searchFor('SMOKE-KIT-1');
    await root.getByText(/Найдено ТП: Синтетическое ТП 1/).waitFor();
    await root.getByText('Липецк тест: 110', { exact: true }).waitFor();
    assert.equal(await rows.count(), 1);
    assert.equal(await root.getByText('SMOKE-KIT-1', { exact: true }).count(), 1);
    await tab.screenshot({ path: `${dir}/kit-stock-exact-offer.png`, animations: 'disabled' });
    await searchFor('SMOKE-KIT-2');
    await root.getByText(/Найдено ТП: Синтетическое ТП 2/).waitFor();
    await root.getByText('Липецк тест: 187', { exact: true }).waitFor();
    assert.equal(await rows.count(), 1);
    await Promise.all([tab.waitForURL(edit), root.getByText('Синтетический комплект остатки', { exact: true }).click()]);
    console.log('ADMIN_KIT_STOCK_BROWSER_PASS one parent row, exact SKU search, derived per-warehouse and non-additive parent capacity');
  } finally { await context.close(); }
}
