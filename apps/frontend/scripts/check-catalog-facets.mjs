/**
 * Контролируемый A05.2: настоящая SSR-сборка + Chromium, управляемый ответ фасетов.
 * Из apps/frontend:
 *   VITE_API_BASE_URL=http://127.0.0.1:18472/api/v1 npm run build:ssr
 *   PLAYWRIGHT_MODULE=/absolute/path/to/playwright/index.mjs CHROME=/path/to/chrome \
 *     node scripts/check-catalog-facets.mjs
 * Если сборка кладёт клиент в Laravel public, создайте внутри dist ссылку
 * client -> ../../../services/backend/public, как в остальных SSR-замерах A05.
 */
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { writeFile } from 'node:fs/promises';
import { createServer } from 'node:http';
import { fileURLToPath } from 'node:url';

const { chromium } = await import(process.env.PLAYWRIGHT_MODULE ?? 'playwright');
const apiPort = Number(process.env.A05_FACETS_API_PORT ?? 18472);
const appPort = Number(process.env.A05_FACETS_APP_PORT ?? 18473);
const apiOrigin = 'http://127.0.0.1:' + apiPort;
const appOrigin = 'http://127.0.0.1:' + appPort;
const category = { id: 99, name: 'Стулья', slug: 'chairs', children: [], products_count: 8 };
const manufacturer = 'Мебельная фабрика северо-западного региона';
const products = Array.from({ length: 8 }, (_, i) => ({
  id: 100 + i, name: 'Тестовый товар ' + i, slug: 'fixture-chair-' + i, sku: 'TEST-' + i,
  price: 8500 + i, stock: 8, in_stock: true, stock_known: true, images: [], variants: [],
  colors: [], specifications: [],
}));
const filters = {
  price: { min: 500, max: 15000 },
  attributes: [], colors: [{ id: 7, slug: 'oak', name: 'Дуб натурального оттенка' }], sizes: [],
  manufacturers: [{ id: 1, slug: 'fixture', name: manufacturer }],
  dimensions: { width: { min: 500, max: 1500 } }, has_sale: true,
};

let pendingFacetResponse;
let facetRequests = 0;
const fixture = createServer((request, response) => {
  const path = new URL(request.url, apiOrigin).pathname;
  response.setHeader('Access-Control-Allow-Origin', appOrigin);
  response.setHeader('Access-Control-Allow-Credentials', 'true');
  response.setHeader('Access-Control-Allow-Headers', request.headers['access-control-request-headers'] ?? 'content-type');
  response.setHeader('Access-Control-Allow-Methods', 'GET, OPTIONS');
  if (request.method === 'OPTIONS') return response.writeHead(204).end();
  const send = (body) => response.writeHead(200, { 'Content-Type': 'application/json' }).end(JSON.stringify(body));
  if (path.endsWith('/products/filters')) {
    if (!pendingFacetResponse) return send({ filters });
    facetRequests++;
    const gate = pendingFacetResponse;
    return gate.then(() => !response.destroyed && send({ filters }));
  }
  if (path.endsWith('/categories/chairs')) return send({ category });
  if (path.endsWith('/categories')) return send({ data: [category] });
  if (path.endsWith('/tree')) return send({ tree: [] });
  if (path.endsWith('/contact')) {
    return send({ contact: { social_networks: [], phones: [], working_hours: [] } });
  }
  if (path.endsWith('/products')) {
    return send({ data: products, meta: { current_page: 1, last_page: 1, per_page: 24, total: 8 } });
  }
  return send({ data: [] });
});

await new Promise((resolve, reject) => fixture.once('error', reject).listen(apiPort, '127.0.0.1', resolve));
const server = spawn(process.execPath, ['--import', 'tsx', '--input-type=module', '-e',
  "const {createServer}=await import('./server/index.ts');(await createServer()).listen(process.env.PORT,'127.0.0.1')"], {
  cwd: fileURLToPath(new URL('../', import.meta.url)),
  env: { ...process.env, NODE_ENV: 'production', PORT: String(appPort), API_SSR_BASE_URL: apiOrigin + '/api/v1' },
  stdio: ['ignore', 'ignore', 'inherit'],
});

let browser;
const rows = [];
try {
  for (let attempt = 0; ; attempt++) {
    if (server.exitCode !== null || attempt >= 80) throw Error('SSR-сервер не запустился');
    const response = await fetch(appOrigin + '/').catch(() => null);
    if (response?.ok) break;
    await new Promise((resolve) => setTimeout(resolve, 150));
  }
  browser = await chromium.launch({ executablePath: process.env.CHROME || undefined });
  const cases = [979, 980, 1024, 1152, 1239, 1240, 1366].map((width) => ({ width, search: '' }));
  cases.push({ width: 1024, search: '?manufacturers=fixture&colors=oak&width_min=600' });
  for (const { width, search } of cases) {
    // Отдельный документ/SWR-кеш для каждого прогона.
    const context = await browser.newContext({ viewport: { width, height: 900 }, reducedMotion: 'reduce' });
    await context.route(/^https?:\/\/(?!127\.0\.0\.1(?::|\/))/, (route) => route.abort());
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    let release;
    const start = facetRequests;
    pendingFacetResponse = new Promise((resolve) => { release = resolve; });
    try {
      await page.goto(appOrigin + '/catalog/chairs' + search, { waitUntil: 'domcontentloaded' });
      const grid = page.locator('[data-product-shop]').first();
      const all = page.getByRole('button', { name: /^Фильтры(?:, выбрано \d+)?$/ });
      const indicator = all.locator('svg.lucide-loader-circle');
      await indicator.waitFor();
      await grid.waitFor();
      const before = await grid.boundingBox();
      const buttonBefore = await all.boundingBox();
      release();
      await indicator.waitFor({ state: 'hidden' });
      await page.waitForFunction(() => !document.querySelector('[aria-busy=true]'));
      const after = await grid.boundingBox();
      const buttonAfter = await all.boundingBox();
      assert.equal(after.y, before.y, `Смещение товарной сетки: ${width}px${search}`);
      assert.equal(buttonAfter.width, buttonBefore.width);
      assert.equal(buttonAfter.height, buttonBefore.height);
      assert.equal(facetRequests - start, 1, 'Лишний HTTP-запрос фасетов');
      assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth));
      const secondaryVisible = width >= 1240;
      assert.equal(await page.getByRole('button', { name: 'Габариты', exact: true }).count(), Number(secondaryVisible));
      assert.equal(await page.getByRole('button', { name: 'Производители', exact: true }).count(), Number(secondaryVisible));
      if (search) {
        assert.match(await all.getAttribute('aria-label'), /выбрано 3/);
        assert.equal(await page.getByRole('button', { name: 'Убрать фильтр «' + manufacturer + '»' }).count(), 1);
      }
      await all.click();
      const drawer = page.getByRole('dialog', { name: width < 980 ? 'Фильтры' : 'Все фильтры' });
      await drawer.waitFor();
      await drawer.getByRole('textbox', { name: 'Ширина от' }).waitFor();
      await drawer.getByRole('checkbox', { name: manufacturer }).waitFor();
      if (search) assert.ok(await drawer.getByRole('checkbox', { name: manufacturer }).isChecked());
      assert.deepEqual(errors, []);
      rows.push({ width, search, before: before.y, after: after.y, secondaryVisible });
    } finally {
      release();
      pendingFacetResponse = undefined;
      await context.close();
    }
  }
  if (process.env.A05_FACETS_RESULT) await writeFile(process.env.A05_FACETS_RESULT, JSON.stringify(rows, null, 2));
  console.log(rows);
} finally {
  await browser?.close();
  server.kill();
  fixture.closeAllConnections();
  await new Promise((resolve) => fixture.close(resolve));
}
