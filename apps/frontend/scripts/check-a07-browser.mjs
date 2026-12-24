/** A/B/C comparison on the same isolated A06 API fixture & checked-in storefront photos.
 * Run builds with VITE_API_BASE_URL=http://127.0.0.1:19450/api/v1 (port configurable).
 */
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { once } from 'node:events';
import { join, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { checkInteractions } from './check-a07-interactions.mjs';

const [version = 'A', appArg = '.'] = process.argv.slice(2);
assert.ok(['A','B','C'].includes(version));
const { chromium } = await import(pathToFileURL(resolve(process.env.PLAYWRIGHT_MODULE)));
const app = resolve(appArg);
const out = resolve(process.env.A07_OUTPUT ?? 'a07-results');
const port = Number(process.env.A06_API_PORT ?? '19450');
const origin = 'http://127.0.0.1:' + (port + 1);
const fixtureScript = fileURLToPath(new URL('./check-a06-review.mjs', import.meta.url));
const fixture = spawn(process.execPath, [fixtureScript], {
  env: { ...process.env, A06_API_PORT:String(port), A06_APP:app, A06_OUTPUT:out,
    A06_FIXTURE_ONLY:'1', A07_FIXTURE:'1', PRODUCT_CONTRACT:'1', AUTH_MODE:'guest' },
  stdio: ['ignore','pipe','inherit'],
});
const widths = [[320,568],[390,844],[768,1024],[979,700],[980,700],[1023,700],[1024,600],[1152,648],
  [1239,720],[1240,720],[1280,600],[1280,720],[1366,650],[1366,768],[1439,900],[1440,900],
  [1441,900],[1459,900],[1460,900],[1536,864],[1229,691],[1024,576],[1599,900],[1600,900],[1919,1080],[1920,1080],[2047,1080],[2048,1080],[2560,1440]];
const fhdProfiles = [[1920,960,1],[1536,768,1.25],[1280,640,1.5],[960,540,2]];
const compareColumns = process.env.A07_COMPARE_COLUMNS;
assert.ok(compareColumns === undefined || (version === 'C' && /^[45]$/.test(compareColumns)),
  'A07_COMPARE_COLUMNS requires C and either four or five columns');
const expectedColumns = width => width >= 1460 && compareColumns
  ? Number(compareColumns)
  : width < 550 ? 1 : width < 769 ? 2 : width < 1024 ? 3 : width < 1920 ? 4 : 5;
const fhd = process.env.A07_FHD_SCALES === '1';
const shotSizes = new Set(['320x568','390x844','979x700','980x700','1024x600','1280x600',
  '1366x650','1366x768','1440x900','1920x1080']);
const routes = {
  home:'/',
  catalog:'/catalog/chairs',
  search:'/search?q=стул',
  product:'/product/fixture-chair-0',
};
const widthOnly = `
@media (min-width: 980px) {
  [class~="max-w-[1440px]"][class~="px-[100px]"] {
    box-sizing: border-box;
    max-width:min(95vw,1440px);
    padding-inline:0;
  }
  main [class~="max-w-[1280px]"][class~="px-4"] {
    max-width:min(95vw,1440px);
    padding-inline:0;
  }
}`;
async function checkDenseCard(page,kind) {
  const product = page.locator('main [data-product-shop] .group').filter({
    has:page.locator('a[href="/product/fixture-chair-1"]'),
  }).first();
  await page.waitForFunction(()=>performance.getEntriesByName('storefront-route-ready').length>0);
  const measure = () => product.evaluate(card=>{
    const photo=card.querySelector('.storefront-card-photo');
    const badge=photo.querySelector('.storefront-card-stock');
    const compare=photo.querySelector('button[aria-label*="сравнение"]');
    const cta=photo.querySelector('button[aria-label="Перейти в корзину"],button[aria-label="В корзину"]');
    const count=photo.querySelector('[aria-live="polite"]');
    const oldPrice=card.querySelector('s'), price=oldPrice.previousElementSibling;
    const swatches=[...card.querySelectorAll('.storefront-card-pricing [title]')];
    const rect=el=>{const b=el.getBoundingClientRect();return {left:b.left,right:b.right,top:b.top,bottom:b.bottom,width:b.width};};
    const box=rect(photo), inner=rect(card), overlaps=(a,b)=>a.left<b.right-1&&b.left<a.right-1&&a.top<b.bottom-1&&b.top<a.bottom-1;
    const bounds = [['badge',badge,box],['cta',cta,box],['price',price,inner],['oldPrice',oldPrice,inner],
      ...[...photo.querySelectorAll('button')].map((el,i)=>['button'+i,el,box]),
      ...swatches.map((el,i)=>['swatch'+i,el,inner])];
    const clipped=bounds.filter(([,el,r])=>{if(!el)return true;const b=rect(el);return b.left<r.left-.5||b.right>r.right+.5||b.top<r.top-.5||b.bottom>r.bottom+.5;}).map(([name])=>name);
    const buttons=[...photo.querySelectorAll('button')].map(rect);
    if(buttons.some((b,i)=>buttons.slice(i+1).some(a=>overlaps(a,b))))clipped.push('overlapping buttons');
    if(badge&&compare&&overlaps(rect(badge),rect(compare)))clipped.push('badge / compare');
    if(swatches.some(el=>overlaps(rect(el),rect(price))||overlaps(rect(el),rect(oldPrice))))clipped.push('swatches / prices');
    return {cardWidth:inner.width,badge:badge?.textContent,count:count?.textContent,price:price.textContent,
      oldPrice:oldPrice.textContent,priceFont:getComputedStyle(price.lastElementChild).fontSize,clipped};
  });
  const initial=await measure();
  const add=product.getByRole('button',{name:'В корзину',exact:true});
  if(await add.count())await add.click();
  const more=product.getByRole('button',{name:'Увеличить количество',exact:true});
  await more.waitFor();
  const previous = Number((await measure()).count);
  await more.click();
  await product.locator('[aria-live="polite"]').filter({hasText:new RegExp('^'+(previous+1)+'$')}).waitFor();
  const inCart=await measure();
  assert.equal(initial.badge,'В наличии на складе в регионе');
  assert.match(inCart.price,/1.234.568/);
  assert.match(inCart.oldPrice,/1.987.654/);
  assert.match(inCart.count,/^\d{3}$/);
  assert.deepEqual(initial.clipped,[],'card clipping before cart: '+JSON.stringify(initial));
  assert.deepEqual(inCart.clipped,[],'card clipping in cart: '+JSON.stringify(inCart));
  if (kind==='search') return {initial,inCart};
  // The pending second page renders real in-grid skeletons. Hold only the
  // next product page, leaving filters and other requests untouched.
  const loadMore = page.getByRole('button',{name:'Показать ещё',exact:true});
  const page2 = url => /\/(?:products|search)$/.test(url.pathname) && url.searchParams.get('page')==='2';
  let release;
  const gate = new Promise(resolve=>{release=resolve;});
  // Playwright dispatches matching page routes before context middleware.
  await page.route(page2,async r=>{await gate;await r.fallback();});
  let pending;
  try {
    await loadMore.click();
    const grid=page.locator('main [data-product-shop][aria-busy="true"]');
    await grid.locator('> [aria-hidden="true"] .storefront-card-photo').first().waitFor();
    pending=await grid.evaluate(el=>{
      const real=el.querySelector(':scope > :not([aria-hidden]) .storefront-card-photo');
      const skeletons=[...el.querySelectorAll(':scope > [aria-hidden="true"] .storefront-card-photo')];
      const rect=el=>{const b=el.getBoundingClientRect();return [b.width,b.height];};
      return {colCount:getComputedStyle(el).gridTemplateColumns.split(' ').length,real:rect(real),skeletons:skeletons.map(rect)};
    });
    assert.equal(pending.colCount, expectedColumns(page.viewportSize().width));
    assert.equal(pending.skeletons.length,4);
    assert.ok(pending.skeletons.every(s=>s.every((n,i)=>Math.abs(n-pending.real[i])<1)));
  } finally {release();}
  await page.locator('main [data-product-shop][aria-busy="true"]').waitFor({state:'hidden'});
  return {initial,inCart,pending};
}

const records = [];
let browser;
mkdirSync(out,{recursive:true});
try {
  await Promise.race([
    new Promise((ok,err) => {
      fixture.stdout.on('data', data => { if (data.toString().includes('fixture ready')) ok(); });
      fixture.once('exit', code => err(new Error('Fixture exited: '+code)));
    }),
    new Promise((_,rej) => {const t=setTimeout(()=>rej(Error('Fixture startup timed out')),20000);t.unref();}),
  ]);
  browser = await chromium.launch({executablePath:process.env.A05_CHROME,
    args:['--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE localhost, EXCLUDE 127.0.0.1','--disable-background-networking']});
  const entries = process.env.A07_ROUTES ? Object.entries(routes).filter(([k])=>process.env.A07_ROUTES.split(',').includes(k)) : Object.entries(routes);
  for (const [width,height,deviceScaleFactor=1] of process.env.A07_INTERACTIONS_ONLY==='1' ? [] : (fhd ? fhdProfiles : widths)) {
    const dim = width+'x'+height;
    if (process.env.A07_VIEWPORTS && !process.env.A07_VIEWPORTS.split(',').includes(dim)) continue;
    for (const [kind,path] of entries) {
      const ctx = await browser.newContext({viewport:{width,height},deviceScaleFactor,reducedMotion:'reduce'});
      const page = await ctx.newPage();
      page.setDefaultTimeout(fhd ? 20000 : 7500);
      const errors = [];
      const observed=[];
      page.on('pageerror', e => errors.push(e.message));
      page.on('console', m=> {if(m.type()==='error' && /hydration|react error|did not match/i.test(m.text())) errors.push(m.text());});
      page.on('request', r=>{const u=new URL(r.url());if(u.origin!==origin&&u.origin!=='http://127.0.0.1:'+port) return;
        observed.push({type:r.resourceType(),path:u.pathname,method:r.method()})});
      await page.addInitScript(() => {
        localStorage.setItem('region_first_visit_modal_shown', 'true');
        localStorage.setItem('cookie_consent_v1', 'accepted');
        window.a07Perf = { cls: 0, lcp: null };
        new PerformanceObserver(e => {
          for (const a of e.getEntries()) if(!a.hadRecentInput) window.a07Perf.cls += a.value;
        }).observe({type:'layout-shift',buffered:true});
        new PerformanceObserver(e => {
          const a=e.getEntries().at(-1); if(a) window.a07Perf.lcp={ms:a.startTime,url:a.url};
        }).observe({type:'largest-contentful-paint',buffered:true});
      });
      await ctx.route('**/*',async r=>{
        const url=new URL(r.request().url());
        if (!['127.0.0.1','localhost'].includes(url.hostname)) return r.abort();
        if (url.pathname.startsWith('/api/v1/') && Number(url.port)!==port) {
          return r.fulfill({response:await r.fetch({url:'http://127.0.0.1:'+port+url.pathname+url.search})});
        }
        if ((version==='B' || (compareColumns && ['catalog','search'].includes(kind))) && url.origin===origin && /^\/assets\/main-[A-Za-z0-9_-]+\.css$/.test(url.pathname)) {
          // Modify only the first-paint stylesheet. Replaying a streamed SSR
          // document can alter the browser's image request/error sequence.
          const css=readFileSync(join(app,'dist/client',url.pathname.slice(1)),'utf8');
          const experiment = version==='B' ? widthOnly :
            `@media(min-width:1460px){.storefront-grid.grid{grid-template-columns:repeat(${compareColumns},minmax(0,1fr))}}`;
          return r.fulfill({contentType:'text/css',body:css+experiment});
        }
        return r.continue();
      });
      try {
        const response=await page.goto(origin+path,{waitUntil:'load'});
        if(!response?.ok()) throw Error('HTTP '+response?.status());
        if(kind==='home') await page.locator('.category-carousel.swiper-initialized').waitFor();
        if(kind==='catalog'||kind==='search') await page.locator('main [data-product-shop] [data-product-title]').first().waitFor();
        if(kind==='product') await page.getByRole('heading',{level:1}).waitFor();
        await page.evaluate(async () => { await document.fonts.ready; await new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)));});
        // Hero and first row visible imagery settle; do not scroll lazy content into view.
        await page.evaluate(async ()=>{await Promise.all([...document.images].filter(im=>{
          const r=im.getBoundingClientRect();
          return im.currentSrc && r.width && r.height && r.bottom>0 && r.top<innerHeight && r.right>0&&r.left<innerWidth;
        }).map(im=>im.decode().catch(()=>{})));});
        const photoSelector=kind==='home'?'.swiper-slide-active picture img':
          kind==='product'?'main img[alt^="Стул обеденный"]':'main [data-product-shop] img';
        await page.waitForFunction(selector=>[...document.querySelectorAll(selector)].some(im=>{
          const b=im.getBoundingClientRect();
          return im.complete && im.naturalWidth>0 && b.width>0 && b.height>0;
        }),photoSelector,{timeout:5000});
        if (kind==='catalog'||kind==='search') {
          // A streamed result can briefly hand off to a loading grid while
          // region/cart context hydrates. Measure actual cards after route ready.
          await page.waitForFunction(()=>performance.getEntriesByName('storefront-route-ready').length>0
            && document.querySelector('main [data-product-shop] [data-product-title]'));
        }
        const data = await page.evaluate((kind) => {
          const pick=(s,area=document)=>area?.querySelector(s);
          const main=pick('main');
          const rect=n=>{
            if(!n)return null;
            const r=n.getBoundingClientRect(), st=getComputedStyle(n);
            return {x:r.x,y:r.y,w:r.width,h:r.height,right:r.right,bottom:r.bottom,
              cols:st.gridTemplateColumns,padding:[st.paddingLeft,st.paddingRight]};
          };
          const sections=main?.querySelectorAll('section');
          const heroSwiper=pick('[aria-label="Следующий слайд"]',main)?.parentElement?.querySelector('.swiper');
          const heroBounds=heroSwiper?.getBoundingClientRect();
          const heroText=[...heroSwiper?.querySelectorAll('.swiper-slide-active h2,.swiper-slide-active p')??[]];
          const sideBounds=[...main.querySelectorAll('article')].filter(a=>a.getBoundingClientRect().width
            && a.parentElement?.parentElement?.parentElement===heroSwiper?.parentElement?.parentElement);
          const promoClips=heroText.filter(e=>e.getBoundingClientRect().bottom>(heroBounds?.bottom??Infinity)+1).map(e=>e.tagName);
          for (const card of sideBounds) {
            for (const e of card.querySelectorAll('h3,p,a')) if(e.getBoundingClientRect().height>0
              &&e.getBoundingClientRect().bottom>card.getBoundingClientRect().bottom+1) promoClips.push('side '+e.tagName);
          }
          const carousel=pick('.category-carousel',main);
          const firstSlide=pick('.swiper-slide',carousel);
          const grid=pick('[data-product-shop]',main);
          const tile=grid?.firstElementChild?.matches('fieldset')?grid.firstElementChild.firstElementChild:grid?.firstElementChild;
          const homeBox=heroSwiper?.parentElement?.parentElement;
          const heading=pick('h1',main);
          const buy=heading?.parentElement?.parentElement?.parentElement;
          const image=innerWidth>=980?pick('button[aria-label^="Открыть фото"] img',main):[...main.querySelectorAll('img')].find(im=>im.getBoundingClientRect().width>100);
          const actions=[...main.querySelectorAll('button,a')].filter(b=>b.getBoundingClientRect().width);
          const primary=actions.find(b=>['В корзину','Добавить в корзину'].includes(b.textContent.trim()))??actions.find(b=>b.textContent.trim()==='Купить в 1 клик');
          const gridRects=grid?[...grid.children].map(e=>e.matches('fieldset')?e.firstElementChild:e).filter(e=>e?.getBoundingClientRect().width):[];
          const details=gridRects.filter(card => (rect(card)?.y ?? Infinity) < innerHeight).map(card=>{
            const title=pick('[data-product-title]',card), photo=pick('.storefront-card-photo',card);
            const prices=pick('.storefront-card-pricing',card);
            const badge=pick('.storefront-card-stock',card);
            const cta=pick('button[aria-label="В корзину"],button[aria-label="Перейти в корзину"]',photo);
            const visible = node => {
              const b=rect(node), outer=rect(card);
              return Boolean(b?.w && b.h && b.y>=0 && b.bottom<=innerHeight+.5
                && b.x>=outer.x-.5 && b.right<=outer.right+.5);
            };
            const titleBox=rect(title);
            return {card:rect(card), photo:rect(photo), image:rect(pick('img',photo)),
              titleLines:titleBox?.h ? Math.max(1,Math.round(titleBox.h/(parseFloat(getComputedStyle(title).lineHeight)
                || parseFloat(getComputedStyle(title).fontSize)*1.2))) : 0,
              titleTruncated:Boolean(title&&title.scrollWidth>title.clientWidth+1),
              priceVisible:visible(pick('.text-20',prices)), oldPriceVisible:visible(pick('s',prices)),
              oldPricePresent:Boolean(pick('s',prices)), ctaVisible:visible(cta), badgeVisible:visible(badge), badge:rect(badge)};
          });
          const footer=rect(pick('footer'));
          const cardImgs=grid?[...grid.querySelectorAll('img')]:[];
          const productBox=pick('[class~="max-w-[1280px]"][class~="px-4"]',main);
          const content=kind==='home'?homeBox:kind==='product'?productBox:grid;
          const r=rect(content), w=document.documentElement.clientWidth;
          if(r && kind==='product') {
            const [a,b]=r.padding.map(parseFloat);
            r.x+=a; r.w-=a+b; r.right-=b;
          }
          const actualContent=r?{...r,pct:100*r.w/w,left:r.x,rightGutter:w-r.right}:null;
          const header=rect(pick('header'));
          const price=buy ? [...buy.querySelectorAll('span')].find(e=>e.childElementCount===0&&/₽/.test(e.textContent)&&e.getBoundingClientRect().width):null;
          const resource=performance.getEntriesByType('resource').filter(v=>v.name.includes('/img/'));
          return {viewport:[innerWidth,innerHeight],clientWidth:w,dpr:devicePixelRatio,scrollWidth:document.documentElement.scrollWidth,
            rootFont: parseFloat(getComputedStyle(document.documentElement).fontSize), content:actualContent,header,footer,cardDetails:details,hero:rect(heroSwiper),promoSide:sideBounds.map(rect),promoClips,
            category:rect(carousel),firstCategory:rect(firstSlide),grid:rect(grid),firstCard:rect(tile??gridRects[0]),cardImage:rect(cardImgs[0]),
            firstRowCards:gridRects.filter(el=>Math.abs(el.getBoundingClientRect().top-gridRects[0].getBoundingClientRect().top)<1).length,
            visibleCards:gridRects.filter(el=>el.getBoundingClientRect().top<innerHeight&&el.getBoundingClientRect().bottom>0).length,
            completeCards:gridRects.filter(el=>el.getBoundingClientRect().bottom<=innerHeight&&el.getBoundingClientRect().top>=0).length,
            productImage:{...rect(image),sizes:image?.sizes,currentSrc:image?.currentSrc},
            primary:rect(primary),price:rect(price),performance:window.a07Perf,images:{count:resource.length,bytes:resource.reduce((a,n)=>a+n.transferSize,0)},
            rendered:!!document.getElementById('root')?.firstElementChild,
            paint:performance.getEntriesByType('paint').map(e=>[e.name,e.startTime]),sections:sections.length};
        },kind);
        if (version === 'C') assert.equal(data.rootFont, 16, 'fixed root font size');
        if(version==='C' && ['catalog','search'].includes(kind)) {
          const card = page.locator('.storefront-listing-card').first();
          const titleFont = await card.locator('[data-product-title]').evaluate(el => parseFloat(getComputedStyle(el).fontSize));
          const priceFont = await card.locator('.storefront-card-pricing .text-20').first()
            .evaluate(el => parseFloat(getComputedStyle(el).fontSize));
          assert.equal(titleFont, 18, 'fixed card title font size');
          assert.equal(priceFont, width >= 980 && width < 1320 ? 18 : 20, 'fixed card price font size');
          Object.assign(data, { titleFont, priceFont });
          const expected = expectedColumns(width);
          assert.equal(data.grid?.cols?.split(' ').length,expected,'unexpected catalogue column count');
          assert.equal(data.firstRowCards,expected,'unexpected rendered first-row product count');
          if (fhd) {
            assert.equal(data.dpr,deviceScaleFactor,'unexpected device scale factor');
            assert.ok(data.firstCard.w>=280,'Full HD card is too narrow');
          }
          assert.ok(data.scrollWidth<=data.clientWidth,'horizontal document overflow');
          assert.deepEqual(errors,[],'page or hydration errors');
        }
        if(fhd || compareColumns || process.env.A07_SCREENSHOTS_ALL === '1' || shotSizes.has(dim)) await page.screenshot({path:join(out,`${version}-${kind}-${dim}.jpg`),type:'jpeg',quality:85,animations:'disabled'});
        if (fhd && version === 'C') {
          assert.ok(data.scrollWidth <= data.clientWidth, 'horizontal document overflow');
          assert.deepEqual(errors, [], 'page or hydration errors');
          if (kind === 'product') {
            const description = page.locator('#product-panel-description p').first();
            await description.evaluate(el => el.scrollIntoView({block: 'center', behavior: 'instant'}));
            const fontSize = await description.evaluate(el => parseFloat(getComputedStyle(el).fontSize));
            assert.equal(fontSize, 16, 'product description should be 16px');
            const specsTab = page.locator('[aria-controls="product-panel-specs"]').first();
            await specsTab.click();
            const spec = page.locator('#product-panel-specs .text-16').first();
            const specsFont = await spec.evaluate(el => parseFloat(getComputedStyle(el).fontSize));
            assert.equal(specsFont, 16, 'product specifications should be 16px');
            Object.assign(data, {descriptionFont:fontSize, specsFont});
            await page.locator('[aria-controls="product-panel-description"]').first().click();
            await description.evaluate(el => el.scrollIntoView({block: 'center', behavior: 'instant'}));
            await page.screenshot({path:join(out,`${version}-description-${dim}.jpg`),type:'jpeg',quality:85,animations:'disabled'});
          }
        }
        const denseCard = process.env.A07_CARD_PRESSURE === '1' && width>=980 && ['catalog','search'].includes(kind)
          ? await checkDenseCard(page,kind) : null;
        records.push({version,compareColumns:compareColumns ? Number(compareColumns) : null,kind,path,width,height,...data,denseCard,errors,requests:observed});
        console.log(version,kind,dim,Math.round(data.content?.w??0),Math.max(0,data.scrollWidth-data.clientWidth),data.errors??errors.length);
      } catch(error) {
        records.push({version,kind,path,width,height,error:String(error),errors, requests:observed});
        console.error(version,kind,dim,String(error));
        await page.screenshot({path:join(out,`${version}-${kind}-${dim}-error.jpg`),type:'jpeg'}).catch(()=>{});
      } finally {
        await page.unrouteAll({behavior:'ignoreErrors'});
        await ctx.unrouteAll({behavior:'ignoreErrors'});
        await ctx.close();
      }
    }
  }
  if(records.length) writeFileSync(join(out,`${version}-metrics.json`),JSON.stringify(records,null,2));
  if(records.some(r=>r.error)) process.exitCode=1;
  if(version==='C' && process.env.A07_INTERACTIONS==='1') {
    const interactions=await checkInteractions(browser,origin,port);
    writeFileSync(join(out,'C-interactions.json'),JSON.stringify(interactions,null,2));
    if(interactions.some(r=>!r.passed)) process.exitCode=1;
  }
} finally {
  await browser?.close();
  if(fixture.exitCode===null){fixture.kill('SIGTERM');await once(fixture,'exit');}
}
