import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import fs from 'node:fs/promises';
import { createServer } from 'node:http';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { setTimeout as sleep } from 'node:timers/promises';

const require = createRequire(import.meta.url);
const { chromium } = require('playwright');
const cwd = process.env.HYDRATION_FRONTEND || fileURLToPath(new URL('../..', import.meta.url));
const port = Number(process.env.HYDRATION_PORT || 19075);
const upstreamPort = Number(process.env.HYDRATION_UPSTREAM_PORT || 19074);
const origin = 'http://127.0.0.1:' + port;
const upstream = 'http://127.0.0.1:' + upstreamPort;
const baseline = process.env.HYDRATION_REPORT_ONLY === '1';
const manifest = JSON.parse(await fs.readFile(path.join(cwd, 'dist/client/.vite/manifest.json'), 'utf8'));
const timing = [];
const report = process.env.HYDRATION_REPORT || '/tmp/market-initial-hydration.json';
const delays = (process.env.HYDRATION_DELAYS || '350,1000,3000,5000').split(',').map(Number);
const product = { id: 1, slug: 'fixture-sofa', name: 'Тестовый диван', price: 25000,
  product_type: 'simple', available_to_order: true, is_available: true, stock: 5, quantity: 5 };
const category = { id: 12, slug: 'sofas', name: 'Диваны', children: [{id:13,slug:'test',name:'Прямые диваны',children:[]}] };
const itemMeta = { current_page: 1, last_page: 1, total: 1, per_page: 24 };
const slugs = new Set(['/products/featured', '/products/new', '/products/search', '/products', '/products/sale']);
let cartWrites = 0;
const browserApiHits = new Map();
const fixture = createServer((req, res) => {
  const endpoint = new URL(req.url, upstream).pathname.replace('/api/v1', '');
  if(req.method==='GET' && req.headers.origin===origin) {
    browserApiHits.set(endpoint,(browserApiHits.get(endpoint)||0)+1);
  }
  let payload = {};
  if (req.method === 'POST' && endpoint.includes('/cart')) {
    cartWrites++;
    payload = { count: 1, cart: { items: [] } };
  } else if (endpoint.startsWith('/storefront/bootstrap')) payload = {user:null,counters:{cart:0,wishlist:0,compare:0},region:null};
  else if (endpoint === '/categories/tree' || endpoint === '/rooms/tree') payload = {tree:[category]};
  else if (endpoint === '/categories') payload = {data:[category]};
  else if (endpoint === '/contact') payload = {contact: {}};
  else if (endpoint === '/sliders/home') payload = {data:{top:{main:[
    {id:1,title:'Промо: диваны',image:'/home/hero-1.jpg',link:'/catalog/promo-fixture',button_text:'Промо-каталог'},
    {id:2,title:'Промо: шкафы',image:'/home/hero-2.jpg'},
    {id:3,title:'Промо: сборка',image:'/home/hero-3.jpg'},
  ]}}};
  else if (slugs.has(endpoint)) payload = {data:[product],meta:itemMeta};
  else if (endpoint === '/products/fixture-sofa') payload = {product};
  else if (endpoint.endsWith('/count')) payload = {count:0};
  else if (endpoint.includes('cart')) payload = {items:[],warehouses:[],total:0};
  else if (endpoint === '/auth/me') payload = {user:null};
  else payload = {data:[]};
  res.writeHead(200, {
    'content-type':'application/json; charset=utf-8', 'access-control-allow-origin':origin,
    'access-control-allow-credentials':'true', 'access-control-allow-methods':'GET,POST,OPTIONS',
    'access-control-allow-headers':req.headers['access-control-request-headers'] || 'Content-Type',
  }).end(JSON.stringify(payload));
});
await new Promise((resolve,reject) => fixture.once('error', reject).listen(upstreamPort,'127.0.0.1',resolve));
const child = spawn('node',['--import','tsx','server/index.ts'],{
  cwd,env:{...process.env,NODE_ENV:'production',PORT:String(port),API_SSR_BASE_URL:upstream+'/api/v1'},
  stdio: process.env.HYDRATION_SERVER_LOG ? 'inherit' : 'ignore',
});
let browser;
try {
  let ready=false;
  for(let i=0;i<70;i++){
    try { if((await fetch(origin+'/')).ok){ready=true;break;} } catch {}
    if(child.exitCode!==null) break;
    await sleep(120);
  }
  assert.ok(ready,'SSR failed to start (build dist/client with --manifest and SSR bundles first)');
  browser=await chromium.launch({executablePath:process.env.HYDRATION_CHROMIUM});
  for (const [pathname,source] of [['/','src/pages/home/page.tsx'],['/search?q=диван','src/pages/search/page.tsx']]) {
    const routeAsset=manifest[source]?.file;
    assert.ok(routeAsset,'Vite manifest must expose the current route '+source);
    for(const delay of delays){
      const ctx=await browser.newContext({viewport:{width:1440,height:920}});
      const page=await ctx.newPage();
      const errors=[];
      const pageApi=pathname==='/' ? '/products/featured' : '/products/search';
      const beforePageReads=browserApiHits.get(pageApi)||0;
      page.on('pageerror',e=>errors.push(String(e.message)));
      page.on('console',e=>{ if(e.type()==='error' && /hydration|minified react error #4[12]/i.test(e.text())) errors.push(e.text()); });
      await page.addInitScript(()=>{
        localStorage.setItem('region_first_visit_modal_shown','true');
        localStorage.setItem('cookie_consent_v1','accepted');
        const entries=[];
        const initial={ firstSsrContent:null, firstSsrRemoved:null, reference:null };
        new MutationObserver(()=>{
          const link=document.querySelector('#root main a[href="/product/fixture-sofa"]');
          if(link && !initial.reference){
            initial.reference=link;
            initial.firstSsrContent=performance.now();
          }
          if (initial.reference&&!initial.reference.isConnected&&initial.firstSsrRemoved===null) {
            initial.firstSsrRemoved=performance.now();
          }
        }).observe(document,{subtree:true,childList:true});
        window.hydrationEvidence=()=>({
          firstSsrContent: initial.firstSsrContent,
          firstSsrRemoved: initial.firstSsrRemoved,
          events:entries,
          currentContentMatchesSsr:!!initial.reference?.isConnected,
        });
        document.addEventListener('click',e=>entries.push({type:e.type,at:performance.now(),
          name:e.target.closest('button,a')?.getAttribute('aria-label')||e.target.textContent?.trim().slice(0,35)
        }),true);
      });
      let requested, release;
      const started = new Promise(resolve=>{requested=resolve;});
      const gate = new Promise(resolve=>{release=resolve;});
      await page.route('**/'+routeAsset,async r=>{requested(Date.now());await gate;await r.continue();});
      try{
        const response=await page.goto(origin+pathname,{waitUntil:'domcontentloaded'});
        const html=await response.text();
        const rawProductLink=html.includes('href="/product/fixture-sofa"');
        const requestAt = await started;
        const menu=page.getByRole('button',{name:'Каталог',exact:true});
        const node=page.locator('main a[href="/product/fixture-sofa"]').first();
        const ssrLink=await node.count();
        const measuredAt=Date.now();
        const menuVisible=await menu.count()!==0;
        if(menuVisible) await menu.click({timeout:2000});
        const menuExpanded=menuVisible&&(await menu.getAttribute('aria-expanded'))==='true';
        const keptEarly=(await node.count())===ssrLink;
        if(menuExpanded)await page.keyboard.press('Escape');
        const search=page.locator('header form[role="search"] input');
        const searchVisible=await search.count()!==0;
        if(searchVisible) await search.fill('диван тест');
        const searchRetained=searchVisible&&await search.inputValue()==='диван тест';
        const afterShell=await page.evaluate(()=>window.hydrationEvidence());
        const holdEnd=Date.now();
        await sleep(Math.max(0,delay-(Date.now()-requestAt)));
        release();
        await node.waitFor({timeout:8000});
        if(!baseline) await page.waitForFunction(()=>performance.getEntriesByName('storefront-route-ready').length>0);
        const state=await page.evaluate(({routeAsset,entryAsset})=>{
          const stamp=(part)=>performance.getEntriesByType('resource').find(e=>new URL(e.name).pathname.endsWith('/'+part))?.responseEnd;
          const mark=name=>performance.getEntriesByName(name)[0]?.startTime ?? null;
          return {...window.hydrationEvidence(), entryEnd:stamp(entryAsset), routeEnd:stamp(routeAsset),
            hydrateStart:mark('storefront-hydration-start'), routeReady:mark('storefront-route-ready')};
        },{routeAsset,entryAsset:manifest['index.html']?.file});
        const row={pathname,delay,rawProductLink,actualHoldMs:Math.max(delay,holdEnd-requestAt),menuVisible,menuExpanded,keptEarly,ssrLink,clickFromRequestMs:measuredAt-requestAt,
          searchRetained, searchRetainedAfter:await search.inputValue()==='диван тест', earlyChecksMs:holdEnd-requestAt,
          mainPresentBeforeRelease:afterShell.currentContentMatchesSsr,
          pageReads:(browserApiHits.get(pageApi)||0)-beforePageReads,...state,errors};
        timing.push(row);
        console.log(JSON.stringify(row));
        if(!baseline){ assert.equal(rawProductLink,true); assert.equal(ssrLink,1); assert.equal(menuExpanded,true); assert.equal(keptEarly,true);
          assert.equal(row.mainPresentBeforeRelease,true); assert.equal(row.searchRetainedAfter,true);
          assert.ok(row.hydrateStart < row.routeEnd); assert.ok(row.routeEnd <= row.routeReady);
          assert.equal(row.pageReads,0,'SSR snapshot does not need another page API request'); assert.deepEqual(errors,[]); }
      }finally{release();await ctx.close();}
    }
  }
  if(process.env.HYDRATION_ACTIONS === '1'){
    // A real, single click or submission while only the home module is held.
    // The test endpoint is a synthetic cart; no request is sent to any real store.
    const actionCases = {
      city: async page => {
        await page.getByRole('button',{name:'Выберите город',exact:true}).click();
        return page.getByRole('dialog',{name:'Выберите город доставки'}).isVisible();
      },
      'cart-panel': async page => {
        await page.getByRole('link',{name:'Корзина',exact:true}).first().click();
        return await page.getByRole('dialog',{name:'Корзина'}).count()!==0;
      },
      'catalog-menu-link': async page => {
        await page.getByRole('button',{name:'Каталог',exact:true}).click();
        const href=page.locator('header a[href="/catalog/test"]').first();
        if(!(await href.count())) return false;
        await href.click();
        return page.url().includes('/catalog/');
      },
      'search-submit': async page => {
        const input=page.locator('header form[role="search"] input');
        await input.fill('диван тест');
        await input.press('Enter');
        return new URL(page.url()).searchParams.get('q')==='диван тест';
      },
      'product-link': async page => {
        await page.locator('main a[href="/product/fixture-sofa"]').first().click();
        return new URL(page.url()).pathname==='/product/fixture-sofa';
      },
      'cart-add': async page => {
        await page.getByRole('button',{name:'В корзину',exact:true}).first().click();
        // Debounced cart mutation; still before the release of the route chunk.
        await sleep(900);
        return cartWrites>0;
      },
      'promo-next': async page => {
        await page.getByRole('button',{name:'Следующий слайд'}).first().click();
        return (await page.getByRole('button',{name:'Слайд 2',exact:true}).getAttribute('aria-current'))==='true';
      },
      'promo-link': async page => {
        await page.locator('main a[href="/catalog/promo-fixture"]').first().click();
        return new URL(page.url()).pathname.startsWith('/catalog/');
      },
    };
    for(const [name,act] of Object.entries(actionCases)){
      if(process.env.HYDRATION_ACTION_FILTER && !process.env.HYDRATION_ACTION_FILTER.split(",").includes(name)) continue;
      const ctx=await browser.newContext({viewport:{width:1440,height:940}});
      const page=await ctx.newPage();
      await page.addInitScript(()=>{
        localStorage.setItem('region_first_visit_modal_shown','true');
        localStorage.setItem('cookie_consent_v1','accepted');
      });
      let requested, release;
      const started=new Promise(resolve=>{requested=resolve;});
      const gate=new Promise(resolve=>{release=resolve;});
      await page.route('**/'+manifest['src/pages/home/page.tsx'].file,async route=>{
        requested(Date.now());await gate;await route.continue().catch(()=>{});
      });
      try{
        await page.goto(origin+'/', {waitUntil:'domcontentloaded'});
        const startedAt=await started;
        page.setDefaultTimeout(5000);
        const beforeWrites=cartWrites;
        let problem=null;
        const routeButton = name==='cart-add' ? page.locator('main button[aria-label="В корзину"]').first()
          : name==='promo-next' ? page.locator('main button[aria-label="Следующий слайд"]').first() : null;
        let disabledEarly=null;
        if(!baseline && routeButton){
          disabledEarly=await routeButton.isDisabled();
          assert.equal(disabledEarly,true,name+' must be disabled until ready');
          await routeButton.scrollIntoViewIfNeeded();
          const bounds=await routeButton.boundingBox();
          await page.mouse.click(bounds.x+bounds.width/2,bounds.y+bounds.height/2);
          assert.equal(cartWrites-beforeWrites,0,'no early mutation');
        }
        const early=disabledEarly ? false : await act(page).catch(error=>{problem=String(error).slice(0,3200);return false;});
        const actedAt=Date.now()-startedAt;
        const earlyWriteCount=cartWrites-beforeWrites;
        const pathAfter=new URL(page.url()).pathname;
        release();
        let late=null;
        if(!early && (name==='cart-add'||name==='promo-next') && !baseline){
          await page.waitForFunction(()=>performance.getEntriesByName('storefront-route-ready').length>0);
          assert.equal(await routeButton.isEnabled(),true,name+' must become enabled');
          late=await act(page);
          assert.equal(late,true,name+' must work after readiness');
          if(name==='cart-add') assert.equal(cartWrites-beforeWrites,1,'one click must result in one mutation');
        }
        const row={name,early,late,pathname:pathAfter,actedAt,earlyWriteCount,disabledEarly,problem};
        timing.push(row);
        console.log(JSON.stringify(row));
        if(!baseline && ['search-submit','cart-panel','city','product-link','catalog-menu-link','promo-link'].includes(name)) assert.equal(early,true,name);
      }finally{release();await ctx.close();}
    }
  }
  if(process.env.HYDRATION_FAILURES !== '0'){
    for(const [pathname,source] of [['/','src/pages/home/page.tsx'],['/search?q=диван','src/pages/search/page.tsx']]){
      for(const fail of [404,503,'network']){
        const ctx=await browser.newContext({viewport:{width:1440,height:920}});
        const page=await ctx.newPage();
        let recovered=false, requests=0, failedResponses=0, navigations=0;
        await page.addInitScript(()=>{
          localStorage.setItem('region_first_visit_modal_shown','true');
          localStorage.setItem('cookie_consent_v1','accepted');
        });
        page.on('request',req=>{
          if(req.isNavigationRequest() && req.resourceType()==='document') navigations++;
        });
        await page.route('**/'+manifest[source].file,async route=>{
          requests++;
          if(recovered) return route.continue();
          failedResponses++;
          if(failedResponses>4) return route.continue(); // Bound even the known regressing implementation.
          if(fail==='network') return route.abort('connectionfailed');
          return route.fulfill({status:fail,contentType:'text/javascript',body:''});
        });
        try{
          await page.goto(origin+pathname,{waitUntil:'commit'}).catch(error=>{
            if(!/ERR_ABORTED/.test(String(error))) throw error;
          });
          const fallback=page.getByRole('heading',{name:'Не удалось загрузить страницу'});
          // The first error view may flash before its single automatic reload commits.
          await sleep(900);
          const renderedError=await fallback.waitFor({timeout:2500}).then(()=>true,()=>false);
          const navBeforeRetry=navigations, failuresBeforeRetry=failedResponses;
          const shellAvailable=await page.getByRole('button',{name:'Каталог',exact:true}).isVisible();
          if(!baseline){
            assert.equal(renderedError,true);
            assert.equal(shellAvailable,true);
            assert.equal(navBeforeRetry,2);
            assert.equal(failuresBeforeRetry,2);
            await sleep(250);
            assert.equal(navigations,2,'missing chunk must not loop');
            recovered=true;
            await page.getByRole('button',{name:'Обновить',exact:true}).click();
            await page.waitForFunction(()=>performance.getEntriesByName('storefront-route-ready').length>0);
            assert.equal(navigations,3);
            assert.equal(await page.evaluate(()=>sessionStorage.getItem('chunk_reload')),null);
          }
          const row={pathname,fail,renderedError,shellAvailable,navBeforeRetry,failuresBeforeRetry,navigations,requests};
          timing.push(row);
          console.log(JSON.stringify(row));
        }finally{await ctx.close();}
      }
    }
  }
} finally {
  await browser?.close();
  child.kill('SIGTERM');
  await new Promise(resolve=>fixture.close(resolve));
  await fs.writeFile(report,JSON.stringify(timing,null,2));
}
