import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
const origin = 'http://127.0.0.1:19845';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE);
const fixture = JSON.parse(execFileSync('php', ['tests/Manual/P01PresenceFixture.php'], { encoding:'utf8' }));
// Separate browser processes model two physical operators: background tabs in one
// instance intentionally do not report presence.
const browserA = await chromium.launch({ executablePath: process.env.CHROME_BIN });
const browserB = await chromium.launch({ executablePath: process.env.CHROME_BIN });
const a = await browserA.newContext(), b = await browserB.newContext();
try {
  const pageA = await a.newPage(), pageB = await b.newPage();
  for(const [label,page] of [['A',pageA],['B',pageB]]) {
    page.on('pageerror',error=>console.error('P01 pageerror',label,error.message));
    page.on('request',req=>{
      if(!req.url().includes('/office/editing-presence')||req.method()!=='POST')return;
      try {const payload=req.postDataJSON();console.log('P01 heartbeat request',label,JSON.stringify(payload.page));}catch{}
    });
    page.on('response',res=>{if(res.url().includes('/office/editing-presence'))console.log('P01 heartbeat response',label,res.status());});
  }
  async function login(page, email) {
    await page.goto(origin+'/office/login');
    await page.locator('input[type=email]').fill(email);
    await page.locator('input[type=password]').fill('browser-smoke-only');
    try {
      await Promise.all([page.waitForURL(url=>!url.pathname.endsWith('/login')),page.locator('form button[type=submit]').click()]);
    } catch (error) {
      console.error('P01 login failed:', email, 'path:', new URL(page.url()).pathname,
        'alerts:', await page.locator('[role="alert"], [role="status"], .fi-fo-field-wrp-error-message').allTextContents());
      throw error;
    }
  }
  async function open(page, path) {
    const [resource,record,action='view']=path.split('/').slice(2);
    const response=page.waitForResponse(r=>{
      if(r.request().method()!=='POST'||!r.url().endsWith('/office/editing-presence'))return false;
      const p=r.request().postDataJSON().page;
      return p?.resource===resource&&String(p.record)===record&&p.action===action;
    });
    try {
      await page.goto(origin+path);
      assert.equal(new URL(page.url()).pathname,path,'Unexpected resource redirect');
      assert.equal(await page.evaluate(()=>document.visibilityState),'visible','Each independent operator must have an active tab');
      await page.waitForFunction(()=>Boolean(window.Livewire)&&Boolean(window.__editingPresence));
      await page.locator('h1').first().click();
      const r=await response;assert.equal(r.status(),200);
      return r.json();
    } catch (error) {
      response.catch(()=>{});
      console.error('P01 heartbeat failed:', path, 'actual:', page.url(), 'runtime:', await page.evaluate(()=>({visibility:document.visibilityState,presence:window.__editingPresence,livewire:typeof window.Livewire,all:typeof window.Livewire?.all,script:[...document.scripts].some(s=>s.textContent.includes('window.__editingPresence'))})));
      throw error;
    }
  }
  async function update(page) {
    const response=page.waitForResponse(r=>r.request().method()==='POST' && r.url().endsWith('/office/editing-presence'));
    await page.locator('h1').first().click();
    const r=await response;assert.equal(r.status(),200);return r.json();
  }
  await login(pageA,'p01-a@example.test');await login(pageB,'p01-b@example.test');
  const order='/office/orders/'+fixture.order, product='/office/products/'+fixture.product;
  await open(pageA,order);
  let result=await open(pageB,order);
  assert.deepEqual(result.presence['orders:'+fixture.order].view,['P01 Анна']);
  await pageB.getByRole('status').filter({ hasText:'Просматривает: P01 Анна' }).waitFor();
  await open(pageA,product);
  result=await open(pageB,product+'/edit');
  assert.deepEqual(result.presence['products:'+fixture.product].view,['P01 Анна']);
  await open(pageA,product+'/edit');
  result=await update(pageB);
  assert.deepEqual(result.presence['products:'+fixture.product].edit,['P01 Анна']);
  await pageB.getByRole('status').filter({hasText:'Согласуйте изменения'}).waitFor();
  await pageA.close();
  const expires=Date.now()+95000;
  do {
    result=await update(pageB);
    if(!result.presence['products:'+fixture.product].edit.length)break;
    await new Promise(resolve=>setTimeout(resolve,1000));
  } while(Date.now()<expires);
  assert.deepEqual(result.presence['products:'+fixture.product].edit,[]);
  console.log('P01_BROWSER_PASS');
} finally { await Promise.all([browserA.close(), browserB.close()]); }
