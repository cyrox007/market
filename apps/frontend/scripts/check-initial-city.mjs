/** Actual production Vite/SSR header, synthetic geography, no external traffic. */
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { mkdirSync, writeFileSync } from 'node:fs';
import { resolve, join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
const app=resolve(new URL('..',import.meta.url).pathname);
const out=resolve(process.env.CITY_EVIDENCE_DIR??'city-evidence'); mkdirSync(out,{recursive:true});
const port=Number(process.env.CITY_API_PORT??19868), origin=`http://127.0.0.1:${port+1}`;
const { chromium }=await import(pathToFileURL(resolve(process.env.PLAYWRIGHT_MODULE)));
const fixture=spawn(process.execPath,[fileURLToPath(new URL('./check-a06-review.mjs',import.meta.url))],{env:{...process.env,A06_APP:app,A06_API_PORT:String(port),A06_OUTPUT:out,A06_FIXTURE_ONLY:'1',A06_WAIT_ATTEMPTS:'80',AUTH_MODE:'guest',A07_FIXTURE:'1',PRODUCT_CONTRACT:'1'},stdio:['ignore','pipe','inherit']});
const lipetsk={externalId:'4800000100000',name:'Липецк',label:'Липецкая область, Липецк',source:'kladr'};
const voronezh={externalId:'3600000100000',name:'Воронеж',label:'Воронежская область, Воронеж',source:'kladr'};
const shipping={ [lipetsk.externalId]:{id:47,name:'Липецкая область',slug:'lipetsk',type:'region',parent_id:null}, [voronezh.externalId]:{id:48,name:'Воронежская область',slug:'voronezh',type:'region',parent_id:null} };
const results=[]; let browser;
try {
  await Promise.race([new Promise(ok=>fixture.stdout.on('data',d=>{if(d.toString().includes('fixture ready'))ok();})),once(fixture,'exit').then(code=>{throw Error('SSR fixture closed: '+code);})]);
  browser=await chromium.launch({executablePath:process.env.CITY_CHROMIUM || undefined,args:['--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE localhost, EXCLUDE 127.0.0.1','--disable-background-networking']});
  const cases=[[1440,900],[390,844],[320,600]].flatMap(([width,height])=>['denied','detected'].map(mode=>({width,height,mode})));
  cases.push({width:390,height:844,mode:'manual-pending'},{width:390,height:844,mode:'checkout-pending'});
  for(const {width,height,mode} of cases) {
    const context=await browser.newContext({viewport:{width,height},serviceWorkers:'block'});
    const logs=[]; const errors=[];
    await context.addInitScript(mode=>{
      // Do not seed cookie consent. The actual user-facing button is clicked while
      // permission/position is deliberately pending, without any real geolocation.
      window.fixtureGeoCalls=0; window.fixturePermissionCalls=0;
      Object.defineProperty(navigator,'permissions',{configurable:true,value:{query:()=>{
        window.fixturePermissionCalls++;
        return mode==='denied'?new Promise(resolve=>{window.fixtureReleaseGeo=()=>resolve({state:'denied'});}):Promise.resolve({state:'granted'});
      }}});
      Object.defineProperty(navigator,'geolocation',{configurable:true,value:{getCurrentPosition:(ok)=>{window.fixtureGeoCalls++;window.fixtureReleaseGeo=()=>ok({coords:{latitude:10,longitude:20},timestamp:Date.now()});}}});
    },mode);
    await context.route('**/*',async route=>{
      const req=route.request(), url=new URL(req.url());
      if(url.hostname!=='127.0.0.1'||![String(port),String(port+1)].includes(url.port))return route.abort();
      const path=url.pathname, cors={'access-control-allow-origin':origin,'access-control-allow-credentials':'true','access-control-allow-headers':'content-type,accept,x-private-price-context','access-control-allow-methods':'GET,POST,OPTIONS'};
      if(!path.startsWith('/api/v1/'))return route.continue();
      if(req.method()==='OPTIONS')return route.fulfill({status:204,headers:cors});
      logs.push({path,method:req.method(),params:Object.fromEntries(url.searchParams),body:req.postDataJSON?.()??null});
      const json=body=>route.fulfill({json:body,headers:cors});
      if(path.endsWith('/localities/detect'))return json({data:[voronezh]});
      if(path.endsWith('/localities/regions'))return json({data:[{externalId:'4800000000000',name:'Липецкая',label:'Липецкая область'},{externalId:'3600000000000',name:'Воронежская',label:'Воронежская область'}]});
      if(path.endsWith('/address-directory/localities')||path.endsWith('/localities'))return json({data: url.searchParams.get('q')?.toLowerCase().includes('ворон')?[voronezh]:[lipetsk]});
      for(const row of [lipetsk,voronezh]) if(path.endsWith('/localities/'+row.externalId))return json({data:row,shippingLocation:shipping[row.externalId]});
      // Actual product hook receives a region-specific synthetic price and stock; existing fixture handles all other reads.
      if(path.endsWith('/products/fixture-regular')&&url.searchParams.has('directory_external_id')) {
        const response=await route.fetch();const body=await response.json();const id=url.searchParams.get('directory_external_id');
        body.product.price=id===lipetsk.externalId?14765:18499;body.product.stock=id===lipetsk.externalId?3:7;body.product.nearest_stock=body.product.stock;
        return json(body);
      }
      if(path.endsWith('/shipping/quote')) {const b=req.postDataJSON();return json({available:true,selected:{delivery:{days_min:2,days_max:3}},options:[],pickup:[{warehouse_id:b.region_id,name:'Тестовый пункт '+b.region_id,address:'Тестовый адрес',ready:{days_min:1,days_max:1,label:'Завтра'}}]});}
      if(path.endsWith('/orders')&&req.method()==='POST')throw Error('Unexpected order write');
      return route.continue();
    });
    try {
      const page=await context.newPage();page.setDefaultTimeout(15000);page.on('pageerror',err=>errors.push(err.message));
      if(mode==='detected') {
        // Both actual route shapes must remain quiet, including an auth redirect.
        for(const path of ['/orders','/orders/123']) {
          await page.goto(origin+path,{waitUntil:'domcontentloaded'});
          await page.waitForFunction(()=>performance.getEntriesByName('storefront-route-ready').length>0);
          await page.waitForTimeout(100);
          assert.equal(await page.evaluate(()=>window.fixturePermissionCalls),0,path+' must not query permission');
          assert.equal(await page.evaluate(()=>window.fixtureGeoCalls),0,path+' must not request position');
          assert.equal(await page.evaluate(()=>localStorage.getItem('customer_locality_initial_attempt')),null);
        }
      }
      await page.goto(origin+'/',{waitUntil:'domcontentloaded'});
      await page.waitForFunction(()=>typeof window.fixtureReleaseGeo==='function');
      const cookie=page.getByRole('button',{name:'Принять',exact:true});
      await cookie.waitFor(); await cookie.click();
      await cookie.waitFor({state:'hidden'});
      assert.equal(await page.evaluate(()=>localStorage.getItem('cookie_consent_v1')),'accepted');
      const header=page.locator('header');
      if(mode==='manual-pending') {
        await header.getByRole('button',{name:'Выберите город',exact:true}).click();
        const dialog=page.getByRole('dialog',{name:'Выберите город доставки'});await dialog.waitFor();
        await page.evaluate(()=>window.fixtureReleaseGeo());
        assert.equal(await page.evaluate(()=>localStorage.getItem('customer_locality')),null,'pending auto must not apply in manual form');
        await dialog.getByRole('textbox',{name:'Населённый пункт'}).fill('Воронеж');
        await dialog.getByRole('button',{name:new RegExp(voronezh.name+' '+voronezh.label)}).click();await dialog.waitFor({state:'hidden'});
        await header.getByRole('button',{name:'Воронеж',exact:true}).waitFor();
        assert.equal(await page.getByText('Ваш город:',{exact:false}).count(),0);
        assert.equal(logs.filter(l=>l.path.endsWith('/localities/detect')).length,0);
        await page.reload({waitUntil:'domcontentloaded'});await page.waitForFunction(()=>performance.getEntriesByName('storefront-route-ready').length>0);
        await header.getByRole('button',{name:'Воронеж',exact:true}).waitFor();
        assert.equal(await page.evaluate(()=>window.fixturePermissionCalls),0);
        assert.deepEqual(errors,[]);results.push({width,mode,manual:'Воронеж',lateAutoIgnored:true});console.log('PASS',results.at(-1));continue;
      }
      if(mode==='checkout-pending') {
        await page.goto(origin+'/checkout',{waitUntil:'domcontentloaded'});
        await page.waitForFunction(()=>performance.getEntriesByName('storefront-route-ready').length>0);
        const lowerSubmit=page.getByRole('button',{name:'Оформить заказ в блоке оплаты',exact:true});
        const summarySubmit=page.getByRole('button',{name:'Оформить заказ',exact:true});
        await lowerSubmit.waitFor({state:'visible'});
        assert.equal(await lowerSubmit.evaluate(button=>button.form?.contains(document.getElementById('checkout-payment')) && button.type==='submit'),true);
        assert.equal(await summarySubmit.evaluate(button=>button.form?.contains(document.getElementById('checkout-payment'))),true);
        assert.equal(await lowerSubmit.isDisabled(),await summarySubmit.isDisabled());
        const payment=await page.getByRole('heading',{name:'Оплата',exact:true}).boundingBox();
        const lower=await lowerSubmit.boundingBox();
        assert.ok(payment && lower && lower.y>payment.y,'lower checkout action follows payment');
        console.log('CHECKOUT_LOWER_SUBMIT_BROWSER_PASS');
        assert.equal(await page.evaluate(()=>window.fixturePermissionCalls),0);
        assert.equal(await page.evaluate(()=>localStorage.getItem('customer_locality')),null);
        assert.equal(await page.evaluate(()=>localStorage.getItem('customer_locality_initial_attempt')),'pending');
        await page.goto(origin+'/',{waitUntil:'domcontentloaded'});
        await page.getByText('Ваш город:',{exact:false}).waitFor();await header.getByRole('button',{name:'Липецк',exact:true}).waitFor();
        assert.equal(await page.evaluate(()=>window.fixturePermissionCalls),0,'reload with pending native attempt resumes without permission query');
        assert.equal(await page.evaluate(()=>window.fixtureGeoCalls),0);
        assert.equal(await page.evaluate(()=>localStorage.getItem('customer_locality_initial_attempt')),'complete');
        assert.deepEqual(errors,[]);results.push({width,mode,initial:'Липецк',resumedWithoutPrompt:true});console.log('PASS',results.at(-1));continue;
      }
      if(mode==='detected') {
        await page.locator('main a[href="/catalog/chairs"]:visible').first().click();
        await page.waitForURL('**/catalog/chairs');
        assert.equal(await page.evaluate(()=>window.fixtureGeoCalls),1,'safe navigation keeps the active attempt');
        await page.mouse.move(width-2,400);
      }
      await page.waitForFunction(()=>performance.getEntriesByName('storefront-route-ready').length>0);
      const mainTopBefore=await page.locator('main').first().evaluate(el=>el.getBoundingClientRect().top);
      const toastStart=Date.now();
      await page.evaluate(()=>window.fixtureReleaseGeo());
      const selected=mode==='denied'?lipetsk:voronezh;
      await page.getByText('Ваш город:',{exact:false}).waitFor();
      await header.getByRole('button',{name:selected.name,exact:true}).waitFor();
      assert.equal(await page.getByRole('dialog',{name:'Выберите город доставки'}).count(),0);
      assert.equal(await page.evaluate(()=>document.body.style.overflow==='hidden'),false);
      assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),true);
      const floating=page.locator('[data-city-notice]');
      await page.waitForTimeout(500);
      const mainTopDuring=await page.locator('main').first().evaluate(el=>el.getBoundingClientRect().top);
      assert.ok(Math.abs(mainTopDuring-mainTopBefore)<=1,'notice must not shift storefront layout');
      assert.equal(await floating.evaluate(el=>getComputedStyle(el).transitionDuration),'0.2s');
      await page.screenshot({path:join(out,`${mode}-${width}.png`)});
      const geoCalls=await page.evaluate(()=>window.fixtureGeoCalls);assert.equal(geoCalls,mode==='denied'?0:1);
      const stored=await page.evaluate(()=>JSON.parse(localStorage.getItem('customer_locality')));assert.equal(stored.locality.externalId,selected.externalId);assert.equal(stored.shippingLocation.id,shipping[selected.externalId].id);
      const newCity=selected===lipetsk?voronezh:lipetsk;
      if(mode==='detected') {
        if(width===320) {
          await floating.waitFor({state:'hidden',timeout:8500});
          assert.ok(Date.now()-toastStart>=5800,'notice stays for roughly six seconds');
          const mainTopAfter=await page.locator('main').first().evaluate(el=>el.getBoundingClientRect().top);
          assert.ok(Math.abs(mainTopAfter-mainTopBefore)<=1,'notice dismissal must not shift layout');
        } else await page.keyboard.press('Escape');
        await page.getByText('Ваш город:',{exact:false}).waitFor({state:'hidden'});
        await header.getByRole('button',{name:selected.name,exact:true}).click();
      } else await page.getByRole('button',{name:'Изменить',exact:true}).click();
      const dialog=page.getByRole('dialog',{name:'Выберите город доставки'});await dialog.waitFor();
      const autoButton=dialog.getByRole('button',{name:'Определить заново'});
      assert.equal(await autoButton.isVisible(),true);
      assert.equal(await autoButton.evaluate(el=>el.scrollWidth<=el.clientWidth+1),true,'automatic action text is not clipped');
      await dialog.getByRole('textbox',{name:'Населённый пункт'}).fill(newCity.name);
      await dialog.getByRole('button',{name:new RegExp(newCity.name+' '+newCity.label)}).waitFor();
      if(mode==='denied')await page.screenshot({path:join(out,`manual-${width}.png`)});
      await dialog.getByRole('button',{name:new RegExp(newCity.name+' '+newCity.label)}).click();await dialog.waitFor({state:'hidden'});
      await header.getByRole('button',{name:newCity.name,exact:true}).waitFor();
      await page.goto(origin+'/product/fixture-regular',{waitUntil:'domcontentloaded'});
      await page.waitForFunction(()=>performance.getEntriesByName('storefront-route-ready').length>0);
      for(let n=0;n<100;n++){if(logs.some(l=>l.path.endsWith('/products/fixture-regular')&&l.params.directory_external_id===newCity.externalId&&l.params.region_id===String(shipping[newCity.externalId].id))&&logs.some(l=>l.path.endsWith('/shipping/quote')&&l.body?.directory_external_id===newCity.externalId&&l.body?.region_id===shipping[newCity.externalId].id))break;await page.waitForTimeout(100);}
      assert.ok(logs.some(l=>l.path.endsWith('/products/fixture-regular')&&l.params.directory_external_id===newCity.externalId&&l.params.region_id===String(shipping[newCity.externalId].id)),'product regional request');
      assert.ok(logs.some(l=>l.path.endsWith('/shipping/quote')&&l.body?.directory_external_id===newCity.externalId&&l.body?.region_id===shipping[newCity.externalId].id),'quote regional request');
      await page.waitForFunction(price=>document.querySelector('main')?.innerText.replace(/\s/g,'').includes(price),newCity===lipetsk?'14765':'18499');
      assert.equal(await page.getByRole('dialog',{name:'Выберите город доставки'}).count(),0);
      assert.equal(await page.getByText('Ваш город:',{exact:false}).count(),0);
      assert.equal(await page.evaluate(()=>window.fixtureGeoCalls),0,'reload does not ask permission again');
      assert.equal(await page.evaluate(()=>window.fixturePermissionCalls),0,'reload does not query permission again');
      assert.deepEqual(errors,[]);
      results.push({width,mode,initial:selected.name,manual:newCity.name,geoCalls,productAndQuote:true});console.log('PASS',results.at(-1));
    } finally {await context.close();}
  }
} finally { await browser?.close();if(fixture.exitCode===null){fixture.kill('SIGTERM');await once(fixture,'exit').catch(()=>{});}writeFileSync(join(out,'report.json'),JSON.stringify(results,null,2)); }
