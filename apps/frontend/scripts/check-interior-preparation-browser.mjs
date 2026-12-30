/** Actual storefront/SSR and Chromium, synthetic catalogue and private-room API responses; no generator or external photos. */
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { mkdirSync, writeFileSync } from 'node:fs';
import { resolve, join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
const pw = process.env.PLAYWRIGHT_MODULE ? await import(pathToFileURL(resolve(process.env.PLAYWRIGHT_MODULE))) : await import('playwright');
const app=resolve(fileURLToPath(new URL('../',import.meta.url))); const out=resolve(process.env.AI03_OUTPUT??'ai03-evidence');mkdirSync(out,{recursive:true});
const port=Number(process.env.A06_API_PORT??19450);const origin=`http://127.0.0.1:${port+1}`;const disabled=process.env.AI03_EXPECT_DISABLED==='1';const generation=process.env.AI04_EXPECT_GENERATION==='1';
const fixture=spawn(process.execPath,[fileURLToPath(new URL('./check-a06-review.mjs',import.meta.url))],{env:{...process.env,A06_APP:app,A06_API_PORT:String(port),A06_OUTPUT:out,A06_FIXTURE_ONLY:'1',A06_WAIT_ATTEMPTS:'1000',PRODUCT_CONTRACT:'1',AUTH_MODE:'restored'},stdio:['ignore','pipe','inherit']});
let browser,page;const events=[];const errors=[];const jobs=new Map();let room,resultImage;let postCount=0;let deleted=0;
try {
 await Promise.race([new Promise(ok=>fixture.stdout.on('data',d=>{if(d.toString().includes('fixture ready'))ok(true);})),once(fixture,'exit').then(code=>{throw Error('Fixture closed: '+code);})]);
 browser=await pw.chromium.launch({executablePath:process.env.AI03_BROWSER,args:['--disable-background-networking','--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE localhost, EXCLUDE 127.0.0.1']});
 const context=await browser.newContext({viewport:{width:390,height:844}});
 // SSR treats browsers without a session cookie as guests. Use the existing synthetic fixture convention only.
 await context.addCookies([{name:'laravel-session',value:'fixture-ai03-auth',url:origin}]);
 await context.addInitScript(()=>{localStorage.setItem('region_first_visit_modal_shown','true');localStorage.setItem('cookie_consent_v1','accepted');});
 page=await context.newPage();page.setDefaultTimeout(20000);page.on('pageerror',e=>errors.push(e.message));page.on('console',m=>{if(m.type()==='error'&&/hydration|react error #4(18|23|25)/i.test(m.text()))errors.push(m.text());});
 const headers={'access-control-allow-origin':origin,'access-control-allow-credentials':'true','access-control-allow-headers':'content-type,x-csrf-token,idempotency-key','access-control-allow-methods':'GET,POST,DELETE,OPTIONS','cache-control':'private, no-store'};
 await context.route('**/*',async route=>{
  const req=route.request(),u=new URL(req.url()),p=u.pathname,m=req.method();
  if(['blob:','data:','about:'].includes(u.protocol))return route.continue();
  if(u.hostname!=='127.0.0.1'&&u.hostname!=='localhost')return route.abort();
  const match=p.match(/^\/api\/v1\/products\/(\d+)\/visualization-reference$/);
  if(!match&&!p.startsWith('/api/v1/interior-preparations'))return route.continue();
  if(m==='OPTIONS')return route.fulfill({status:204,headers});
  events.push({method:m,path:p,query:u.search});
  const json=(body,status=200)=>route.fulfill({status,headers,contentType:'application/json',body:JSON.stringify(body)});
  if(match){const sku=Number(match[1]);return json({product_id:sku,parent_id:101,sku:'TEST-'+sku,name:sku===900?'Сосна — выбранное ТП':'Дуб — выбранное ТП',slug:'fixture-variable',status:sku===901?'inherited_photo_only':'candidate',references:sku===901?[]:[{media_id:sku+1000,source:'own_catalog_photo',sha256:'a'.repeat(64),bytes:1000,mime_type:'image/jpeg',width:320,height:300}]});}
  if(p.endsWith('/availability'))return json({preparation_enabled:true,generation:generation?'available':'unconfigured',csrf_token:'synthetic-csrf',consent_version:generation?'room-gen-v1-synthetic':'room-preparation-pilot-v1',consent_description:generation?'Согласие на тестовую генерацию (синтетический стенд)':'Согласие на локальную подготовку тестового фото'});
  if(p==='/api/v1/interior-preparations'&&m==='GET')return json({data:[...jobs.values()].filter(j=>j.product_id===Number(u.searchParams.get('product_id')))});
  if(p==='/api/v1/interior-preparations'&&m==='POST'){
   assert.equal(req.headers()['x-csrf-token'],'synthetic-csrf');assert.ok(req.headers()['idempotency-key']);assert.match(req.headers()['content-type'],/multipart\/form-data; boundary=/);
   const multipart=req.postDataBuffer().toString('utf8');assert.match(multipart,/name="product_id"\r\n\r\n900\r\n/);assert.match(multipart,/name="media_id"\r\n\r\n1900\r\n/);assert.match(multipart,/name="consent"\r\n\r\n1\r\n/);assert.ok(multipart.includes(generation?'room-gen-v1-synthetic':'room-preparation-pilot-v1'));
   postCount++;const job={id:'00000000-0000-4000-8000-000000000003',product_id:900,media_id:1900,reference_sha256:'a'.repeat(64),status:'queued',room:{width:320,height:300,bytes:room.length},expires_at:new Date(Date.now()+86400000).toISOString(),failure_code:null,generation:generation?'available':'unconfigured',generation_status:null,generated:false,cleanup_pending:false};jobs.set(job.id,job);return json(job,202);
  }
  const id=p.split('/')[4]; const job=jobs.get(id);if(!job)return json({message:'Not found'},404);
  if(p.endsWith('/result')){assert.equal(job.generated,true);return route.fulfill({status:200,headers,contentType:'image/jpeg',body:resultImage});}
  if(p.endsWith('/photo'))return route.fulfill({status:200,headers,contentType:'image/jpeg',body:room});
  if(m==='DELETE'){assert.equal(req.headers()['x-csrf-token'],'synthetic-csrf');jobs.delete(id);deleted++;return route.fulfill({status:204,headers});}
  job.status='prepared';if(generation){if(job.generation_status==='accepted'){job.generation_status='completed';job.generated=true;}else if(job.generation_status!=='completed'){job.generation_status='accepted';} }return json(job);
 });
 assert.equal((await page.goto(origin+'/product/fixture-variable?variant=900',{waitUntil:'domcontentloaded'})).status(),200);
 await page.waitForFunction(()=>performance.getEntriesByName('storefront-route-ready').length>0);
 await page.getByRole('heading',{name:'Вариативный товар — стол из массива',exact:true}).waitFor();
 const button=page.getByRole('button',{name:'Примерить в своей комнате'});
 if(disabled){assert.equal(await button.count(),0);assert.equal(events.length,0);writeFileSync(join(out,'report.json'),JSON.stringify({sha:process.env.A08_SHA??null,disabled:true,events,errors},null,2));assert.deepEqual(errors,[]);console.log('AI03_DEFAULT_OFF_PASS');}
 else {
  // Mobile BottomBar uses 'Профиль'; aria-expanded exists only for an authenticated account.
  await page.locator('nav[aria-label="Нижнее меню"] button[aria-label="Профиль"][aria-expanded]').waitFor();
  room=Buffer.from(await page.evaluate(()=>{const canvas=document.createElement('canvas');canvas.width=320;canvas.height=300;const ctx=canvas.getContext('2d');ctx.fillStyle='#ded4c5';ctx.fillRect(0,0,320,220);ctx.fillStyle='#987e60';ctx.fillRect(0,220,320,80);ctx.fillStyle='#f9f8f2';ctx.fillRect(45,28,110,110);ctx.fillStyle='#728b91';ctx.fillRect(45,78,110,5);return canvas.toDataURL('image/jpeg',0.9).split(',')[1];}),'base64');
  if(generation)resultImage=Buffer.from(await page.evaluate(()=>{const canvas=document.createElement('canvas');canvas.width=400;canvas.height=300;const ctx=canvas.getContext('2d');ctx.fillStyle='#efe4d4';ctx.fillRect(0,0,400,300);ctx.fillStyle='#664932';ctx.fillRect(60,125,280,25);ctx.fillRect(80,150,20,90);ctx.fillRect(300,150,20,90);ctx.fillStyle='#812e2e';ctx.font='bold 18px sans-serif';ctx.fillText('SYNTHETIC TEST — NOT AI',48,45);return canvas.toDataURL('image/jpeg',0.9).split(',')[1];}),'base64');
  const action=generation?'Создать визуализацию':'Подготовить фото';
  await button.click();const dialog=page.getByRole('dialog',{name:'Примерка в интерьере'});await dialog.getByText('Артикул TEST-900').waitFor();await dialog.getByText(generation?/После вашего согласия будет создана одна/:/Генерация пока не подключена/).waitFor();
  assert.equal(await dialog.getByRole('button',{name:action}).isEnabled(),false);
  await dialog.getByLabel('Фото вашей комнаты').setInputFiles({name:'synthetic-room.jpg',mimeType:'image/jpeg',buffer:room});await dialog.getByText(generation?'Согласие на тестовую генерацию (синтетический стенд)':'Согласие на локальную подготовку тестового фото').click();
  await dialog.getByRole('button',{name:action}).click();
  if(generation){await dialog.getByText('Создаётся визуализация').waitFor();assert.equal(await dialog.getByAltText('Приблизительная визуализация выбранного товара в комнате').count(),0);await dialog.getByText('Визуализация готова').waitFor();await page.waitForFunction(()=>{const i=document.querySelector('img[alt="Приблизительная визуализация выбранного товара в комнате"]');return i?.complete&&i.naturalWidth===400;});}
  else await dialog.getByText(/Фото подготовлено\. Это не результат генерации/).waitFor();
  await dialog.getByAltText('Ваше подготовленное фото комнаты').waitFor();await page.waitForFunction(()=>{const i=document.querySelector('img[alt="Ваше подготовленное фото комнаты"]');return i?.complete&&i.naturalWidth===320;});
  assert.equal(postCount,1);assert.equal(await dialog.getByRole('button',{name:/Сгенерировать|Оплатить/}).count(),0);
  assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));await page.screenshot({path:join(out,'mobile-prepared.png')});
  await page.setViewportSize({width:1440,height:900});await page.waitForTimeout(300);assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));await page.screenshot({path:join(out,'desktop-prepared.png')});
  await dialog.getByRole('button',{name:'Закрыть'}).click();await dialog.waitFor({state:'hidden'});
  const variantPicker=page.getByRole('combobox',{name:'Цвет:',exact:true});assert.equal(await variantPicker.locator('option[value=oak]').textContent(),'Дуб');await variantPicker.selectOption('oak');await page.waitForFunction(()=>new URL(location.href).searchParams.get('variant')==='901');await page.getByRole('button',{name:'Открыть фото 1 на весь экран',exact:true}).locator('img[src*="variant-oak-0-desktop.jpg"]').waitFor();await button.click();await dialog.getByText('Артикул TEST-901').waitFor();
  await dialog.getByText(/только общее фото/).waitFor();assert.equal(await dialog.getByAltText('Ваше подготовленное фото комнаты').count(),0);assert.equal(await dialog.getByAltText('Приблизительная визуализация выбранного товара в комнате').count(),0);assert.equal(await dialog.getByRole('button',{name:action}).count(),0);
  await dialog.getByRole('button',{name:'Закрыть'}).click();await dialog.waitFor({state:'hidden'});
  assert.equal(await variantPicker.locator('option[value=pine]').textContent(),'Сосна');await variantPicker.selectOption('pine');await page.waitForFunction(()=>new URL(location.href).searchParams.get('variant')==='900');await page.getByRole('button',{name:'Открыть фото 1 на весь экран',exact:true}).locator('img[src*="variant-pine-0-desktop.jpg"]').waitFor();await button.click();await dialog.getByText('Артикул TEST-900').waitFor();
  await dialog.getByText(generation?'Визуализация готова':/Фото подготовлено\. Это не результат генерации/).waitFor();
  if(generation){await dialog.getByAltText('Приблизительная визуализация выбранного товара в комнате').waitFor();await dialog.getByAltText('Ваше подготовленное фото комнаты').waitFor();}
  await dialog.getByRole('button',{name:'Удалить фото'}).click();await dialog.getByLabel('Фото вашей комнаты').waitFor();assert.equal(deleted,1);assert.equal(jobs.size,0);assert.equal(postCount,1);
  assert.deepEqual(errors,[]);writeFileSync(join(out,'report.json'),JSON.stringify({sha:process.env.A08_SHA??null,disabled:false,synthetic:true,generated:false,syntheticResultVerified:generation,postCount,deleted,events,errors},null,2));console.log(generation?'AI04_SYNTHETIC_RESULT_FLOW_PASS':'AI03_STOREFRONT_BROWSER_PASS');
 }
 await context.close();
} catch(error) {
 console.error('AI03 synthetic failure:',JSON.stringify({events,errors,postCount,deleted}));
 if(page){await page.screenshot({path:join(out,'failure-synthetic.png')}).catch(()=>{});}
 writeFileSync(join(out,'failure-report.json'),JSON.stringify({sha:process.env.A08_SHA??null,synthetic:true,pathname:page?new URL(page.url()).pathname:null,events,errors,message:String(error)},null,2));
 throw error;
} finally {await browser?.close();fixture.kill('SIGTERM');await Promise.race([once(fixture,'exit'),new Promise(r=>setTimeout(r,2000))]);}
