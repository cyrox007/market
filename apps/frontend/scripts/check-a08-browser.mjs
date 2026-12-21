/** A08, браузер и настоящий SSR на синтетических данных. Не обращается к production. */
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { resolve, join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { performance } from 'node:perf_hooks';

const pw = process.env.PLAYWRIGHT_MODULE
  ? await import(pathToFileURL(resolve(process.env.PLAYWRIGHT_MODULE)))
  : await import('playwright');
const app = resolve(process.env.A06_APP ?? new URL('..', import.meta.url).pathname);
const out = resolve(process.env.A08_OUTPUT ?? 'a08-results');
mkdirSync(out, { recursive: true });
const port = Number(process.env.A06_API_PORT ?? '19450');
const origin = `http://127.0.0.1:${port + 1}`;
const baseline = process.env.A08_BASELINE === '1';
const engine = process.env.ENGINE ?? 'chromium';
const compare = process.env.A08_COMPARE_REPORT ? JSON.parse(readFileSync(process.env.A08_COMPARE_REPORT,'utf8')) : null;
if (engine === 'webkit' && !baseline) assert(compare?.baseline, 'Для WebKit требуется профиль исходной витрины');
const fixture = spawn(process.execPath, [fileURLToPath(new URL('./check-a06-review.mjs', import.meta.url))], {
  env: { ...process.env, A06_API_PORT: String(port), A06_APP: app, A06_OUTPUT: out, A06_FIXTURE_ONLY: '1',
    A06_WAIT_ATTEMPTS: '1000', AUTH_MODE: 'guest', A07_FIXTURE: '1', A08_FIXTURE: '1',
    A08_URL_COUNT: baseline ? '0' : '5', PRODUCT_CONTRACT: '1' },
  stdio: ['ignore', 'pipe', 'inherit'],
});

const report = { sha: process.env.A08_SHA, engine, baseline, responsive: [], payload: [], flow: {} };
const cardSelector = 'main [data-product-shop] .storefront-listing-card';
const extra = (url) => new URL(url).pathname.startsWith('/img/card-');
const widthMatrix = (process.env.A08_WIDTHS ?? '320,360,390,550,768,980,1023,1024,1280,1366,1536,1919,1920,2560').split(',').map(Number);
const wait = (ms) => new Promise(resolve => setTimeout(resolve, ms));
let browser, fixtureReady;
try {
  fixtureReady = await Promise.race([
    new Promise((ok) => fixture.stdout.on('data', data => { if (data.toString().includes('fixture ready')) ok(true); })),
    once(fixture, 'exit').then(code => { throw Error('Fixture closed: ' + code); }),
  ]);
  assert(fixtureReady);
  for (const n of [12, 24, 60]) {
    const countResponse = await fetch(`http://127.0.0.1:${port}/api/v1/products?per_page=${n}`);
    const data = await countResponse.text();
    assert.equal(JSON.parse(data).data.length, n);
    report.payload.push({ cards: n, rawJsonBytes: Buffer.byteLength(data) });
  }

  browser = await pw[engine].launch({ timeout: 75000, executablePath: process.env.A08_BROWSER,
    ...(engine === 'chromium' ? {args: ['--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE localhost, EXCLUDE 127.0.0.1', '--disable-background-networking']} : {}) });
  const errors = [];
  const requests = [];
  const init = async (context) => {
    await context.addInitScript(() => {
      localStorage.setItem('region_first_visit_modal_shown', 'true');
      localStorage.setItem('cookie_consent_v1', 'accepted');
      window.a08 = { lcp: null, cls: 0 };
      for (const type of ['largest-contentful-paint', 'layout-shift']) {
        if (!PerformanceObserver.supportedEntryTypes.includes(type)) continue;
        new PerformanceObserver((entries) => {
          for (const e of entries.getEntries()) {
            if (type === 'largest-contentful-paint') window.a08.lcp = e.startTime;
            else if (!e.hadRecentInput) window.a08.cls += e.value;
          }
        }).observe({ type, buffered: true });
      }
    });
    const page = await context.newPage();
    page.setDefaultTimeout(20000);
    page.on('pageerror', e => errors.push(e.message));
    page.on('console', m => {
      if (m.type() === 'error' && /hydration|react error #4(18|23|25)/i.test(m.text())) errors.push(m.text());
    });
    page.on('request', req => {
      if (req.url().startsWith(`http://127.0.0.1:${port}/`)) requests.push(req.url());
    });
    return page;
  };

  const disabled = await browser.newContext({ javaScriptEnabled: false, viewport: {width:1024,height:680} });
  const ssrPage = await disabled.newPage();
  const ssr = await ssrPage.goto(origin + '/catalog/chairs', {waitUntil:'domcontentloaded'});
  assert.equal(ssr.status(), 200);
  assert.match((await ssr.headers())['server-timing'], /ssr_/);
  assert.match(await ssrPage.locator(cardSelector).first().locator('img').getAttribute('src'), /product-0-desktop/);
  assert.equal(await ssrPage.locator(`${cardSelector} img[src*="/img/card-"]`).count(), 0);
  await disabled.close();

  const context = await browser.newContext({viewport:{width:1024,height:680},
    ...(process.env.A08_VIDEO === '1' ? {recordVideo:{dir:out,size:{width:1024,height:680}}} : {})});
  try {
    const page = await init(context);
    const open = async (path) => {
      assert.equal((await page.goto(origin+path,{waitUntil:'domcontentloaded'})).status(), 200);
      await page.waitForFunction(()=>performance.getEntriesByName('storefront-route-ready').length>0);
      await page.locator(cardSelector).first().waitFor();
    };
    await open('/catalog/chairs');
    for (const width of widthMatrix) {
      await page.setViewportSize({width,height:720});
      await page.waitForFunction(width => innerWidth === width, width);
      await page.evaluate(()=>new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r))));
      const row = await page.evaluate((selector) => {
        const cards = [...document.querySelectorAll(selector)];
        const first = cards[0].getBoundingClientRect();
        const photo = cards[0].querySelector('.storefront-card-photo').getBoundingClientRect();
        return { count: cards.filter(c => Math.abs(c.getBoundingClientRect().top-first.top)<1).length,
          width: photo.width, height:photo.height, innerWidth, clientWidth:document.documentElement.clientWidth, overflow: document.documentElement.scrollWidth>innerWidth };
      },cardSelector);
      assert(Math.abs(row.width-row.height)<1, `Геометрия фото ${width}: ${JSON.stringify(row)}`);
      assert(!row.overflow, `Горизонтальный скролл на ${width}px`);
      report.responsive.push({...row, photoWidth:row.width, width});
      if (engine === 'webkit' && compare) {
        const expected = compare.responsive.find(sample=>sample.width===width);
        assert(expected, 'Нет исходного замера WebKit для '+width+'px');
        assert.equal(row.count,expected.count, 'Количество колонок WebKit при '+width+'px');
        assert(Math.abs(row.width-expected.photoWidth)<1, 'Ширина фото WebKit при '+width+'px');
      } else if (engine !== 'webkit' && width>=1023) {
        assert.equal(row.count,width<1024?3:width<1920?4:5, 'Количество колонок при '+width+'px');
      }
    }
    await page.setViewportSize({width:1024,height:680});
    const card = page.locator(cardSelector).first();
    const photo = card.locator('.storefront-card-photo');
    await photo.scrollIntoViewIfNeeded();
    await page.waitForFunction(()=>[...document.querySelectorAll('main .storefront-card-photo img')].slice(0,4).every(i=>i.complete));
    assert.equal(requests.filter(extra).length,0);
    report.flow.initial = await page.evaluate(() => ({
      ...window.a08, heap:performance.memory?.usedJSHeapSize,
      images:performance.getEntriesByType('resource').filter(r=>r.initiatorType==='img').map(r=>({name:r.name,transfer:r.transferSize})),
    }));

    if (process.env.A08_MEASURE === '1') {
      report.flow.scales=[];
      for (const target of [12,24,60]) {
        const cards=page.locator(cardSelector);
        for(let clicks=0; await cards.count()<target && clicks<8; clicks++) {
          const previous=await cards.count();
          await page.getByRole('button',{name:'Показать ещё'}).click();
          await cards.nth(previous).waitFor();
        }
        const sample=await page.evaluate(selector=>{
          const photos=performance.getEntriesByType('resource').filter(e=>e.initiatorType==='img');
          return {cards:document.querySelectorAll(selector).length, lcp:window.a08.lcp, cls:window.a08.cls,
            heap:performance.memory?.usedJSHeapSize, requests:photos.length,
            bytes:photos.reduce((sum,e)=>sum+e.transferSize,0)};
        },cardSelector);
        assert.equal(sample.cards,target);
        assert.equal(requests.filter(extra).length,0);
        report.flow.scales.push(sample);
      }
      await open('/catalog/chairs');
    }

    if (!baseline) {
      const current = card.getByRole('status');
      const prev = card.getByRole('button',{name:'Предыдущее фото'});
      const next = card.getByRole('button',{name:'Следующее фото'});
      const visibleImage = () => photo.locator('img:not(.invisible)');
      const waitShot = async suffix => page.waitForFunction(({suffix,selector}) =>
        document.querySelector(selector)?.querySelector('.storefront-card-photo img:not(.invisible)')?.getAttribute('src')?.includes(suffix),
      {suffix,selector:cardSelector});
      await next.focus();
      const netStart = requests.length;
      await page.keyboard.press('Enter');
      await waitShot('card-thumb-0-0');
      assert.equal(await next.evaluate(el=>el===document.activeElement),true);
      assert.match(await current.textContent(), /Фото 2 из 6/);
      const start = performance.now();
      await page.keyboard.press('Enter');
      assert.match(await visibleImage().getAttribute('src'), /card-thumb-0-0/);
      await waitShot('card-thumb-1-0');
      report.flow.delayedPhotoMs = Math.round(performance.now()-start);
      await page.keyboard.press('Enter'); // Следующее превью намеренно возвращает 404.
      await page.waitForFunction(()=>performance.getEntriesByType('resource').some(r=>r.name.includes('card-err-0')));
      await photo.locator('img[src*="/img/card-err-0"]').waitFor({state:'detached'});
      assert.match(await visibleImage().getAttribute('src'), /card-thumb-1-0/);
      await prev.click();
      await waitShot('card-thumb-0-0');
      assert.equal(requests.slice(netStart).filter(url=>url.includes('card-thumb-0-0')).length,1);
      const b=await photo.boundingBox();
      await page.mouse.move(b.x+b.width*0.91,b.y+b.height*0.32);
      await waitShot('card-thumb-4-0');
      assert.equal(new URL(page.url()).pathname,'/catalog/chairs');
      assert.equal(await page.locator(cardSelector).nth(1).getByRole('button',{name:'Следующее фото'}).count(),0);
      assert.equal(await page.locator(cardSelector).nth(2).locator('img').count(),0);
      if (process.env.A08_SHOTS === '1') await page.screenshot({path:join(out,'desktop-gallery.png')});
      // Ordinary photo click is still the existing product link.
      await page.mouse.click(b.x+b.width/2,b.y+b.height*0.28);
      await page.waitForURL('**/product/fixture-chair-0');
      await page.goBack();
      await page.waitForURL('**/catalog/chairs');
      await page.waitForFunction(()=>document.querySelector('main [data-product-shop] .storefront-listing-card'));
      await open('/search?q=стул');
      const searchCard = page.locator(cardSelector).first();
      await searchCard.getByRole('button',{name:'Следующее фото'}).focus();
      await page.keyboard.press('Enter');
      await searchCard.locator('img[src*="/img/card-thumb-0-0"]').waitFor();
      report.flow.desktop = { photosRequested: requests.filter(extra).length, keyboard:true, hover:true, previousKept:true, error:true, navigation:true, search:true };
    }
  } finally { await context.close(); }
  if (engine === 'chromium' && !baseline) {
    const mobile = await browser.newContext({ viewport:{width:390,height:844},isMobile:true,hasTouch:true,deviceScaleFactor:1 });
    try {
      const page = await init(mobile);
      await page.goto(origin+'/catalog/chairs',{waitUntil:'domcontentloaded'});
      await page.waitForFunction(()=>performance.getEntriesByName('storefront-route-ready').length>0);
      const card=page.locator(cardSelector).first(), photo=card.locator('.storefront-card-photo');
      await photo.scrollIntoViewIfNeeded();
      const cdp=await mobile.newCDPSession(page);
      const swipe=async (x,y,dx,dy) => {
        await cdp.send('Input.dispatchTouchEvent',{type:'touchStart',touchPoints:[{x,y}]});
        for (let i=1;i<=5;i++) {
          await cdp.send('Input.dispatchTouchEvent',{type:'touchMove',touchPoints:[{x:x+dx*i/5,y:y+dy*i/5}]});
          await wait(18);
        }
        await cdp.send('Input.dispatchTouchEvent',{type:'touchEnd',touchPoints:[]});
      };
      const box=await photo.boundingBox();
      const x=box.x+box.width*.72,y=box.y+box.height*.52;
      await swipe(x,y,-110,0);
      await photo.locator('img:not(.invisible)[src*="/img/card-thumb-0-0"]').waitFor();
      assert.equal(new URL(page.url()).pathname,'/catalog/chairs');
      await swipe(x-70,y,105,0);
      await photo.locator('img:not(.invisible)[src*="/img/product-0"]').waitFor();
      const before = await page.evaluate(()=>scrollY);
      await swipe(x,y,0,-115);
      await page.waitForFunction(before=>scrollY>before,before);
      assert.equal(new URL(page.url()).pathname,'/catalog/chairs');
      if (process.env.A08_SHOTS === '1') await page.screenshot({path:join(out,'mobile-gallery.png')});
      await photo.scrollIntoViewIfNeeded();
      const tap=await photo.boundingBox();
      await page.touchscreen.tap(tap.x+tap.width*.5,tap.y+tap.height*.28);
      await page.waitForURL('**/product/fixture-chair-0');
      report.flow.touch = { left:true,right:true,verticalScroll:true,tap:true,emulated:true };
    } finally { await mobile.close(); }
  }
  assert.deepEqual(errors,[]);
  console.log(JSON.stringify(report,null,2));
} catch (error) {
  report.error=String(error);
  throw error;
} finally {
  writeFileSync(join(out,'report.json'),JSON.stringify(report,null,2));
  await browser?.close();
  if (fixture.exitCode===null) {
    fixture.kill('SIGTERM');
    await once(fixture,'exit');
  }
}
