import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdirSync } from 'node:fs';
const origin = 'http://127.0.0.1:19845';
const { chromium,request } = await import(process.env.PLAYWRIGHT_MODULE);
const fixture = JSON.parse(execFileSync('php', ['tests/Manual/P01PresenceFixture.php'], { encoding:'utf8' }));
// Независимый HTTP-клиент покупателя: штатный checkout, commit и очередь N03.
const customer=await request.newContext({baseURL:origin,extraHTTPHeaders:{Accept:'application/json','X-P01-Checkout-Smoke':'1','Idempotency-Key':'p01-checkout-browser-0001'}});
try {
  const checkout=await customer.post('/api/v1/orders',{data:fixture.checkout});
  const payload=await checkout.json();
  assert.equal(checkout.status(),201,'Real guest checkout failed: '+JSON.stringify({message:payload.message,errors:payload.errors,error:payload.error}));
  assert(payload.order?.id);
  Object.assign(fixture,JSON.parse(execFileSync('php',['tests/Manual/P01PresenceFixture.php','checkout-result',String(payload.order.id)],{encoding:'utf8'})));
  assert.equal(Number(fixture.order),Number(payload.order.id));
  console.log('P01_REAL_CHECKOUT_TWO_RECIPIENTS_PASS',JSON.stringify({order:fixture.order,status:checkout.status()}));
} finally {await customer.dispose();}
const artifacts='/tmp/staff-notifications-browser'; mkdirSync(artifacts,{recursive:true});
const state=()=>JSON.parse(execFileSync('php',['tests/Manual/P01PresenceFixture.php','state',String(fixture.product),String(fixture.order)],{encoding:'utf8'}));
const historyCount=(s,subject,event,actor)=>s[subject+'_history'].filter(e=>e.source==='admin'&&e.event_type===subject+'.'+event&&Number(e.actor_id)===Number(actor)).length;
function assertHistory(subject,view,edit){
  const s=state();for(const actor of [fixture.actor,fixture.actor_b]) {
    assert.equal(historyCount(s,subject,'view',actor),view,subject+' view actor '+actor);
    assert.equal(historyCount(s,subject,'edit_opened',actor),edit,subject+' editor actor '+actor);
    for(const entry of s[subject+'_history'].filter(e=>e.source==='admin'&&Number(e.actor_id)===Number(actor)&&['view','edit_opened'].some(x=>e.event_type===subject+'.'+x))) {
      assert.equal(entry.result,'success');assert(entry.created_at&&Number.isFinite(Date.parse(entry.created_at)));
      assert(!entry.details?.changes,'Opening is not a mutation');
    }
  }
}
// Separate browser processes model two physical operators: background tabs in one
// instance intentionally do not report presence.
const browserA = await chromium.launch({ executablePath: process.env.CHROME_BIN });
const browserB = await chromium.launch({ executablePath: process.env.CHROME_BIN });
const a = await browserA.newContext(), b = await browserB.newContext();
let pageA,pageB,pageAdmin;
try {
  pageA=await a.newPage();pageB=await b.newPage();
  for(const [label,page] of [['A',pageA],['B',pageB]]) {
    page.on('pageerror',error=>console.error('P01 pageerror',label,error.message));
    page.on('request',req=>{
      if(!req.url().includes('/office/editing-presence')||req.method()!=='POST')return;
      try {const payload=req.postDataJSON();console.log('P01 heartbeat request',label,JSON.stringify(payload.page));}catch{}
    });
    page.on('response',res=>{if(res.url().includes('/office/editing-presence'))console.log('P01 heartbeat response',label,res.status());});
  }
  async function login(page, email) {
    const loginPage=await page.goto(origin+'/office/login');assert.equal(loginPage?.status(),200);
    await page.locator('input[type=email]').fill(email);
    await page.locator('input[type=password]').fill('browser-smoke-only');
    try {
      await Promise.all([page.waitForURL(url=>!url.pathname.endsWith('/login')),page.locator('form button[type=submit]').click()]);
      console.log('P01 login succeeded',email,new URL(page.url()).pathname,JSON.stringify(await runtime(page)));
    } catch (error) {
      console.error('P01 login failed:', email, 'path:', new URL(page.url()).pathname,
        'alerts:', await page.locator('[role="alert"], [role="status"], .fi-fo-field-wrp-error-message').allTextContents());
      throw error;
    }
  }
  async function runtime(page) {
    return page.evaluate(()=>{
      let modalProbe;
      try {
        const components=window.Livewire?.all?.();
        modalProbe={iterable:typeof components?.[Symbol.iterator]==='function', count:components?.length??null};
        if(modalProbe.iterable)for(const c of components){
          // Inspect the same adapter access as the production heartbeat, without modifying state.
          const component=c.$wire?c:c.__instance;
          const wire=component?.$wire||c;
          String(component?.name||'');
          // $get errors are already handled by the product script.
          if(typeof wire?.$get==='function')try{wire.$get('mountedActions');}catch{}
        }
      } catch(error) { modalProbe={error:error.name,message:String(error.message).slice(0,200)}; }
      return {
      modalProbe,title:document.title, heading:document.querySelector('h1')?.textContent?.trim().slice(0,200),
      visibility:document.visibilityState,presence:window.__editingPresence,
      livewire:typeof window.Livewire,all:typeof window.Livewire?.all,
      script:[...document.scripts].some(s=>s.textContent.includes('window.__editingPresence')),
      };
    });
  }
  async function open(page, path) {
    const [resource,record,action='view']=new URL(path,origin).pathname.split('/').slice(2);
    // Attach the rejection handler immediately, even while navigation/readiness
    // are still pending. Otherwise Node can abort before diagnostic handling.
    const response=page.waitForResponse(r=>{
      if(r.request().method()!=='POST'||!r.url().endsWith('/office/editing-presence'))return false;
      const p=r.request().postDataJSON().page;
      return p?.resource===resource&&String(p.record)===record&&p.action===action;
    }).then(value=>({value}),error=>({error}));
    try {
      const nav=await page.goto(origin+path);
      console.log('P01 page navigation:',path,'status:',nav?.status(),'runtime:',JSON.stringify(await runtime(page)));
      assert.equal(nav?.status(),200,'Expected real resource page, not an error document');
      assert.equal(new URL(page.url()).pathname,new URL(path,origin).pathname,'Unexpected resource redirect');
      assert.equal(await page.evaluate(()=>document.visibilityState),'visible','Each independent operator must have an active tab');
      await page.waitForFunction(()=>Boolean(window.Livewire)&&Boolean(window.__editingPresence),undefined,{timeout:8000});
      console.log('P01 hook ready',path,JSON.stringify(await runtime(page)));
      const result=await response;if(result.error)throw result.error;
      const res=result.value;assert.equal(res.status(),200);
      return res.json();
    } catch (error) {
      console.error('P01 heartbeat failed:', path, 'actual:', page.url(), 'runtime:', JSON.stringify(await runtime(page)));
      throw error;
    }
  }
  async function update(page) {
    const response=page.waitForResponse(r=>r.request().method()==='POST' && r.url().endsWith('/office/editing-presence'));
    await page.locator('h1').first().click();
    const r=await response;assert.equal(r.status(),200);return r.json();
  }

  await login(pageA,'p01-a@example.test');await login(pageB,'p01-b@example.test');
  const forbidden=await pageB.request.get(fixture.journal,{maxRedirects:0});assert.equal(forbidden.status(),403,'Manager must not access global audit');
  const order='/office/orders/'+fixture.order+'?staff_notification=1', product='/office/products/'+fixture.product;
  const orderHeartbeat=(page,action)=>page.waitForResponse(r=>{
    if(r.request().method()!=='POST'||!r.url().endsWith('/office/editing-presence'))return false;
    const p=r.request().postDataJSON().page;
    return p?.resource==='orders'&&String(p.record)===String(fixture.order)&&p.action===action;
  });
  // Реальное событие N03, а не вручную составленная ссылка.

  const fromNotification=async page=>{
    const target=page.getByTestId('staff-notification-row').filter({hasText:String(fixture.number)});
    await page.getByTestId('staff-notifications-trigger').click();await target.waitFor();
    const viewed=orderHeartbeat(page,'view').then(value=>({value}),error=>({error}));
    await Promise.all([page.waitForURL(u=>u.pathname==='/office/orders/'+fixture.order&&u.searchParams.get('staff_notification')==='1'),target.getByTestId('staff-notification-target').click()]);
    const viewResult=await viewed;if(viewResult.error)throw viewResult.error;assert.equal(viewResult.value.status(),200);return viewResult.value.json();
  };
  await fromNotification(pageA);let result=await fromNotification(pageB);
  assert.deepEqual(result.presence['orders:'+fixture.order].view,['P01 Анна']);
  await pageB.getByRole('status').filter({hasText:'Просматривает: P01 Анна'}).waitFor();
  assertHistory('order',1,0);
  assert.equal(state().order_events.length,0,'View and heartbeat cannot write order.updated');
  await pageB.screenshot({path:artifacts+'/p01-order-view-B.png'});
  const modal=page=>page.locator('.fi-modal-window:visible').filter({hasText:'Данные покупателя'});
  const field=page=>modal(page).locator('input[id$=".contact_name"]');
  const editContacts=async page=>{
    const editing=orderHeartbeat(page,'edit').then(value=>({value}),error=>({error}));
    const section=page.locator('.fi-section').filter({has:page.getByText('Покупатель',{exact:true})});
    await section.getByRole('button',{name:'Изменить',exact:true}).click();
    await modal(page).waitFor();
    const outcome=await editing;if(outcome.error)throw outcome.error;assert.equal(outcome.value.status(),200);
  };
  await editContacts(pageA);
  result=await update(pageB);assert.deepEqual(result.presence['orders:'+fixture.order].edit,['P01 Анна']);
  await pageB.getByRole('status').filter({hasText:'Редактирует: P01 Анна'}).waitFor();
  assert.equal(historyCount(state(),'order','view',fixture.actor_b),1);
  assert.equal(historyCount(state(),'order','edit_opened',fixture.actor),1);
  await editContacts(pageB);
  assertHistory('order',1,1);
  assert.equal(state().order_events.length,0,'Opening the form cannot write order.updated');
  await field(pageA).fill('P01 покупатель Анны');await field(pageB).fill('P01 черновик Бориса');
  await pageA.screenshot({path:artifacts+'/p01-order-edit-A.png'});
  await pageB.screenshot({path:artifacts+'/p01-order-edit-B.png'});
  await modal(pageA).locator('button[type=submit]').click();
  await pageA.getByText('Контакты сохранены',{exact:true}).waitFor();
  await modal(pageA).waitFor({state:'hidden'});
  assert.equal(state().contact_name,'P01 покупатель Анны');
  await modal(pageB).locator('button[type=submit]').click();
  await pageB.getByText('Контакты заказа изменились после открытия формы.',{exact:false}).waitFor();
  assert.equal(await field(pageB).inputValue(),'P01 черновик Бориса');
  const orderState=state();assert.equal(orderState.contact_name,'P01 покупатель Анны');
  assert.equal(orderState.order_events.length,1);
  assert.equal(Number(orderState.order_events[0].actor_id),Number(fixture.actor));
  assert.equal(orderState.order_events[0].source,'admin');assert.equal(orderState.order_events[0].result,'success');
  assert(orderState.order_events[0].details.fields.includes('contact_name'));
  assert(!JSON.stringify(orderState.order_events).includes('P01 покупатель Анны'),'Audit must redact contact values');
  await pageB.screenshot({path:artifacts+'/p01-order-stale-B.png'});
  const closed=orderHeartbeat(pageB,'view').then(value=>({value}),error=>({error}));
  await pageB.keyboard.press('Escape');await modal(pageB).waitFor({state:'hidden'});
  const closedResult=await closed;if(closedResult.error)throw closedResult.error;assert.equal(closedResult.value.status(),200);
  assert.equal(new URL(pageB.url()).searchParams.get('staff_notification'),'1');
  assertHistory('order',1,1);
  console.log('P01_ORDER_HISTORY_PASS');
  console.log('P01_ORDER_CONCURRENT_PASS');
  await open(pageA,product);
  result=await open(pageB,product);
  assert.deepEqual(result.presence['products:'+fixture.product].view,['P01 Анна']);
  await pageB.getByRole('status').filter({hasText:'Просматривает: P01 Анна'}).waitFor();
  assertHistory('product',1,0);
  result=await open(pageB,product+'/edit');
  assert.deepEqual(result.presence['products:'+fixture.product].view,['P01 Анна']);
  await open(pageA,product+'/edit');
  result=await update(pageB);
  assert.deepEqual(result.presence['products:'+fixture.product].edit,['P01 Анна']);
  await pageB.getByRole('status').filter({hasText:'Согласуйте изменения'}).waitFor();
  assertHistory('product',1,1);

  // Реальная ошибка запроса и последующее восстановление на Chromium.
  const postHeartbeat=req=>req.method()==='POST'&&req.url().endsWith('/office/editing-presence');
  const routeFailure=async route=>{if(postHeartbeat(route.request()))await route.abort('failed');else await route.continue();};
  await pageB.route('**/office/editing-presence',routeFailure);
  try {
    const failed=pageB.waitForEvent('requestfailed',{predicate:postHeartbeat});
    await pageB.locator('h1').first().click();await failed;
    await pageB.waitForFunction(()=>!document.querySelector('[data-editing-presence]'));
  } finally {await pageB.unroute('**/office/editing-presence',routeFailure);}
  result=await update(pageB);assert.deepEqual(result.presence['products:'+fixture.product].edit,['P01 Анна']);
  await pageB.getByRole('status').filter({hasText:'Согласуйте изменения'}).waitFor();
  const title=page=>page.locator('input[id="form.name"]:visible');
  const save=async page=>{
    const response=page.waitForResponse(r=>r.request().method()==='POST'&&r.url().includes('/livewire/')&&(r.request().postDataJSON()?.components??[]).some(c=>c.calls?.some(call=>call.method==='save'))).then(value=>({value}),error=>({error}));
    await page.getByRole('button',{name:'Сохранить',exact:true}).click();
    const outcome=await response;if(outcome.error)throw outcome.error;assert.equal(outcome.value.status(),200);
  };
  assert.equal(state().product_events.length,0);
  await title(pageA).fill('P01 товар Анны');await title(pageA).press('Tab');await pageA.waitForLoadState('networkidle');
  await title(pageB).fill('P01 товар Бориса');await title(pageB).press('Tab');await pageB.waitForLoadState('networkidle');
  assertHistory('product',1,1);
  await pageA.screenshot({path:artifacts+'/p01-product-edit-A.png'});
  await pageB.screenshot({path:artifacts+'/p01-product-edit-B.png'});
  // T17: a heartbeat is in flight when the real form is saved.
  let unblock,ready;const started=new Promise(resolve=>{ready=resolve});
  const held=new Promise(resolve=>{unblock=resolve});
  const holdHeartbeat=async route=>{if(postHeartbeat(route.request())){ready();await held;}await route.continue().catch(()=>{});};
  await pageA.route('**/office/editing-presence',holdHeartbeat);
  try{
    await pageA.locator('h1').first().click();await Promise.race([started,new Promise((_,reject)=>setTimeout(()=>reject(new Error('T17 heartbeat did not start')),5000))]);
    await save(pageA);assert.equal(state().name,'P01 товар Анны');
  } finally {unblock();await pageA.unroute('**/office/editing-presence',holdHeartbeat);}

  await save(pageB);
  await pageB.getByText('Карточка изменилась после открытия',{exact:false}).waitFor();
  assert.equal(await title(pageB).inputValue(),'P01 товар Бориса');
  const productState=state();assert.equal(productState.name,'P01 товар Анны');
  const renames=productState.product_events.filter(e=>e.details.changes?.name);
  assert.equal(renames.length,1);
  assert.equal(Number(renames[0].actor_id),Number(fixture.actor));
  assert.equal(renames[0].source,'admin');assert.equal(renames[0].result,'success');
  assert.deepEqual(renames[0].details.changes.name,['P01 товар','P01 товар Анны']);
  assert(productState.product_events.every(e=>Number(e.actor_id)===Number(fixture.actor)),'No successful stale product update');
  await pageB.screenshot({path:artifacts+'/p01-product-stale-B.png'});
  assertHistory('product',1,1);
  console.log('P01_PRODUCT_HISTORY_PASS');
  console.log('P01_PRODUCT_CONCURRENT_PASS');
  // Два независимых оператора: реально сохраняем составные формы ТП и комплекта.
  const aggregateState=id=>JSON.parse(execFileSync('php',['tests/Manual/P01PresenceFixture.php','aggregate-state',String(id)],{encoding:'utf8'}));
  async function submitAggregate(page,modal,record,label,{settle=true}={}) {
    // Как обычная форма P01: сначала завершаем blur/Livewire sync активного поля,
    // затем ждём именно запрос сохранения, а не случайный heartbeat/partial render.
    await page.bringToFront();
    if(settle){
      if(await modal.locator('input:focus, textarea:focus').count())await page.keyboard.press('Tab');
      await page.waitForLoadState('networkidle');
    }
    const invalid=await modal.evaluate(form=>Array.from(form.elements??[]).filter(field=>field.validity&&!field.validity.valid).map(field=>({id:field.id,type:field.type,code:field.validity.valueMissing?'required':field.validity.badInput?'bad-input':'constraint'})));
    assert.deepEqual(invalid,[],label+' native form constraints');
    const response=page.waitForResponse(r=>{
      if(r.request().method()!=='POST'||!r.url().includes('/livewire/'))return false;
      try{return (r.request().postDataJSON()?.components??[]).some(c=>c.calls?.some(call=>call.method==='callMountedAction'));}catch{return false;}
    }).then(value=>({value}),error=>({error}));
    await modal.locator('button[type=submit]').click();
    const outcome=await response;
    if(outcome.error){
      console.error('P260 submit missing',label,JSON.stringify(aggregateState(record)));
      throw outcome.error;
    }
    const result=outcome.value;
    const diagnostics={status:result.status(),errors:[],errorClass:result.headers()['x-staff-smoke-error-class']??null,errorCode:result.headers()['x-staff-smoke-error-code']??null};
    if(result.status()===200){
      try{const json=await result.json();diagnostics.errors=(json.components??[]).flatMap(c=>Object.keys(JSON.parse(c.snapshot??'{}').memo?.errors??{}));}catch{}
    }
    console.log('P260 matched submit',label,JSON.stringify(diagnostics));
    assert.equal(result.status(),200,label+' Livewire submit status');
  }
  async function expectAggregateClosed(modal,record,label) {
    try{await modal.waitFor({state:'hidden'});}
    catch(error){console.error('P260 submit did not close',label,JSON.stringify(aggregateState(record)));throw error;}
  }
  const offerModal=page=>page.locator('.fi-modal-window:visible').filter({hasText:'Редактирование торгового предложения'});
  async function mountOffer(page) {
    await open(page,'/office/products/'+fixture.variable+'/edit');
    const row=page.getByRole('row').filter({hasText:'P01 предложение'});
    if(!await row.isVisible())await page.getByText('Торговые предложения',{exact:true}).first().click();
    await row.waitFor();
    const beat=page.waitForResponse(r=>{
      if(!postHeartbeat(r.request()))return false;
      const p=r.request().postDataJSON().page;return p?.resource==='products'&&p.action==='edit'&&String(p.record)===String(fixture.offer);
    }).then(value=>({value}),error=>({error}));
    await row.getByRole('button',{name:'Изменить',exact:true}).click();await offerModal(page).waitFor();
    const outcome=await beat;if(outcome.error)throw outcome.error;assert.equal(outcome.value.status(),200);
  }
  await mountOffer(pageA);
  const peerOffer=await open(pageB,'/office/products/'+fixture.offer);
  assert.deepEqual(peerOffer.presence['products:'+fixture.offer].edit,['P01 Анна']);
  await mountOffer(pageB);
  const offerName=page=>offerModal(page).locator('input[id$=".name"]');
  const offerPrice=page=>offerModal(page).locator('input[id$=".price"]');
  const offerVariant=page=>offerModal(page).locator('input[id$=".variation_custom_'+fixture.variant_attr+'"]');
  for(const [page,name,variant,price] of [[pageA,'P01 предложение Анны','P257 вариант Анны','1234'],[pageB,'P01 предложение Бориса','P257 черновик Бориса','2345']]){
    await offerName(page).fill(name);await offerPrice(page).fill(price);
    if(!await offerVariant(page).isVisible())await offerModal(page).getByText('Вариант',{exact:true}).first().click();
    await offerVariant(page).fill(variant);await offerVariant(page).press('Tab');
  }
  await pageA.screenshot({path:artifacts+'/p257-offer-edit-A.png'});
  await submitAggregate(pageA,offerModal(pageA),fixture.offer,'offer A');await expectAggregateClosed(offerModal(pageA),fixture.offer,'offer A');
  const committedOffer=aggregateState(fixture.offer);assert.equal(committedOffer.name,'P01 предложение Анны');assert.equal(committedOffer.variant,'P257 вариант Анны');assert.equal(committedOffer.price,1234);
  const renamed=committedOffer.events.filter(e=>e.details.changes?.name);
  assert.equal(renamed.length,1);assert.equal(Number(renamed[0].actor_id),Number(fixture.actor));
  assert(committedOffer.events.some(e=>e.event_type==='product.aggregate_updated'&&e.details.fields?.includes('variant_attributes')&&Number(e.actor_id)===Number(fixture.actor)));
  assert.equal(committedOffer.events.filter(e=>e.event_type==='product.edit_opened').length,2);
  await submitAggregate(pageB,offerModal(pageB),fixture.offer,'offer B stale');
  await pageB.getByText('Карточка изменилась после открытия',{exact:false}).first().waitFor();
  assert.equal(await offerName(pageB).inputValue(),'P01 предложение Бориса');assert.equal(await offerPrice(pageB).inputValue(),'2345');assert.equal(await offerVariant(pageB).inputValue(),'P257 черновик Бориса');
  assert.deepEqual(aggregateState(fixture.offer),committedOffer,'Second stale editor must not overwrite SKU or pivot or audit');
  await pageB.screenshot({path:artifacts+'/p257-offer-stale-B.png'});await pageB.keyboard.press('Escape');await offerModal(pageB).waitFor({state:'hidden'});
  console.log('P257_OFFER_CONCURRENT_PASS');
  const kitModal=page=>page.locator('.fi-modal-window:visible').filter({hasText:'Комплект: P257 предложение комплекта'});
  const kitQty=page=>kitModal(page).locator('input[id$=".qty_'+fixture.kit_group+'"]');
  const kitPrice=page=>kitModal(page).locator('input[id$=".bundle_price"]');
  async function mountKit(page){
    await open(page,'/office/products/'+fixture.kit+'/edit');
    const row=page.getByRole('row').filter({hasText:'P257 предложение комплекта'});
    if(!await row.isVisible())await page.getByText('Торговые предложения',{exact:true}).first().click();
    await row.waitFor();
    const beat=page.waitForResponse(r=>{
      if(!postHeartbeat(r.request()))return false;
      const p=r.request().postDataJSON().page;return p?.resource==='products'&&p.action==='edit'&&String(p.record)===String(fixture.kit_offer);
    }).then(value=>({value}),error=>({error}));
    await row.getByRole('button',{name:'Состав комплекта',exact:true}).click();await kitModal(page).waitFor();
    const outcome=await beat;if(outcome.error)throw outcome.error;assert.equal(outcome.value.status(),200);
  }
  await mountKit(pageA);
  const peerKit=await open(pageB,'/office/products/'+fixture.kit_offer);
  assert.deepEqual(peerKit.presence['products:'+fixture.kit_offer].edit,['P01 Анна']);
  await mountKit(pageB);
  assert.equal(await kitQty(pageA).inputValue(),'1');assert.equal(await kitQty(pageB).inputValue(),'1');
  await kitQty(pageA).fill('2');await kitPrice(pageA).fill('2500');await kitQty(pageB).fill('3');await kitPrice(pageB).fill('3100');
  await pageA.screenshot({path:artifacts+'/p257-kit-edit-A.png'});
  await submitAggregate(pageA,kitModal(pageA),fixture.kit_offer,'kit A');await expectAggregateClosed(kitModal(pageA),fixture.kit_offer,'kit A');
  const committedKit=aggregateState(fixture.kit_offer);assert.equal(committedKit.price,2500);assert.equal(committedKit.bundle_price,2500);assert.deepEqual(committedKit.components,[{sku:Number(fixture.kit_sku),qty:2}]);
  assert(committedKit.events.some(e=>e.event_type==='product.aggregate_updated'&&e.details.fields?.includes('bundle_components')&&Number(e.actor_id)===Number(fixture.actor)));
  assert.equal(committedKit.events.filter(e=>e.event_type==='product.edit_opened').length,2);
  await submitAggregate(pageB,kitModal(pageB),fixture.kit_offer,'kit B stale');
  await pageB.getByText('Карточка изменилась после открытия',{exact:false}).first().waitFor();
  assert.equal(await kitQty(pageB).inputValue(),'3');assert.equal(await kitPrice(pageB).inputValue(),'3100');assert.deepEqual(aggregateState(fixture.kit_offer),committedKit);
  await pageB.screenshot({path:artifacts+'/p257-kit-stale-B.png'});await pageB.keyboard.press('Escape');await kitModal(pageB).waitFor({state:'hidden'});
  console.log('P257_KIT_CONCURRENT_PASS');
  // Отвязка в другой операции: отправляем настоящий запрос уже открытого редактора.
  await mountOffer(pageB);
  const detachedDraft='P257 черновик отвязанного предложения';
  await offerName(pageB).fill(detachedDraft);await offerName(pageB).press('Tab');await pageB.waitForLoadState('networkidle');
  execFileSync('php',['tests/Manual/P01PresenceFixture.php','detach-aggregate-offer',String(fixture.offer)]);
  const detachedState=aggregateState(fixture.offer);assert.equal(detachedState.parent_product_id,null);
  await submitAggregate(pageB,offerModal(pageB),fixture.offer,'detached B',{settle:false});
  const unavailable=pageB.locator('.fi-modal-window:visible').filter({hasText:'Предложение больше недоступно'});
  await unavailable.waitFor();await unavailable.getByText(detachedDraft,{exact:false}).first().waitFor();
  assert.equal(await unavailable.locator('button[type=submit]').count(),0);
  assert.deepEqual(aggregateState(fixture.offer),detachedState,'Detached offer must not change after stale submit');
  await pageB.screenshot({path:artifacts+'/p257-offer-detached-draft.png'});
  await pageB.keyboard.press('Escape');await unavailable.waitFor({state:'hidden'});
  console.log('P257_DETACHED_DRAFT_PASS');
  await open(pageB,product+'/edit');
  await open(pageA,product+'/edit');result=await update(pageB);
  assert.deepEqual(result.presence['products:'+fixture.product].edit,['P01 Анна']);
  const same=await b.newPage();await same.bringToFront();
  const own=await open(same,product+'/edit');
  assert.deepEqual(own.presence['products:'+fixture.product].edit,['P01 Анна']);
  await same.close();await pageB.bringToFront();
  // Не принимаем ответ уже начатого при возврате фокуса heartbeat за новый.
  await update(pageB);await pageB.waitForLoadState('networkidle');
  execFileSync('php',['tests/Manual/P01PresenceFixture.php','expire-b']);
  const authStatus=await pageB.request.get(origin+'/office/session-status',{headers:{Accept:'application/json'}});
  assert.equal(authStatus.status(),401,'Изолированная база подтверждает истечение сессии');
  await pageB.waitForLoadState('networkidle');await b.clearCookies();
  // Сопоставляем ответ с новым request после истечения, не с предыдущим in-flight.
  const refusedRequest=pageB.waitForRequest(postHeartbeat).then(value=>({value}),error=>({error}));
  await pageB.locator('h1').first().click();const expired=await refusedRequest;if(expired.error)throw expired.error;
  const refused=await expired.value.response();
  const hadCookie=Boolean((await expired.value.allHeaders()).cookie);
  console.log('P01 expired heartbeat:',JSON.stringify({cookiePresent:hadCookie,status:refused?.status()}));
  assert(refused&&[401,403,419].includes(refused.status()),'Expired session cannot refresh presence: '+refused?.status());
  await pageB.waitForFunction(()=>!document.querySelector('[data-editing-presence]'));
  await login(pageB,'p01-b@example.test');await open(pageB,product+'/edit');
  await pageA.close();
  const expires=Date.now()+95000;
  do {
    result=await update(pageB);
    if(!result.presence['products:'+fixture.product].edit.length)break;
    await new Promise(resolve=>setTimeout(resolve,1000));
  } while(Date.now()<expires);
  assert.deepEqual(result.presence['products:'+fixture.product].edit,[]);

  const adminContext=await browserA.newContext();
  const admin=await adminContext.newPage();pageAdmin=admin;
  await login(admin,'admin-session-smoke@example.test');
  assert.equal(new URL(fixture.journal).origin,origin);
  await admin.goto(origin+'/office/orders/'+fixture.order+'/edit');
  const journalLink=admin.locator('main').getByRole('link',{name:'Журнал действий',exact:true});
  await journalLink.waitFor();
  const url=new URL(await journalLink.getAttribute('href'),origin);
  assert.equal(url.searchParams.get('filters[order][id]'),String(fixture.order),'Native Filament URL alias filters');
  await Promise.all([admin.waitForURL(u=>u.pathname===url.pathname&&u.searchParams.get('filters[order][id]')===String(fixture.order)),journalLink.click()]);
  await admin.waitForFunction(id=>window.Livewire?.all?.().some(c=>{
    try{const component=c.$wire?c:c.__instance;const value=(component?.$wire||c).$get('tableFilters');return String(value?.order?.id)===id;}catch{return false;}
  }),String(fixture.order));
  console.log('P01 actual order audit filter:',new URL(admin.url()).searchParams.get('filters[order][id]'));
  for(const employee of ['P01 Анна','P01 Борис']) for(const action of ['Открыли заказ','Открыли редактор заказа']) {
    const row=admin.getByRole('row').filter({hasText:employee}).filter({has:admin.getByText(action,{exact:true})});
    await row.waitFor();assert.equal(await row.count(),1);assert((await row.textContent()).includes('Заказ #'+fixture.order));
  }
  await admin.screenshot({path:artifacts+'/p01-audit-order-history.png'});
  const orderRow=admin.getByRole('row').filter({hasText:'Изменили заказ'}).filter({hasText:'P01 Анна'});
  await orderRow.waitFor();assert.equal(await orderRow.count(),1);
  assert((await orderRow.textContent()).includes('Заказ #'+fixture.order));
  assert((await orderRow.textContent()).includes('Имя для связи'));
  assert.equal(await admin.getByRole('row').filter({hasText:'Изменили товар'}).count(),0,'Order filter excludes product changes.');
  const search=admin.locator('.fi-ta input[type=search]').first();
  await search.fill('P01 Борис');await orderRow.waitFor({state:'hidden'});
  await search.fill('P01 Анна');await orderRow.waitFor();await admin.screenshot({path:artifacts+'/p01-audit-order.png'});
  const orderDetails=orderRow.getByText('Подробности',{exact:true});
  if(await orderDetails.count())await orderDetails.click();else await orderRow.click();
  const details=admin.locator('.fi-modal-window:visible').filter({hasText:'Код события'});
  await details.waitFor();assert((await details.textContent()).includes('order.updated'));
  assert((await details.textContent()).includes('Админка'));
  assert(!(await details.textContent()).includes('P01 покупатель Анны'));
  await admin.screenshot({path:artifacts+'/p01-audit-order-details.png'});
  const unfiltered=new URL(fixture.journal);unfiltered.search='';await admin.goto(unfiltered.href);
  await admin.locator('.fi-ta input[type=search]').first().fill('P01 Анна');
  for(const action of ['Открыли карточку товара','Открыли редактор товара']){
    await admin.getByRole('row').filter({hasText:'Товар #'+fixture.product}).filter({hasText:'P01 Анна'}).filter({has:admin.getByText(action,{exact:true})}).first().waitFor();
  }
  await admin.screenshot({path:artifacts+'/p01-audit-product-history.png'});
  const productRow=admin.getByRole('row').filter({hasText:'Изменили товар'}).filter({hasText:'P01 Анна'}).filter({hasText:'Название'}).filter({hasText:'Товар #'+fixture.product+' · P01 товар Анны'});
  await productRow.waitFor();const productDetails=productRow.getByText('Подробности',{exact:true});
  if(await productDetails.count())await productDetails.click();else await productRow.click();
  await admin.getByText('P01 товар → P01 товар Анны',{exact:true}).waitFor();
  await admin.screenshot({path:artifacts+'/p01-audit-product-details.png'});
  await admin.keyboard.press('Escape');
  const aggregateRow=admin.getByRole('row').filter({hasText:'Изменили связанные данные товара'}).filter({hasText:'P01 Анна'}).filter({hasText:'Вариантные характеристики'}).filter({hasText:'Товар #'+fixture.offer+' · P01 предложение Анны'});
  await aggregateRow.waitFor();
  const compositionRow=admin.getByRole('row').filter({hasText:'Изменили связанные данные товара'}).filter({hasText:'P01 Анна'}).filter({hasText:'Состав и количества комплекта'}).filter({hasText:'Товар #'+fixture.kit_offer+' · P257 предложение комплекта'});
  await compositionRow.waitFor();await admin.screenshot({path:artifacts+'/p257-audit-aggregate.png'});
  await adminContext.close();
  console.log('P01_JOURNAL_UI_PASS');
  console.log('P01_BROWSER_PASS');
} catch(error) {
  for(const [label,page] of [['A',pageA],['B',pageB],['admin',pageAdmin]])if(page&&!page.isClosed()){
    console.error('P01 browser failure',label,new URL(page.url()).pathname,
      'alerts:',(await page.locator('[role="alert"], [role="status"], .fi-fo-field-wrp-error-message').allTextContents()).map(x=>x.trim().slice(0,200)),
      'inputs:',await page.locator('.fi-modal-window:visible input').evaluateAll(nodes=>nodes.map(el=>({id:el.id,type:el.type,name:el.name}))));
    await page.screenshot({path:artifacts+'/p01-failure-'+label+'.png'}).catch(()=>{});
  }
  throw error;
} finally { await Promise.all([browserA.close(), browserB.close()]); }

// П01 проверяет настоящий N03 event; его synthetic история не является входом N02.
const cleanup=JSON.parse(execFileSync('php',['tests/Manual/P01PresenceFixture.php','cleanup-notification',String(fixture.order)],{encoding:'utf8'}));
assert.deepEqual(cleanup,{p01_admin_notification_before:1,p01_notification_after:0,n02_initial_notifications:0});
console.log('P01_FIXTURE_ISOLATION_PASS',JSON.stringify(cleanup));
