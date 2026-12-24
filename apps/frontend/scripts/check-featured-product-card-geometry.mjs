/**
 * Контролируемый браузерный тест геометрии реального FeaturedProducts.
 * Из apps/frontend: NODE_PATH=<node_modules с playwright> E2E_CHROMIUM_PATH=<бинарник>
 *   node scripts/check-featured-product-card-geometry.mjs
 * REPORT_ONLY=1 сохраняет исходные измерения без требований к исправлению.
 * E2E_FONT_DIR — каталог со штатными локальными WOFF2 и local-fonts.css.
 */
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { mkdir, readFile, writeFile } from 'node:fs/promises';
import { join } from 'node:path';
import { createServer } from 'vite';

const { chromium } = createRequire(import.meta.url)('playwright');
const reportOnly = !!process.env.REPORT_ONLY;
const evidencePath = process.env.E2E_EVIDENCE;
const fontDir = process.env.E2E_FONT_DIR;
if (evidencePath) await mkdir(evidencePath, { recursive: true });
const scenarioPath = '/__qa/featured-product-card-geometry';
const html =
  '<!doctype html><html lang="ru"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">' +
  (fontDir ? '<link rel="stylesheet" href="/__qa/fonts/local-fonts.css">' : '') +
  '</head><body><div id="root"></div><script type="module" src="/src/test/fixtures/featured-product-card-geometry.tsx"></script></body></html>';
const vite = await createServer({
  define: { 'import.meta.env.VITE_API_BASE_URL': JSON.stringify('/api/v1') },
  server: { host: '127.0.0.1', port: 0 },
  plugins: [
    {
      name: 'featured-geometry-fixture',
      configureServer(server) {
        server.middlewares.use((request, response, next) => {
          const fontFile = request.url?.match(
            /^\/__qa\/fonts\/(local-fonts\.css|[-\w]+\.woff2)$/,
          )?.[1];
          if (fontDir && fontFile) {
            void readFile(join(fontDir, fontFile)).then((content) => {
              response.setHeader(
                'content-type',
                fontFile.endsWith('.css') ? 'text/css' : 'font/woff2',
              );
              response.end(content);
            }, next);
            return;
          }
          if (!request.url?.startsWith(scenarioPath)) return next();
          void server.transformIndexHtml(request.url, html).then((content) => {
            response.setHeader('content-type', 'text/html; charset=utf-8');
            response.end(content);
          }, next);
        });
      },
    },
  ],
});
let browser;
const rows = [];
try {
  await vite.listen();
  const origin = 'http://127.0.0.1:' + vite.httpServer.address().port;
  browser = await chromium.launch({ executablePath: process.env.E2E_CHROMIUM_PATH });
  const image =
    'data:image/svg+xml,<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64"><rect width="64" height="64" fill="linen"/></svg>';
  const cases = [
    { name: 'Стул' },
    {
      name: 'Длинное название товара с материалом, цветом и размером, которое не обрезается в доступном имени',
    },
    { name: 'Товар со скидкой', old_price: 21_990, colors: [{ code: '#f1a' }, { code: '#fa1' }] },
    { name: 'Товар без фотографии', thumbnail: null, image: null },
    {
      name: 'Вариативный товар',
      is_variable: true,
      first_available_variant_id: 803,
      old_price: 21_990,
    },
    { name: 'Товар нельзя купить', in_stock: false, stock: 0, available_to_order: false },
    { name: 'Продаваемый комплект', is_sellable_bundle: true, is_bundle_configured: true },
    { name: 'Комплект без цены', is_sellable_bundle: true, is_bundle_configured: false, price: 0 },
  ];
  const products = cases.map((item, index) => ({
    id: index + 1,
    slug: 'fixture-' + (index + 1),
    price: 19_990,
    in_stock: true,
    stock: 1,
    available_to_order: true,
    thumbnail: image,
    ...item,
  }));

  for (const width of [390, 550, 980, 1440]) {
    for (const count of [0, 1, 3, 5, 8]) {
      const page = await browser.newPage({
        viewport: { width, height: 900 },
        reducedMotion: 'reduce',
      });
      const errors = [];
      page.on('pageerror', (error) => errors.push(error.message));
      let release;
      const gate = new Promise((resolve) => {
        release = resolve;
      });
      let featuredReads = 0;
      await page.route('**/*', async (route) => {
        const url = new URL(route.request().url());
        if (url.pathname.endsWith('/products/featured')) {
          featuredReads++;
          assert.equal(url.searchParams.get('directory_external_id'), 'fixture-destination');
          await gate;
          return route.fulfill({ json: { data: products.slice(0, count) } });
        }
        if (url.pathname.startsWith('/api/'))
          return route.fulfill({ json: { data: [], items: [], products: [], item_count: 0 } });
        return url.origin === origin ? route.continue() : route.abort();
      });
      const measure = () =>
        page.evaluate(() => {
          const box = (el) => {
            const { x, y, width, height } = el.getBoundingClientRect();
            return { x, y, width, height };
          };
          return {
            banner: box(document.querySelector('[data-banner-position]')).y,
            overflow: document.documentElement.scrollWidth > innerWidth,
            cards: [...document.querySelectorAll('section .grid > div')].map((el) => {
              const content = el.classList.contains('group') ? el.firstElementChild : el;
              // Исходная версия размещала полоски непосредственно в корне заглушки.
              const legacySkeleton = content === el && content.children.length === 3;
              const [media, body, legacyPrice] = content.children;
              const title = legacySkeleton ? body : body.firstElementChild;
              const price = legacySkeleton ? legacyPrice : body.lastElementChild;
              const buttons = [...media.querySelectorAll('button')];
              const controls = buttons.length
                ? buttons
                : [...media.querySelectorAll('.size-10.rounded-full')];
              return {
                box: box(el),
                media: box(media),
                body: box(body),
                title: box(title),
                price: box(price),
                controls: controls.map(box),
                padding: getComputedStyle(media).padding,
                discount: !!price.querySelector('s'),
              };
            }),
          };
        });
      try {
        await page.goto(origin + scenarioPath + '?count=' + count);
        await page.locator('section[aria-busy=true], section .animate-pulse').first().waitFor();
        const fonts = fontDir
          ? await page.evaluate(async () => {
              const probes = ['500 18px Inter', '600 20px Inter', '700 24px Onest'];
              const loaded = await Promise.all(
                probes.map(
                  async (probe) =>
                    (await document.fonts.load(probe, 'Цена 19 990')).filter(
                      (face) => face.status === 'loaded',
                    ).length,
                ),
              );
              return Object.fromEntries(probes.map((probe, i) => [probe, loaded[i]]));
            })
          : null;
        if (fonts)
          assert.ok(
            Object.values(fonts).every(Boolean),
            'Штатные файлы Inter и Onest не загрузились',
          );
        await page.evaluate(() => document.fonts.ready);

        assert.equal(await page.getByText('Истёкшая цена').count(), 0);
        const pending = await measure();
        const capture = evidencePath && (width === 390 || width === 1440) && count === 8;
        if (capture)
          await page.screenshot({ path: join(evidencePath, `featured-${width}-pending.png`) });
        release();
        await page
          .locator('section[aria-busy=true], section .animate-pulse')
          .first()
          .waitFor({ state: 'hidden' });
        if (count) await page.locator('section [data-product-title]').first().waitFor();
        const ready = await measure();
        if (capture)
          await page.screenshot({ path: join(evidencePath, `featured-${width}-ready.png`) });
        assert.equal(ready.cards.length, count);
        assert.equal(featuredReads, 1);
        assert.deepEqual(errors, []);
        const row = {
          width,
          count,
          fonts,
          pending,
          ready,
          bannerDelta: ready.banner - pending.banner,
        };
        rows.push(row);
        if (!reportOnly) {
          assert.equal(pending.cards.length, count, `Число заглушек: ${width}/${count}`);
          assert.ok(
            Math.abs(row.bannerDelta) <= 1,
            `Смещение баннера: ${width}/${count}: ${row.bannerDelta}px`,
          );
          assert.equal(ready.overflow, false);
          assert.equal(pending.overflow, false);
          if (count >= 3) assert.equal(ready.cards[2].discount, true);
          if (count === 8) {
            assert.equal(await page.getByText('Цена уточняется').count(), 1);
            assert.equal(await page.locator('button[aria-label="В корзину"]:disabled').count(), 1);
          }
          for (let i = 0; i < count; i++) {
            const before = pending.cards[i],
              after = ready.cards[i];
            assert.equal(before.padding, after.padding);
            assert.equal(before.controls.length, after.controls.length);
            for (let j = 0; j < after.controls.length; j++) {
              assert.equal(before.controls[j].width, after.controls[j].width);
              assert.equal(before.controls[j].height, after.controls[j].height);
            }
            for (const part of ['media', 'title', 'price', 'box']) {
              assert.ok(
                Math.abs(pending.cards[i][part].height - ready.cards[i][part].height) <= 1,
                `Высота ${part}: ${width}/${count}/${i}`,
              );
            }
          }
        }
      } finally {
        release();
        await page.close();
      }
    }
  }
  console.log(
    rows
      .map(({ width, count, bannerDelta }) => `${width} px/${count} cards: ${bannerDelta} px`)
      .join('\n'),
  );
  if (evidencePath) {
    await writeFile(
      join(evidencePath, 'featured-card-geometry.json'),
      JSON.stringify(rows, null, 2) + '\n',
    );
  }
} finally {
  await browser?.close();
  await vite.close();
}
