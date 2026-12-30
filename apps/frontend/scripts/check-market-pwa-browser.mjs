/** Actual production Vite/SSR and real browser SW lifecycle with an isolated local fixture only. */
import assert from 'node:assert/strict';
import { createServer, request } from 'node:http';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { resolve, join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const app=resolve(new URL('..',import.meta.url).pathname);
const out=resolve(process.env.PWA_OUTPUT??'pwa-evidence'); mkdirSync(out,{recursive:true});
const port=Number(process.env.PWA_API_PORT??19840), origin=`http://127.0.0.1:${port+2}`;
const engine=process.env.PWA_ENGINE??'chromium';
const pw=process.env.PLAYWRIGHT_MODULE?await import(pathToFileURL(resolve(process.env.PLAYWRIGHT_MODULE))):await import('playwright');
const originalWorker=readFileSync(join(app,'dist/client/market-sw.js'),'utf8');
const version=originalWorker.match(/Market PWA ([a-f0-9]{20}):/)?.[1]; assert(version,'Enabled worker build required');
const nextVersion=version==='00000000000000000001'?'00000000000000000002':'00000000000000000001';
let worker=originalWorker, loggedOut=false, orderPosts=0, apiGets=0, networkDown=false;
const fixture=spawn(process.execPath,[fileURLToPath(new URL('./check-a06-review.mjs',import.meta.url))],{env:{...process.env,A06_APP:app,A06_API_PORT:String(port),A06_OUTPUT:out,A06_FIXTURE_ONLY:'1',A06_WAIT_ATTEMPTS:'1000',AUTH_MODE:'restored',A07_FIXTURE:'1',PRODUCT_CONTRACT:'1'},stdio:['ignore','pipe','inherit']});
// Transparent same-origin local reverse proxy, exactly like the documented SSR/API deployment.
const proxy=createServer((req,res)=>{
  if(networkDown){req.socket.destroy();return;} // a real local upstream disconnect, including worker fetches
  const url=new URL(req.url,origin), path=url.pathname;
  if(path==='/market-sw.js')return res.writeHead(200,{'Content-Type':'application/javascript; charset=utf-8','Cache-Control':'no-store, no-cache, must-revalidate','Service-Worker-Allowed':'/'}).end(worker);
  if(path==='/api/v1/private-offers/activate' && req.method==='POST') { req.resume(); return res.writeHead(200,{'Content-Type':'application/json','Cache-Control':'no-store'}).end(JSON.stringify({slug:'fixture-regular',offer_id:777})); }
  if(path==='/api/v1/auth/logout' && req.method==='POST') { loggedOut=true;req.resume();return res.writeHead(200,{'Content-Type':'application/json','Cache-Control':'no-store','Set-Cookie':'laravel_session=; Max-Age=0; Path=/; HttpOnly'}).end('{}'); }
  if(loggedOut && (path==='/api/v1/storefront/bootstrap'||path==='/api/v1/auth/me')) return res.writeHead(200,{'Content-Type':'application/json','Cache-Control':'no-store'}).end(JSON.stringify(path.endsWith('/me')?{user:null}:{user:null,counters:{cart:0,wishlist:0,compare:0},cart:{items:[],subtotal:0,item_count:0},wishlist:{data:[]},compare:{products:[],count:0}}));
  if(path==='/api/v1/orders/summary'&&req.method==='GET')return res.writeHead(503,{'Content-Type':'application/json','Cache-Control':'no-store'}).end('{"message":"Synthetic summary temporarily unavailable"}');
  if(path==='/api/v1/orders'&&req.method==='POST'){orderPosts++;req.resume();return res.writeHead(409,{'Content-Type':'application/json','Cache-Control':'no-store'}).end('{"message":"Synthetic fixture: no order writes"}');}
  if(path.startsWith('/api/')&&req.method==='GET')apiGets++;
  const target=path.startsWith('/api/')?port:port+1;
  const upstream=request({hostname:'127.0.0.1',port:target,path:req.url,method:req.method,headers:req.headers},reply=>{res.writeHead(reply.statusCode,reply.headers);reply.pipe(res);});
  upstream.on('error',()=>{if(!res.headersSent)res.writeHead(502);res.end();});req.pipe(upstream);
});
const report={engine,version,nextVersion,checks:[],apiGets:0,orderPosts:0};
let browser;
function pass(name){report.checks.push(name);console.log('PASS',name);}
async function snapshot(page,label){await page.screenshot({path:join(out,`${engine}-${label}.png`),fullPage:false});}
async function cacheEvidence(page){return page.evaluate(async()=>{const result=[];for(const name of await caches.keys()){const cache=await caches.open(name);const rows=[];for(const key of await cache.keys()){const response=await cache.match(key);rows.push({url:key.url,body:await response.text()});}result.push({name,rows});}return result;});}
function assertOnlyOffline(rows,expected){const market=rows.filter(x=>x.name.startsWith('market-pwa-offline-v1-'));assert.equal(market.length,1);assert.equal(market[0].name,`market-pwa-offline-v1-${expected}`);assert.equal(market[0].rows.length,1);assert.equal(market[0].rows[0].url,`${origin}/__market_pwa_offline__/${expected}.html`);assert.match(market[0].rows[0].body,/Нет подключения к интернету/);assert.doesNotMatch(market[0].rows[0].body,/synthetic@example\.test|fixture-regular|offer=777|a{64}|Тестовый покупатель/);}
async function waitControlled(page){await page.waitForFunction(()=>navigator.serviceWorker.controller!==null,{},{timeout:20000});}
try {
  await Promise.race([new Promise(ok=>fixture.stdout.on('data',data=>{if(data.toString().includes('fixture ready'))ok();})),once(fixture,'exit').then(code=>{throw Error('SSR fixture closed: '+code);})]);
  await new Promise(ok=>proxy.listen(port+2,'127.0.0.1',ok));
  browser=await pw[engine].launch({executablePath:process.env.PWA_BROWSER,timeout:75000,...(engine==='chromium'?{args:['--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE localhost, EXCLUDE 127.0.0.1','--disable-background-networking']}: {})});
  const context=await browser.newContext({viewport:{width:1440,height:900},serviceWorkers:'allow'});
  // No external font/image/API traffic from the fixture. The worker scopes only this origin.
  await context.route('**/*',route=>{const url=new URL(route.request().url());return url.hostname==='127.0.0.1'&&[String(port),String(port+1),String(port+2)].includes(url.port)?route.continue():route.abort();});
  await context.addCookies([{name:'laravel_session',value:'synthetic-cookie',url:origin,httpOnly:true}]);
  await context.addInitScript(()=>{localStorage.setItem('region_first_visit_modal_shown','true');localStorage.setItem('cookie_consent_v1','accepted');});
  const page=await context.newPage();page.setDefaultTimeout(20000);
  const first=await page.goto(origin+'/catalog/chairs',{waitUntil:'domcontentloaded'});assert.equal(first.status(),200);assert.match((await first.headers())['server-timing'],/ssr_/);
  await waitControlled(page);
  await page.getByRole('button',{name:'Проверить обновления'}).waitFor({state:'visible'});
  const manifestUrl=await page.locator('link[rel=manifest]').getAttribute('href');assert.equal(manifestUrl,'/market.webmanifest');
  const manifest=await page.evaluate(async()=>await (await fetch('/market.webmanifest',{cache:'no-store'})).json());assert.equal(manifest.start_url,'/');assert.equal(manifest.scope,'/');assert.equal(manifest.display,'standalone');
  for(const icon of manifest.icons){const size=await page.evaluate(async src=>{const img=new Image();img.src=src;await img.decode();return [img.naturalWidth,img.naturalHeight];},icon.src);assert.equal(size.join('x'),icon.sizes);}
  if(engine==='chromium'){
    const cdp=await context.newCDPSession(page);const result=await cdp.send('Page.getAppManifest');assert.equal(result.errors.filter(x=>x.critical).length,0);
    // Chromium's own installability result, without invoking OS installation or granting permissions.
    try {const status=await cdp.send('Page.getInstallabilityErrors');report.installabilityErrors=status.installabilityErrors.map(x=>x.errorId);} catch {report.installabilityErrors=['CDP method unavailable'];}
    if(report.installabilityErrors[0]!=='CDP method unavailable')assert.deepEqual(report.installabilityErrors,[]);
  }
  pass('actual production SSR, manifest, icon sizes, worker control');
  await page.evaluate(async()=>{await caches.open('unrelated-app-fixture');});
  assertOnlyOffline(await cacheEvidence(page),version);
  await page.locator('footer').scrollIntoViewIfNeeded();await snapshot(page,'installation-1440');
  await page.setViewportSize({width:390,height:844});await page.locator('footer').scrollIntoViewIfNeeded();await snapshot(page,'installation-390');
  await page.setViewportSize({width:1440,height:900});
  await page.goto(origin+'/offer/'+'a'.repeat(64),{waitUntil:'domcontentloaded'});await page.waitForURL('**/product/fixture-regular?offer=777');
  assertOnlyOffline(await cacheEvidence(page),version);pass('actual synthetic private link activation stays network-only');
  await page.goto(origin+'/account',{waitUntil:'domcontentloaded'});await page.getByText('Тестовый покупатель',{exact:false}).first().waitFor({state:'visible'});
  let accountReady=false;for(let n=0,stable=0;n<100;n++){const visible=(await page.locator('main').innerText()).includes('Тестовый покупатель');stable=visible?stable+1:0;if(stable>=3){accountReady=true;break;}await new Promise(ok=>setTimeout(ok,100));}assert(accountReady,'Account did not settle to authenticated synthetic state');
  const retry=page.getByRole('region',{name:'Последний заказ'}).getByRole('button',{name:'Повторить'});
  if(engine==='firefox')await retry.waitFor({state:'visible'});
  networkDown=true;if(engine==='chromium')await context.setOffline(true); // Gecko's older local emulation does not fire navigator offline; actual upstream is disconnected in both.
  if(engine==='firefox')await retry.click(); // actual existing account API client, not a synthetic event
  assert.equal(await page.evaluate(async()=>{try{await fetch('/api/v1/storefront/bootstrap');return true;}catch{return false;}}),false);
  await page.locator('[data-market-offline=true]').waitFor({state:'visible'});assert.doesNotMatch(await page.locator('body').innerText(),/Тестовый покупатель|synthetic@example\.test/);
  await snapshot(page,'offline-open-account-1440');
  for(const path of ['/pickup','/payment','/guarantee','/suppliers','/requisites','/checkout','/account','/search?q=synthetic-secret','/offer/'+'a'.repeat(64),'/product/fixture-regular?offer=777','/orders/123']){
    const response=await page.goto(origin+path,{waitUntil:'domcontentloaded'});assert.equal(response.status(),503,`offline ${path.split('?')[0]} via worker=${response.fromServiceWorker()}`);
    const text=await page.locator('body').innerText();assert.match(text,/Нет подключения к интернету/);assert.doesNotMatch(text,/synthetic@example\.test|Тестовый покупатель|synthetic-secret|a{64}|offer=777|1234567/);
    assertOnlyOffline(await cacheEvidence(page),version);
  }
  assert.equal(orderPosts,0);await page.setViewportSize({width:390,height:844});await snapshot(page,'offline-private-390');
  assert.equal(await page.evaluate(async()=>{try{await fetch('/api/v1/orders',{method:'POST',headers:{'Content-Type':'application/json'},body:'{}'});return true;}catch{return false;}}),false);assert.equal(orderPosts,0);
  pass('offline generic account/checkout/search/private/order routes, zero order POST and no private cache');
  pass('offline public information route fallback: pickup/payment/guarantee/suppliers/requisites');
  networkDown=false;if(engine==='chromium')await context.setOffline(false);await page.getByRole('button',{name:'Повторить подключение'}).click();await page.waitForLoadState('domcontentloaded');
  await page.goto(origin+'/checkout',{waitUntil:'domcontentloaded'});await page.getByText('Оформление заказа',{exact:false}).first().waitFor({state:'attached'});
  assert.equal(await page.locator('[data-market-offline=true]').count(),0);assertOnlyOffline(await cacheEvidence(page),version);
  pass('reconnect requests live checkout document');
  await page.setViewportSize({width:1440,height:900});
  // Real authenticated logout endpoint in the local fixture, then prove no private document cached.
  await page.goto(origin+'/account',{waitUntil:'domcontentloaded'});await page.getByText('Тестовый покупатель',{exact:false}).first().waitFor({state:'visible'});
  const logout=page.getByRole('button',{name:'Выйти',exact:true});
  if(await logout.count()===0||!(await logout.first().isVisible())) { const cabinet=page.locator('header').getByRole('button',{name:'Кабинет',exact:true});await cabinet.click(); }
  await logout.first().click();
  for(let n=0;n<100&&!loggedOut;n++)await new Promise(ok=>setTimeout(ok,100));
  assert(loggedOut,'Actual logout HTTP endpoint not observed');
  await page.waitForFunction(()=>location.pathname!=='/account'&&!document.body.innerText.includes('Тестовый покупатель'));assertOnlyOffline(await cacheEvidence(page),version);
  pass('ordinary logout unchanged, no private document cached');
  // A new build version served by the isolated proxy; same generated worker logic.
  const second=await context.newPage();await second.goto(origin+'/catalog/chairs',{waitUntil:'domcontentloaded'});await waitControlled(second);
  worker=originalWorker.replaceAll(version,nextVersion);
  await page.evaluate(async()=>{const registration=await navigator.serviceWorker.getRegistration('/');await registration.update();});
  await page.waitForFunction(async()=>!!(await navigator.serviceWorker.getRegistration('/'))?.waiting,{},{timeout:20000});
  await page.getByText(/Обновление магазина готово/).waitFor({state:'visible'});
  await page.setViewportSize({width:390,height:844});await snapshot(page,'update-waiting-390');
  assert.equal(await second.evaluate(async()=>!!(await navigator.serviceWorker.getRegistration('/'))?.waiting),true);
  assert.equal(await second.evaluate(async old=> (await caches.keys()).includes('market-pwa-offline-v1-'+old),version),true);
  await page.close();await second.close();
  // Allow the browser to finish the approved waiting worker's activation after all old clients close.
  await new Promise(ok=>setTimeout(ok,1000));
  const reopen=await context.newPage();await reopen.goto(origin+'/catalog/chairs',{waitUntil:'domcontentloaded'});await waitControlled(reopen);
  let activated=false;
  for(let n=0;n<100;n++){const observed=await reopen.evaluate(async()=>({names:(await caches.keys()).filter(name=>name.startsWith('market-pwa-offline-v1-')),waiting:!!(await navigator.serviceWorker.getRegistration('/'))?.waiting}));if(observed.names.length===1&&observed.names[0]==='market-pwa-offline-v1-'+nextVersion&&!observed.waiting){activated=true;break;}await new Promise(ok=>setTimeout(ok,200));}
  assert(activated,'New worker did not retire the prior static cache after all old clients closed');
  const rows=await cacheEvidence(reopen);console.log('active static cache names',rows.map(row=>row.name));assertOnlyOffline(rows,nextVersion);assert(rows.some(x=>x.name==='unrelated-app-fixture'));
  pass('waiting update never forces active tabs; reopen activates and cleans only old Market cache');
  await context.close();
  report.apiGets=apiGets;report.orderPosts=orderPosts;writeFileSync(join(out,`${engine}-report.json`),JSON.stringify(report,null,2));
  console.log('MARKET_PWA_BROWSER_PASS',JSON.stringify(report));
} finally {await browser?.close();proxy.close();if(fixture.exitCode===null){fixture.kill('SIGTERM');await once(fixture,'exit').catch(()=>{});}}
