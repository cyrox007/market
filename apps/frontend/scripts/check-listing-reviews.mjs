/** Real SSR / hydration browser proof, using the existing synthetic A06 fixture. */
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { mkdirSync, writeFileSync } from 'node:fs';
import { resolve, join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const { chromium } = process.env.PLAYWRIGHT_MODULE
  ? await import(pathToFileURL(resolve(process.env.PLAYWRIGHT_MODULE))) : await import('playwright');
const app = resolve(fileURLToPath(new URL('../', import.meta.url)));
const output = resolve(process.env.LISTING_REVIEW_OUTPUT ?? 'listing-review-results');
mkdirSync(output, { recursive: true });
const port = Number(process.env.A06_API_PORT ?? '19450');
const origin = 'http://127.0.0.1:' + (port + 1);
const fixture = spawn(process.execPath, [fileURLToPath(new URL('check-a06-review.mjs', import.meta.url))], {
  env: { ...process.env, A06_API_PORT: String(port), A06_APP: app, A06_OUTPUT: output,
    A06_FIXTURE_ONLY: '1', A06_WAIT_ATTEMPTS: '1000', AUTH_MODE: 'guest',
    A07_FIXTURE: '1', LISTING_REVIEW_CONTRACT: '1' },
  stdio: ['ignore', 'pipe', 'inherit'],
});
const results = { sha: process.env.A06_SHA, browser: null, rows: [] };
let browser;
const save = () => writeFileSync(join(output,'report.json'), JSON.stringify(results,null,2));
try {
  await Promise.race([
    new Promise(ok => fixture.stdout.on('data', data => { if (data.toString().includes('fixture ready')) ok(); })),
    once(fixture,'exit').then(code => { throw Error('Fixture closed: ' + code); }),
  ]);
  browser = await chromium.launch({ executablePath: process.env.A08_BROWSER,
    args: ['--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE localhost, EXCLUDE 127.0.0.1','--disable-background-networking'] });
  results.browser = browser.version();
  const unified = process.env.UNIFIED_RATING_CONTRACT === '1';
  const expected = unified ? [
    { count: '9 оценок', rating: 'Средняя оценка 4,4 из 5' }, { count: '5 оценок', rating: 'Средняя оценка 3,6 из 5' },
    { count: null, rating: null }, { count: '2 доступные оценки', rating: null },
    { count: '2 доступные оценки', rating: null }, { count: '2 оценки', rating: 'Средняя оценка 4,0 из 5' },
  ] : [
    { count: '7 оценок', rating: null }, { count: '5 оценок', rating: 'Средняя оценка 2,4 из 5' },
    { count: null, rating: null }, { count: null, rating: 'Средняя оценка 3,2 из 5' },
    { count: null, rating: null }, { count: null, rating: 'Средняя оценка 4,0 из 5' },
  ];
  for (const width of [390,1440]) for (const path of ['/', '/catalog/chairs', '/search?q=стул']) {
    const errors = [], requests = [];
    const snapshots = [];
    for (const javascript of [false,true]) {
      const context = await browser.newContext({ viewport: {width,height:900}, javaScriptEnabled: javascript, reducedMotion: 'reduce' });
      try {
        await context.route(/^https?:\/\/(?!127\.0\.0\.1(?::|\/))/, route => route.abort());
        await context.addInitScript(() => {
          localStorage.setItem('region_first_visit_modal_shown','true');
          localStorage.setItem('cookie_consent_v1','accepted');
        });
        const page = await context.newPage();
        page.setDefaultTimeout(15000);
        page.on('pageerror', e => errors.push(e.message));
        page.on('console', m => {if(m.type()==='error' && /hydration|react error #4(18|23|25)/i.test(m.text())) errors.push(m.text());});
        page.on('request', req => { if (/\/api\/v1\/products\/[^/]+\/(?:ozon-selected-reviews|reviews)(?:[?]|$)/.test(req.url())) requests.push(req.url()); });
        const response = await page.goto(origin+path,{waitUntil:'domcontentloaded'});
        assert.equal(response.status(),200);
        const routeName=path==='/'?'home':path.startsWith('/catalog')?'catalog':'search';
        if (javascript) await page.waitForFunction(()=>performance.getEntriesByName('storefront-route-ready').length>0);
        else writeFileSync(join(output,`${width}-${routeName}-ssr.html`),await response.text());
        const snapshot = [];
        for (const [i, expectedCard] of expected.entries()) {
          // React's streamed SSR may temporarily place content in a hidden
          // fragment outside main until its reveal script runs. Verify its
          // actual card markup without JS, then require visible hydrated cards.
          const matching = page.locator(javascript?'main .storefront-listing-card':'.storefront-listing-card').filter({
            has: page.locator(`a[href="/product/fixture-chair-${i}"]`),
          });
          const cards = javascript ? matching.filter({visible:true}) : matching;
          await cards.first().waitFor({state:javascript?'visible':'attached'});
          const card = cards.first();
          const count = card.locator('[data-product-review-count]');
          const rating = card.locator('[data-product-rating]');
          assert.equal(await count.count(), expectedCard.count ? 1 : 0, `${path} / ${i} count`);
          assert.equal(await rating.count(), expectedCard.rating ? 1 : 0, `${path} / ${i} native rating`);
          if (expectedCard.count) {
            assert.equal(await count.textContent(),expectedCard.count);
            if (javascript) {
              const geometry = await count.evaluate(el => {
              const box=el.getBoundingClientRect(), card=el.closest('.storefront-listing-card').getBoundingClientRect();
              return {height:box.height,overflow:el.scrollWidth>el.clientWidth+1||box.right>card.right+1||box.left<card.left-1};
            });
              assert(!geometry.overflow && geometry.height<=24, 'Count must stay compact within the card');
            }
          }
          if (expectedCard.rating) assert.equal(await rating.getAttribute('aria-label'),expectedCard.rating);
          if (javascript && i<2) {
            // Centre the whole card above the fixed mobile bar, so evidence
            // captures the title, rating, count and price, not just its photo.
            await card.evaluate(el=>el.scrollIntoView({block:'center',inline:'nearest',behavior:'instant'}));
            await page.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));
            const unobscured=await count.evaluate(el=>{
              const rect=el.getBoundingClientRect();
              const bar=document.querySelector('nav[aria-label="Нижнее меню"]');
              const barTop=bar?.getClientRects().length?bar.getBoundingClientRect().top:innerHeight;
              return rect.top>=0 && rect.bottom<barTop;
            });
            assert(unobscured,'Review count must be visible above the fixed navigation');
            await card.screenshot({path:join(output,`${width}-${routeName}-sku${i}.png`)});
          }
          snapshot.push({sku:i,count:expectedCard.count,rating:expectedCard.rating});
        }
        assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),true);
        snapshots.push(snapshot);
      } finally { await context.close(); }
    }
    assert.deepEqual(snapshots[0],snapshots[1]);
    assert.deepEqual(errors,[]);
    assert.deepEqual(requests,[],'No review-body requests for product listings');
    results.rows.push({width,path,ssr:true,hydrated:true,cards:snapshots[1],errors,reviewBodyRequests:requests.length});
    save();
  }
  if (unified) for (const width of [390,1440]) {
    const context=await browser.newContext({viewport:{width,height:900},reducedMotion:'reduce'});
    try {
      await context.route(/^https?:\/\/(?!127\.0\.0\.1(?::|\/))/,route=>route.abort());
      await context.addInitScript(()=>{localStorage.setItem('region_first_visit_modal_shown','true');localStorage.setItem('cookie_consent_v1','accepted');});
      const page=await context.newPage(); const requests=[];
      page.on('request',req=>{if(req.url().includes('/products/101/reviews'))requests.push(req.url());});
      await page.goto(origin+'/product/fixture-chair-1',{waitUntil:'domcontentloaded'});
      await page.waitForFunction(()=>performance.getEntriesByName('storefront-route-ready').length>0);
      assert.equal(requests.length,0);
      const tab=page.getByRole('tab',{name:'Отзывы (5)'});
      await tab.click();
      const reviews=page.getByRole('tabpanel',{name:'Отзывы (5)'});
      await reviews.getByText('Синтетический опубликованный комментарий',{exact:true}).waitFor();
      assert(await reviews.getByText('Синтетический комментарий покупателя',{exact:true}).isVisible());
      assert.equal(await reviews.locator('article').count(),2);
      assert.equal(await reviews.getByText('3,6',{exact:true}).count(),1);
      assert.equal(await reviews.getByText('5 оценок',{exact:true}).count(),1);
      assert.equal(requests.filter(url=>url.includes('view=storefront')).length,1);
      await reviews.screenshot({path:join(output,`${width}-pdp-unified.png`)});
      results.rows.push({width,path:'/product/fixture-chair-1',weightedRating:3.6,count:5,publishedTexts:2,standardListRequests:1});
      save();
    } finally {await context.close();}
  }
} catch (error) {
  results.error=String(error);
  throw error;
} finally {
  save();
  await browser?.close();
  if (fixture.exitCode===null) { fixture.kill('SIGTERM'); await once(fixture,'exit'); }
}
console.log(JSON.stringify(results,null,2));
