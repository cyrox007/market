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
    A08_URL_COUNT: baseline ? '0' : '5', A08_HERO_RECOVERY: baseline ? '0' : '1', PRODUCT_CONTRACT: '1' },
  stdio: ['ignore', 'pipe', 'inherit'],
});

const report = { sha: process.env.A08_SHA, engine, baseline, responsive: [], payload: [], flow: {} };
const cardSelector = 'main [data-product-shop] .storefront-listing-card';
const galleryLink = card => card.locator('a[href^="/product/fixture-chair-"]');
const currentSegment = card => card.locator('[data-card-gallery-indicator] [data-card-gallery-segment][aria-current="true"]');
const galleryButtons = card => card.getByRole('button',{name:/^(Предыдущее фото|Следующее фото|Повторить загрузку фото)$/,includeHidden:true});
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
            if (type === 'largest-contentful-paint') {
              window.a08.lcp = e.startTime;
              window.a08.lcpElement = {url:e.url, tag:e.element?.tagName, loadTime:e.loadTime, renderTime:e.renderTime};
            }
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
  const serverCard = ssrPage.locator(cardSelector).first();
  assert.equal(await serverCard.locator('a[href="/product/fixture-chair-0"]').count(),1);
  assert.equal(await galleryButtons(serverCard).count(),0);
  assert.equal(await serverCard.locator('[data-card-gallery-gesture]').count(),0);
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
      report.flow.scales = [];
      const repetitions = Number(process.env.A08_SAMPLES ?? '3');
      const detail = url => /\/api\/v1\/products\/fixture-chair-\d+/.test(url);
      for (const profile of ['normal', 'slow']) {
        for (const target of [12, 24, 60]) {
          for (let trial = 1; trial <= repetitions; trial++) {
            const measureContext = await browser.newContext({viewport:{width:1024,height:680}});
            try {
              const measured = await init(measureContext);
              const cdp = await measureContext.newCDPSession(measured);
              await cdp.send('Network.enable');
              if (profile === 'slow') await cdp.send('Network.emulateNetworkConditions', {
                offline:false, latency:150, downloadThroughput:2_000_000/8, uploadThroughput:750_000/8,
              });
              const list = measured.locator(cardSelector);
              for (const cache of ['cold', 'warm']) {
                const from = requests.length;
                await measured.goto(origin+'/catalog/chairs',{waitUntil:'domcontentloaded'});
                await measured.waitForFunction(()=>performance.getEntriesByName('storefront-route-ready').length>0);
                await list.first().waitFor();
                // Snapshot LCP before the load-more interaction ends LCP collection.
                await measured.waitForLoadState('networkidle');
                const firstPaint=await measured.evaluate(()=>{
                  const html=performance.getEntriesByType('navigation')[0];
                  return {lcp:window.a08.lcp, lcpElement:window.a08.lcpElement??null,
                    htmlTransferBytes:html.transferSize, htmlResponseEnd:Math.round(html.responseEnd)};
                });
                for (let n = 12; n < target; n += 12) {
                  await measured.getByRole('button',{name:'Показать ещё',exact:true}).click();
                  await list.nth(n).waitFor();
                }
                await measured.waitForLoadState('networkidle');
                assert.equal(await list.count(),target);
                const sample = await measured.evaluate(() => {
                  const imgs = performance.getEntriesByType('resource').filter(e=>e.initiatorType==='img');
                  return { cls:window.a08.cls, imageEntries:imgs.length, networkImages:imgs.filter(e=>e.transferSize>0).length,
                    imageBytes:imgs.reduce((sum,e)=>sum+e.transferSize,0) };
                });
                const heap = await cdp.send('Runtime.getHeapUsage');
                const dom = await cdp.send('Memory.getDOMCounters');
                const initial = requests.slice(from);
                assert.equal(initial.filter(extra).length,0);
                const noProduct = initial.filter(detail).length;
                assert.equal(noProduct,0);
                let switching = null;
                if (!baseline) {
                  const first = list.first();
                  const photo = first.locator('.storefront-card-photo');
                  const link = galleryLink(first);
                  // Return to card one before measuring; keyboard cannot overlap another control.
                  await first.scrollIntoViewIfNeeded();
                  await link.focus();
                  const switchFrom = requests.length;
                  const t = performance.now();
                  await measured.keyboard.press('ArrowRight');
                  await photo.locator('img:not(.invisible)[src*="/img/card-thumb-0-0"]').waitFor();
                  const elapsed = Math.round(performance.now()-t);
                  await measured.keyboard.press('ArrowLeft');
                  await photo.locator('img:not(.invisible)[src*="/img/product-0"]').waitFor();
                  await measured.keyboard.press('ArrowRight');
                  await photo.locator('img:not(.invisible)[src*="/img/card-thumb-0-0"]').waitFor();
                  const switchHits = requests.slice(switchFrom);
                  const entries = await measured.evaluate(()=>performance.getEntriesByType('resource').filter(e=>e.name.includes('card-thumb-0-0')).map(e=>e.transferSize));
                  assert.equal(switchHits.filter(extra).length,1);
                  assert.equal(switchHits.filter(detail).length,0);
                  switching = { firstPhotoMs:elapsed, imageTransfers:entries.filter(b=>b>0).length,
                    transferBytes:entries.reduce((a,b)=>a+b,0), repeatedRequests:switchHits.filter(extra).length-1, fullProductRequests:0 };
                }
                report.flow.scales.push({target,trial,profile,cache,...firstPaint,...sample,jsHeapBytes:heap.usedSize,
                  embedderHeapBytes:heap.embedderHeapUsedSize??null,domNodes:dom.nodes,fullProductRequests:noProduct,switching});
              }
            } finally { await measureContext.close(); }
          }
        }
      }
      await open('/catalog/chairs');
    }

    if (engine === 'chromium') {
      await page.getByRole('button',{name:'Показать ещё',exact:true}).click();
      await page.locator(cardSelector).nth(23).waitFor();
      const entry = page.locator(cardSelector).nth(18);
      const link = entry.locator('a[href="/product/fixture-chair-18"]');
      await entry.scrollIntoViewIfNeeded();
      await link.focus();
      const before = await entry.evaluate(el=>el.getBoundingClientRect().top);
      const catalogUrl = page.url();
      await page.keyboard.press('Enter');
      await page.waitForURL('**/product/fixture-chair-18');
      const from = requests.length;
      await page.goBack();
      await page.waitForURL(catalogUrl);
      await entry.waitFor();
      await page.waitForFunction(({before,selector}) => {
        const card = document.querySelectorAll(selector)[18];
        return card && Math.abs(card.getBoundingClientRect().top-before)<=10;
      },{before,selector:cardSelector});
      assert.equal(await page.locator(cardSelector).count(),24);
      const after = await entry.evaluate(el=>el.getBoundingClientRect().top);
      const listings = requests.slice(from).filter(url=>new URL(url).pathname==='/api/v1/products');
      assert.equal(listings.length,0);
      report.flow.a06 = {displayed:24,anchorErrorPx:Math.abs(before-after),backListingRequests:listings.length};
      await open('/catalog/chairs');
    }

    if (!baseline) {
      const link = galleryLink(card);
      const indicator = card.locator('[data-card-gallery-indicator]');
      const visibleImage = () => photo.locator('img:not(.invisible)');
      const waitShot = async suffix => page.waitForFunction(({suffix,selector}) =>
        document.querySelector(selector)?.querySelector('.storefront-card-photo img:not(.invisible)')?.getAttribute('src')?.includes(suffix),
      {suffix,selector:cardSelector});
      await page.mouse.move(1,1);
      assert.equal(await galleryButtons(card).count(),0,'Галерея не добавляет кнопок');
      const outside = await indicator.evaluate(el=>({
        opacity:Number(getComputedStyle(el).opacity), pointer:getComputedStyle(el).pointerEvents,
        desktop:matchMedia('(hover:hover)').matches,
      }));
      assert.equal(outside.pointer,'none');
      assert.equal(outside.opacity,outside.desktop?0:1);
      await link.focus();
      const netStart = requests.length;
      await page.keyboard.press('ArrowRight');
      await waitShot('card-thumb-0-0');
      assert(await link.evaluate(el=>el===document.activeElement));
      assert.equal(await indicator.locator('[data-card-gallery-segment]').count(),6);
      assert.equal(await currentSegment(card).count(),1);
      assert.equal(await indicator.locator('[data-card-gallery-segment]').nth(1).getAttribute('aria-current'),'true');
      const start = performance.now();
      await page.keyboard.press('ArrowRight');
      assert.match(await visibleImage().getAttribute('src'), /card-thumb-0-0/);
      await waitShot('card-thumb-1-0');
      report.flow.delayedPhotoMs = Math.round(performance.now()-start);
      const failed = page.waitForResponse(r=>r.url().includes('card-err-0') && r.status()===503);
      await page.keyboard.press('ArrowRight');
      assert.equal((await failed).status(),503);
      // Дожидаемся обработки ошибки интерфейсом; WebKit может не сообщить
      // Playwright о завершении тела отменённой загрузки изображения.
      await photo.locator('img[src*="card-err-0"]').waitFor({state:'detached',timeout:8000});
      assert.match(await visibleImage().getAttribute('src'), /card-thumb-1-0/);
      await wait(350);
      assert.equal(requests.slice(netStart).filter(url=>url.includes('card-err-0')).length,1,'После ошибки не должно быть автоповтора');
      assert.equal(await galleryButtons(card).count(),0);
      const b=await photo.boundingBox();
      const zone = index => page.mouse.move(b.x+(index+.5)/6*b.width,b.y+b.height*.32);
      await zone(2); // Уходим с ошибочного кадра на предыдущий видимый.
      await wait(180);
      await zone(3); // Повторная явная попытка выбрать тот же кадр.
      await waitShot('card-err-0');
      assert.equal(requests.slice(netStart).filter(url=>url.includes('card-err-0')).length,2);
      await link.focus();
      await page.keyboard.press('ArrowLeft');
      await waitShot('card-thumb-1-0');
      await page.keyboard.press('ArrowLeft');
      await waitShot('card-thumb-0-0');
      assert.equal(requests.slice(netStart).filter(url=>url.includes('card-thumb-0-0')).length,1);
      await zone(5);
      await waitShot('card-thumb-4-0');
      assert.equal(await indicator.evaluate(el=>Number(getComputedStyle(el).opacity)),1);
      const placements = await photo.evaluate(el=>{
        const display=el.querySelector('[data-card-gallery-indicator]');
        const marker=display.getBoundingClientRect();
        const frame=el.getBoundingClientRect();
        const overlap = (a,b)=>a.left<b.right&&a.right>b.left&&a.top<b.bottom&&a.bottom>b.top;
        return {height:marker.height, outside:marker.top<frame.top || marker.bottom>frame.bottom,
          overlaps:[...el.querySelectorAll('button')].map(button=>overlap(marker,button.getBoundingClientRect()))};
      });
      assert(placements.height<=8 && !placements.outside && placements.overlaps.every(hit=>!hit));
      report.flow.indicator={outsideHover:outside.opacity,hover:1,segments:6,hitTesting:outside.pointer,layout:placements};
      assert.equal(new URL(page.url()).pathname,'/catalog/chairs');
      assert.equal(await page.locator(cardSelector).nth(1).locator('[data-card-gallery-indicator]').count(),0);
      assert.equal(await page.locator(cardSelector).nth(2).locator('img').count(),0);
      if (process.env.A08_SHOTS === '1') await page.screenshot({path:join(out,'desktop-gallery.png')});
      await page.mouse.move(1,1);
      await waitShot('product-0-desktop');
      assert.equal(await indicator.evaluate(el=>Number(getComputedStyle(el).opacity)),outside.desktop?0:1);
      // Обычный клик по фото по-прежнему открывает товар.
      await page.mouse.click(b.x+b.width/2,b.y+b.height*0.28);
      await page.waitForURL('**/product/fixture-chair-0');
      await page.goBack();
      await page.waitForURL('**/catalog/chairs');
      await page.waitForFunction(()=>document.querySelector('main [data-product-shop] .storefront-listing-card'));
      await open('/search?q=стул');
      const searchCard = page.locator(cardSelector).first();
      await galleryLink(searchCard).focus();
      await page.keyboard.press('ArrowRight');
      await searchCard.locator('img[src*="/img/card-thumb-0-0"]').waitFor();
      if (engine === 'chromium') {
        await open('/catalog/chairs');
        const prior = page.locator(cardSelector).first();
        await galleryLink(prior).focus();
        await page.keyboard.press('ArrowRight');
        await prior.locator('img:not(.invisible)[src*="/img/card-thumb-0-0"]').waitFor();
        await page.getByRole('button',{name:'По популярности'}).click();
        await page.getByText('Сначала дороже',{exact:true}).click();
        await page.waitForURL(url=>url.searchParams.get('sort')==='expensive');
        await page.waitForFunction(selector=>{
          const first=document.querySelector(selector);
          const href=first?.querySelector('a[href^="/product/fixture-chair-"]')?.getAttribute('href');
          const id=href?.split('-').at(-1);
          return id!=='0' && first?.querySelector('img:not(.invisible)')?.getAttribute('src')?.includes(`/img/product-${id}-`);
        },cardSelector);
        const filtered = page.waitForResponse(r=>new URL(r.url()).pathname==='/api/v1/products'
          && ['1','true'].includes(new URL(r.url()).searchParams.get('on_sale')));
        await page.getByRole('switch',{name:'По акции'}).click();
        await page.waitForURL(url=>url.searchParams.get('on_sale')==='1');
        assert.equal((await filtered).status(),200);
        await page.waitForFunction(selector=>
          document.querySelectorAll(selector).length === 12 &&
          [...document.querySelectorAll(selector)].every(card=>{
            const id=card.querySelector('a[href^="/product/fixture-chair-"]')?.getAttribute('href')?.split('-').at(-1);
            return Number(id)%2===1;
          }),cardSelector);
        report.flow.sortFilter={sorting:true,filtering:true,correctHero:true};
      }
      report.flow.desktop = { photosRequested: requests.filter(extra).length, keyboard:true, hover:true, previousKept:true, error:true, navigation:true, search:true };
    }
  } finally { await context.close(); }
  if (!baseline) {
    const race = await browser.newContext({viewport:{width:1024,height:680}});
    try {
      const page = await init(race);
      await page.goto(origin+'/catalog/chairs',{waitUntil:'domcontentloaded'});
      await page.waitForFunction(()=>performance.getEntriesByName('storefront-route-ready').length>0);
      const card = page.locator(cardSelector).first(), photo = card.locator('.storefront-card-photo');
      await photo.scrollIntoViewIfNeeded();
      const bounds = await photo.boundingBox();
      const hover = zone => page.mouse.move(bounds.x+(zone+.5)/6*bounds.width,bounds.y+.28*bounds.height);
      const pending = page.waitForRequest(req=>req.url().includes('card-thumb-1-0'));
      const slowResponse = page.waitForResponse(res=>res.url().includes('card-thumb-1-0'));
      const from = requests.length;
      await hover(2);
      await pending;
      await hover(5);
      const latest = photo.locator('img:not(.invisible)[src*="/img/card-thumb-4-0"]');
      await latest.waitFor();
      assert.equal((await slowResponse).status(),200);
      await page.waitForFunction(selector=>{
        const old=document.querySelector(selector)?.querySelector('img[src*="card-thumb-1-0"]');
        return old?.complete && old.naturalWidth>0;
      },cardSelector,{timeout:8000});
      assert.equal(await latest.count(),1,'Устаревший ответ не должен заменять последнее намерение');
      await hover(2);
      await photo.locator('img:not(.invisible)[src*="/img/card-thumb-1-0"]').waitFor();
      assert.equal(requests.slice(from).filter(url=>url.includes('card-thumb-1-0')).length,1);
      assert(!requests.slice(from).some(url=>url.includes('/api/v1/products/fixture-chair-')));
      const otherFrom=requests.length;
      for(const i of [3,4,5]) {
        const other=page.locator(cardSelector).nth(i);
        await galleryLink(other).focus();
        await page.keyboard.press('ArrowRight');
        await other.locator(`img:not(.invisible)[src*="/img/card-thumb-0-${i}-"]`).waitFor();
      }
      const otherHits=requests.slice(otherFrom);
      assert.equal(otherHits.filter(extra).length,3);
      assert(!otherHits.some(url=>url.includes('/api/v1/products/fixture-chair-')));
      report.flow.race={keptLatest:true,usedInFlightImage:true,duplicateRequests:0,fullProductRequests:0,multipleCards:3};
    } finally { await race.close(); }
  }
  if (engine === 'chromium' && !baseline) {
    const mobile = await browser.newContext({ viewport:{width:390,height:844},isMobile:true,hasTouch:true,deviceScaleFactor:1,
      ...(process.env.A08_VIDEO === '1' ? {recordVideo:{dir:join(out,'mobile-video'),size:{width:390,height:844}}} : {}) });
    try {
      const page = await init(mobile);
      await page.goto(origin+'/catalog/chairs',{waitUntil:'domcontentloaded'});
      await page.waitForFunction(()=>performance.getEntriesByName('storefront-route-ready').length>0);
      const card=page.locator(cardSelector).first(), photo=card.locator('.storefront-card-photo');
      await photo.scrollIntoViewIfNeeded();
      assert.equal(await galleryButtons(card).count(),0);
      assert.equal(await card.locator('[data-card-gallery-indicator]').evaluate(el=>Number(getComputedStyle(el).opacity)),1);
      const surface=card.locator('[data-card-gallery-gesture]');
      assert.equal(await surface.evaluate(el=>getComputedStyle(el).touchAction),'pan-y pinch-zoom');
      assert.equal(await card.evaluate(el=>getComputedStyle(el).touchAction),'auto');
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
      assert.equal(await currentSegment(card).count(),1);
      assert.equal(await card.locator('[data-card-gallery-segment]').nth(1).getAttribute('aria-current'),'true');
      assert.equal(new URL(page.url()).pathname,'/catalog/chairs');
      if (process.env.A08_SHOTS === '1') await page.screenshot({path:join(out,'mobile-swiped.png')});
      await swipe(x-70,y,105,0);
      await photo.locator('img:not(.invisible)[src*="/img/product-0"]').waitFor();
      const before = await page.evaluate(()=>scrollY);
      await swipe(x,y,0,-115);
      await page.waitForFunction(before=>scrollY>before,before);
      assert.equal(new URL(page.url()).pathname,'/catalog/chairs');
      await photo.scrollIntoViewIfNeeded();
      const zoomBox=await photo.boundingBox();
      const zx=zoomBox.x+zoomBox.width*.5, zy=zoomBox.y+zoomBox.height*.52;
      const scale=await page.evaluate(()=>visualViewport.scale);
      const touchPair = (radius) => [{x:zx-radius,y:zy,id:1},{x:zx+radius,y:zy,id:2}];
      await cdp.send('Input.dispatchTouchEvent',{type:'touchStart',touchPoints:touchPair(24)});
      for (let r=29;r<=104;r+=5) {
        await cdp.send('Input.dispatchTouchEvent',{type:'touchMove',touchPoints:touchPair(r)});
        await wait(22);
      }
      await cdp.send('Input.dispatchTouchEvent',{type:'touchEnd',touchPoints:[]});
      await page.waitForFunction(before=>visualViewport.scale>before+0.1,scale);
      report.flow.pinch={scaleBefore:scale,scaleAfter:await page.evaluate(()=>visualViewport.scale)};
      // Restore initial emulated scale for the remaining ordinary taps.
      await cdp.send('Emulation.setPageScaleFactor',{pageScaleFactor:scale});
      assert.equal(new URL(page.url()).pathname,'/catalog/chairs');
      if (process.env.A08_SHOTS === '1') await page.screenshot({path:join(out,'mobile-gallery.png')});
      await photo.scrollIntoViewIfNeeded();
      for (const [label, expected, endpoint] of [
        ['Добавить в сравнение','Удалить из сравнения','compare'],
        ['Добавить в избранное','Удалить из избранного','wishlist'],
      ]) {
        const write = page.waitForResponse(r=>new URL(r.url()).pathname===`/api/v1/${endpoint}/100` && r.request().method()==='POST');
        await card.getByRole('button',{name:label}).tap();
        assert.equal((await write).status(),200);
        await card.getByRole('button',{name:expected}).waitFor();
        assert.equal(new URL(page.url()).pathname,'/catalog/chairs');
      }
      const cartWrite = page.waitForResponse(r=>new URL(r.url()).pathname==='/api/v1/cart' && r.request().method()==='POST');
      await card.getByRole('button',{name:'В корзину',exact:true}).tap();
      assert.equal((await cartWrite).status(),200);
      const quantity = card.getByRole('button',{name:'Увеличить количество'});
      await quantity.waitFor();
      await photo.scrollIntoViewIfNeeded();
      const commerceBox = await photo.boundingBox();
      await swipe(commerceBox.x+commerceBox.width*.72,commerceBox.y+commerceBox.height*.52,-105,0);
      const preview = photo.locator('img:not(.invisible)[src*="/img/card-thumb-0-0"]');
      await preview.waitFor();
      await page.waitForLoadState('networkidle');
      // Дать эмулятору завершить предыдущий свайп перед отдельным нажатием.
      await wait(550);
      report.flow.quantity = { requests:[] };
      page.on('request',req=>{
        if (/\/api\/v1\/cart(?:\/|\?|$)/.test(req.url())) report.flow.quantity.requests.push({
          path:new URL(req.url()).pathname, method:req.method(), body:req.postData(),
        });
      });
      const [confirmation] = await Promise.all([
        page.waitForResponse(r=>new URL(r.url()).pathname==='/api/v1/cart/1' && r.request().method()==='PUT'),
        quantity.tap({timeout:6000}),
      ]);
      assert.equal(confirmation.status(),200);
      assert.equal((await confirmation.json()).item.quantity,2);
      assert.equal(await preview.count(),1);
      assert.equal(new URL(page.url()).pathname,'/catalog/chairs');
      await photo.scrollIntoViewIfNeeded();
      const tap=await photo.boundingBox();
      await page.touchscreen.tap(tap.x+tap.width*.5,tap.y+tap.height*.28);
      await page.waitForURL('**/product/fixture-chair-0');
      report.flow.touch = { left:true,right:true,verticalScroll:true,pinchZoom:true,tap:true,cart:true,wishlist:true,compare:true,emulated:true };
    } finally { await mobile.close(); }
  }
  if (!baseline) {
    // Без отдельной настройки тестового сервера обычный каталог не получает сбой обложек.
    const fault = await fetch(`http://127.0.0.1:${port}/__fixture/a08-arm-hero-fault`,{method:'POST'});
    assert.equal(fault.status,204);
    const recovery = await browser.newContext({viewport:{width:1024,height:500}});
    try {
      const page = await init(recovery);
      const from = requests.length;
      const matchHero = (url, index) => new URL(url).pathname === `/img/product-${index}-desktop.jpg`;
      const firstFailures = [0,4].map(index=>page.waitForResponse(r=>matchHero(r.url(),index) && r.status()===503));
      const response = await page.goto(origin+'/catalog/chairs',{waitUntil:'domcontentloaded'});
      assert.equal(response.status(),200);
      const initialHtml = await response.text();
      await page.waitForFunction(()=>performance.getEntriesByName('storefront-route-ready').length>0);
      report.flow.heroRecovery = [];
      const belowInitially = await Promise.all([0,4].map(index=>page.locator(cardSelector).nth(index).locator('.storefront-card-photo').evaluate(el=>el.getBoundingClientRect().top>=innerHeight)));
      for (const [position,index] of [0,4].entries()) {
        const card=page.locator(cardSelector).nth(index), photo=card.locator('.storefront-card-photo');
        const hero=photo.locator(`img[src*="/img/product-${index}-desktop.jpg"]`);
        const preview=photo.locator(`img[src*="/img/card-thumb-0-${index}-"]:not(.invisible)`);
        const initialImage=initialHtml.match(new RegExp(`<img[^>]*src="[^"]*/img/product-${index}-desktop\\.jpg"[^>]*>`))?.[0];
        assert(initialImage,'Обложка должна быть в первоначальном HTML даже при отказе файла');
        assert.match(initialImage,index===0 ? /loading="eager"/ : /loading="lazy"/);
        assert.equal(/fetchpriority="high"/i.test(initialImage),index===0);
        const belowFold=belowInitially[position];
        if (index===4 && engine!=='webkit') assert(belowFold,'Обычная обложка должна проверяться ниже первого экрана');
        await photo.scrollIntoViewIfNeeded();
        const failed = await firstFailures[position];
        assert.equal(failed.status(),503);
        await hero.waitFor({state:'detached'});
        await wait(300);
        assert.equal(requests.slice(from).filter(url=>matchHero(url,index)).length,1);
        const link=galleryLink(card);
        await link.focus();
        await page.keyboard.press('ArrowRight');
        await preview.waitFor();
        assert.equal(await galleryButtons(card).count(),0);
        assert.equal(await link.evaluate(el=>el===document.activeElement),true);
        // Фокус ссылки может прокрутить её название и скрыть часть фото за шапкой.
        await photo.scrollIntoViewIfNeeded();
        const hit = () => photo.evaluate(el=>{
          const r=el.getBoundingClientRect();
          const card=el.closest('.storefront-listing-card');
          const x=r.left+r.width*.5;
          for (const fraction of [.25,.4,.55,.7]) {
            const y=r.top+r.height*fraction;
            if (y<0 || y>=innerHeight) continue;
            const target=document.elementFromPoint(x,y)?.closest('a');
            if (target && card?.contains(target)) return target.pathname;
          }
          return null;
        });
        const beforeHit=await hit();
        assert.equal(beforeHit,`/product/fixture-chair-${index}`);
        const request=page.waitForRequest(r=>matchHero(r.url(),index));
        const retry=page.waitForResponse(r=>matchHero(r.url(),index)&&r.status()===200);
        const start=performance.now();
        await page.keyboard.press('ArrowLeft');
        assert.equal((await request).url(),failed.url(),'Повтор использует исходный URL без параметра');
        assert.equal(await preview.isVisible(),true,'Предыдущий кадр остаётся видимым до загрузки обложки');
        assert.match(await hero.getAttribute('class'),/\binvisible\b/);
        assert.equal(await hero.getAttribute('loading'),'eager','Явный повтор не ждёт входа lazy-картинки в экран');
        assert.equal((await hero.getAttribute('fetchpriority'))==='high',index===0);
        assert.equal(await hit(),beforeHit,'Загрузка не перекрывает ссылку товара');
        assert.equal(await galleryButtons(card).count(),0);
        assert.equal(await link.evaluate(el=>el===document.activeElement),true);
        assert.equal(new URL(page.url()).pathname,'/catalog/chairs');
        if (process.env.A08_SHOTS === '1') await photo.screenshot({path:join(out,`hero-wait-${index}.png`)});
        assert.equal((await retry).status(),200);
        await photo.locator(`img[src*="/img/product-${index}-desktop.jpg"]:not(.invisible)`).waitFor();
        assert.equal(await currentSegment(card).count(),1);
        assert.equal(await card.locator('[data-card-gallery-segment]').first().getAttribute('aria-current'),'true');
        assert.equal(requests.slice(from).filter(url=>matchHero(url,index)).length,2);
        report.flow.heroRecovery.push({index,belowFold,priority:index===0,failedStatus:503,successStatus:200,sameUrl:true,
          retainedPrevious:true, automaticRetries:0, requestCount:2, keptFocus:true, keptRoute:true, elapsedMs:Math.round(performance.now()-start)});
      }
    } finally {await recovery.close();}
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
