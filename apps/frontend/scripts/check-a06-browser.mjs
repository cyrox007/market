const engine = process.env.ENGINE ?? 'chromium';
import assert from 'node:assert/strict';
import {createServer} from 'node:http';
import {mkdirSync,readFileSync,writeFileSync} from 'node:fs';
import {createRequire} from 'node:module';
import {fileURLToPath,pathToFileURL} from 'node:url';
import {resolve,join} from 'node:path';
import {tmpdir} from 'node:os';
import {deflateSync,crc32} from 'node:zlib';
import {spawn} from 'node:child_process';
const require = createRequire(import.meta.url);
const {chromium,firefox,webkit}=process.env.PLAYWRIGHT_MODULE
  ? await import(pathToFileURL(resolve(process.env.PLAYWRIGHT_MODULE)))
  : require('playwright-core');
const cwd=resolve(process.env.A06_APP ?? process.env.A05_APP ?? fileURLToPath(new URL('../',import.meta.url)));
const output=resolve(process.env.A06_OUTPUT ?? join(tmpdir(),'market-a06-evidence'));
const fontDir=resolve(process.env.A05_FONTS_DIR ?? join(output,'fonts'));
const fontCss=resolve(cwd,'scripts/a05-fixture/fonts.css');
mkdirSync(output,{recursive:true});
const save=(name,data)=>writeFileSync(join(output,name),data);
if(!['chromium','firefox','webkit'].includes(engine))throw Error('ENGINE: chromium|firefox|webkit');
const tag = process.argv[2] ?? 'base';
const rows = [];
const apiRequests = [];
const imageEvents = [];
const port = Number(process.env.A06_API_PORT || 19255);
const resource = (role, ix, size) => 'http://127.0.0.1:' + port + '/img/' + role + '-' + ix + '-' + size + '.jpg';
const products = Array.from({length:60},(_,i)=>({id:100+i,on_sale:i%2===1, name:i%2?'Удлинённое название товара — обеденный стул для гостиной из массива дуба №'+i:'Тестовый товар '+i,slug:'fixture-chair-'+i,sku:'TEST-'+i, price:i%2?1234567+i:8500+i,old_price:i%2?1987654:null, stock:8,in_stock:true,stock_known:true,rating:4.5,reviews_count:0,images:[resource('product',i,'desktop')],image:resource('product',i,'desktop'),variants:[],colors:[],specifications:[]}));
const productContract=process.env.PRODUCT_CONTRACT==='1';
const customer={id:73,name:'Тестовый покупатель',email:'synthetic@example.test'};
const region={id:47,slug:'test-long-city',type:'city',name:'Александровск-Сахалинский — тестовый населённый пункт'};
const place={externalId:'1234567890123',name:region.name,label:'Сахалинская область, '+region.name,source:'gar'};
const kinds=['regular','variable','bundle'];
const customerPath=(process.env.AUTH_MODE||'restored')==='restored';
let cartCount=0, items=[];
const variants=[['pine','Сосна',8500],['oak','Дуб',9800]].map(([key,name,price],i)=>({
 id:900+i,sku:'TEST-0'+i,price,old_price:11990,stock:8,in_stock:true,stock_known:true,specifications:[],
 variation_attributes:[{attribute_slug:'variant',value_slug:key,value_name:name}],
 images:[0,1].map(n=>resource('variant-'+key,n,'desktop')),
}));
const category={id:99, name:'Стулья', slug:'chairs', children:[],products_count:products.length};
const delayApi=Number(process.env.API_DELAY??0);
const failFeatured=process.env.FEATURED_PARTIAL==='1';
const delayImage=Number(process.env.IMAGE_DELAY??0);
let amount = 5, lowerAmount = 5, delay = 0, broken = {};
// Small deterministic non-photographic image, no production assets. Supply the
// archived measurement fixture explicitly when comparing its exact LCP transfer.
function syntheticPng() {
  const width=640,height=420;
  const header=Buffer.alloc(13);
  header.writeUInt32BE(width,0);header.writeUInt32BE(height,4);header[8]=8;header[9]=2;
  const row=width*3+1;
  const rgb=Buffer.alloc(row*height);
  for(let y=0;y<height;y++)for(let x=0;x<width;x++){
    const i=y*row+x*3+1;
    rgb[i]=90+(x>>3);rgb[i+1]=64+(y>>3);rgb[i+2]=96+((x^y)>>4);
  }
  function chunk(name,data){
    const type=Buffer.from(name),length=Buffer.alloc(4),crc=Buffer.alloc(4);
    length.writeUInt32BE(data.length);crc.writeUInt32BE(crc32(Buffer.concat([type,data])));
    return Buffer.concat([length,type,data,crc]);
  }
  return Buffer.concat([Buffer.from([137,80,78,71,13,10,26,10]),chunk('IHDR',header),chunk('IDAT',deflateSync(rgb)),chunk('IEND',Buffer.alloc(0))]);
}
const fixtureImage=process.env.A05_IMAGE_FIXTURE ? readFileSync(process.env.A05_IMAGE_FIXTURE) : syntheticPng();
const fixtureMime=fixtureImage[0]===137?'image/png':'image/jpeg';
const front = port + 1;
const mode = process.env.FONT_MODE || 'fast';
if (!['fast','slow','blocked'].includes(mode)) throw new Error('FONT_MODE: fast, slow, blocked');
const origin = 'http://127.0.0.1:' + front;
const slide = (role, i) => ({
  id: i+1, title: 'Новая коллекция: мебель для гостиной '+(i+1), description: 'Длинное описание сезонной коллекции',
  image: resource(role,i,'desktop'), image_mobile: i === 3 ? null : resource(role,i,'mobile'),
  link: '/catalog', button_text: 'Смотреть каталог', badge_text: 'Акция',
});
const api = createServer((req,res)=>{
  const parsed = new URL(req.url,'http://127.0.0.1');
  const path=parsed.pathname;
  res.setHeader('Access-Control-Allow-Origin',origin);
  res.setHeader('Access-Control-Allow-Credentials','true');
  res.setHeader('Access-Control-Allow-Headers',req.headers['access-control-request-headers'] ?? 'content-type');
  res.setHeader('Access-Control-Allow-Methods','GET, POST, PUT, OPTIONS');
  if(req.method==='OPTIONS')return res.writeHead(204).end();
  res.setHeader('Timing-Allow-Origin',origin);
  if(path.startsWith('/img/')) {
    imageEvents.push({path,at:Date.now()});
    if(productContract&&path.includes('broken-img'))return res.writeHead(404).end();
    const send=()=>{
      if(res.destroyed) return;
      const err=broken[path];
      res.writeHead(err||200,{'Content-Type':fixtureMime,'Cache-Control':'public, max-age=3600'}).end(err?'':fixtureImage);
    };
    return delayImage?setTimeout(send,delayImage):send();
  }
  const hit={path, query:parsed.search, via: req.headers.origin ? 'browser' : 'SSR', at:Date.now(), method:req.method}; apiRequests.push(hit);
  let body={data:[]};
  const categoryData=n=>({items,subtotal:n*1234567,item_count:n,is_empty:!n});
  if(productContract&&path.endsWith('/cart')&&req.method==='POST') {
    let chunks='';req.on('data',x=>chunks+=x);req.on('end',()=>{
      const payload=JSON.parse(chunks), quantity=payload.quantity||1;
      cartCount+=quantity;
      items=[{id:1,product_id:payload.product_id,name:'Тестовая покупка',slug:'fixture-regular',price:1234567,quantity:cartCount,total:cartCount*1234567,image:null,sku:'TEST-0',in_stock:true,stock:8,stock_known:true,available_to_order:true}];
      res.writeHead(200,{'Content-Type':'application/json'}).end(JSON.stringify({...categoryData(cartCount),cart:categoryData(cartCount),item:items[0],count:cartCount,requested_quantity:quantity,added_quantity:quantity,was_adjusted:false,message:'Товар добавлен'}));
    }); return;
  }
  if(productContract&&path.endsWith('/cart/1')&&req.method==='PUT') {
    let chunks='';req.on('data',x=>chunks+=x);req.on('end',()=>{
      const payload=JSON.parse(chunks), quantity=payload.quantity;
      cartCount=quantity;
      items=items.map(item=>({...item,quantity,total:quantity*item.price}));
      res.writeHead(200,{'Content-Type':'application/json'}).end(JSON.stringify({...categoryData(cartCount),item:items[0],count:cartCount,requested_quantity:quantity,updated_quantity:quantity,was_adjusted:false,message:'Количество обновлено'}));
    });return;
  }
  if(path.endsWith('/storefront/bootstrap')) body={user:productContract&&customerPath?customer:null,counters:{cart:cartCount,wishlist:0,compare:0},cart:categoryData(cartCount),wishlist:{data:[]},compare:{products:[],count:0}};
  if(path.endsWith('/counters'))body={cart:cartCount,wishlist:0,compare:0};
  if(path.endsWith('/cart'))body=categoryData(cartCount);
  if(path.endsWith('/wishlist'))body={data:[]};
  if(path.endsWith('/compare'))body={products:[],count:0};
  if(path.endsWith('/auth/me'))body={user:productContract&&customerPath?customer:null};
  if(path.endsWith('/localities/regions'))body={data:[{externalId:'test-region-47',name:'Сахалинская область',label:'Сахалинская область'}]};
  if(path.endsWith('/address-directory/localities'))body={data:[place]};
  if(path.endsWith('/localities/'+place.externalId))body={data:place,shippingLocation:region};
  if(path.endsWith('/shipping/quote'))body={available:true,selected:{delivery:{days_min:2,days_max:3}},options:[],pickup:[{warehouse_id:47,name:'Тестовый ПВЗ',address:'Тестовая ул., 17',ready:{days_min:1,days_max:1,label:'Завтра'}}]};
  if(path.endsWith('/shipping/pickup-options'))body={pickup:[{warehouse_id:47,store_id:47,name:'Тестовый ПВЗ',address:'Тестовая ул., 17',ready:{days_min:1,days_max:1,label:'Завтра'}}]};
  if(productContract && path.includes('/products/fixture-')) {
    const kind=path.split('/').at(-1).replace(/^fixture-/,'');
    if(kinds.includes(kind)){
      const local=parsed.searchParams.has('directory_external_id')||parsed.searchParams.get('region_id')==='47';
      const n=kinds.indexOf(kind);
      const price=local?1476543:1234567;
      body={product:{...products[1],id:100+n,slug:'fixture-'+kind,sku:'TEST-'+n,
        name:kind==='regular'?'Обычный товар с длинным названием — стул из массива дуба':kind==='bundle'?'Продаваемый комплект — стол и стулья':'Вариативный товар — стол из массива',
        price,stock:local?3:8,stock_scope:local?'destination':'global',old_price:1987654,reviews_count:1,
        ...(kind==='regular'?{images:[resource('broken-img',0,'desktop'),products[1].image]}:{}),
        ...(kind==='variable'?{is_variable:true,variants:variants.map(v=>({...v,price:v.price+(local?1000:0),stock:local?3:8})),variation_attributes:[{attribute_slug:'variant',attribute_name:'Цвет',type:'string',values:[{slug:'pine',name:'Сосна'},{slug:'oak',name:'Дуб'}]}]}:{}),
        ...(kind==='bundle'?{is_sellable_bundle:true,is_bundle_configured:true,sellable_bundle_components:[{id:3001,product_id:100,sku:'CHAIR',name:'Состав: тестовый стул',quantity:2,unit_price:2000,total:4000}]}:{}),
      }};
    }
  }
  if(productContract && /\/products\/10[0-2]\/reviews$/.test(path))body={data:[{id:1,name:'Тестовый автор',rating:5,comment:'Поздний тестовый отзыв',created_at:'2026-01-01T10:00:00Z',is_approved:true}]};
  if (path.endsWith('/tree')) body={tree:[]};
  if (path.endsWith('/contact')) body={contact:{home_meta_title:'Market fixture',social_networks:[],phones:[],working_hours:[]}};
  if (path.endsWith('/sliders/home')) body={data:{
    top:{main:Array.from({length:amount},(_,i)=>slide('hero',i)),
    right_top:{...slide('side',0),image_mobile:null},right_bottom:{...slide('side',1),image_mobile:null}},
    bottom:Array.from({length:lowerAmount},(_,i)=>slide('lower',i)),
  }};
  if(path.endsWith('/categories')) body={data:[category]};
  if(path.endsWith('/categories/chairs')) body={category};
  if(path.endsWith('/products/featured')||path.endsWith('/related')||path.endsWith('/bundle')) body={data:products};
  if(path.endsWith('/products')||path.endsWith('/search')) {
    const per=Number(parsed.searchParams.get('per_page')||24)||24;
    const p=Math.max(1,Number(parsed.searchParams.get('page')||1)||1);
    const sort=parsed.searchParams.get('sort_by')||parsed.searchParams.get('sort')||'';
    const direction=parsed.searchParams.get('sort_order')||'';
    const source=parsed.searchParams.get('on_sale')==='1' ? products.filter(p=>p.on_sale) : products;
    const list=sort==='price'?[...source].sort((a,b)=>(direction==='desc'?-1:1)*(a.price-b.price)):source;
    body={data:list.slice((p-1)*per,p*per),meta:{current_page:p,last_page:Math.ceil(list.length/per),per_page:per,total:list.length}};
  }
  if(/\/products\/fixture-chair-\d+$/.test(path)) {
    const i=Number(path.split('-').at(-1));
    body={product:products[i]??null};
  }
  if(process.env.FAIL_FACETS&&path.endsWith('/products/filters')){
    return res.writeHead(503,{'Content-Type':'application/json'}).end('{"message":"fixture filters unavailable"}');
  }
  if(path.endsWith('/products/filters')) body={filters:{price:{min:500,max:15000}, attributes:[], colors:[{id:7,slug:'oak',name:'Дуб'}],sizes:[],manufacturers:[{id:1,slug:'fixture',name:'Тест'}],dimensions:{width:{min:500,max:1500}},has_sale:true}};
  if(failFeatured&&path.endsWith('/products/featured')&&!req.headers.origin){
    return res.writeHead(503,{'Content-Type':'application/json'}).end('{}');
  }
  const late=(failFeatured&&path.endsWith('/products/featured'))||path.endsWith('/products/filters')||path.endsWith('/related')||path.endsWith('/bundle')||(productContract&&path.endsWith('/reviews'));
  const send=()=>{if(!res.destroyed){ const json=JSON.stringify(body);hit.bytes=Buffer.byteLength(json);res.writeHead(200,{'Content-Type':'application/json'}).end(json); }};
  return (late||path.endsWith('/products')||path.endsWith('/search'))&&delayApi?setTimeout(send,delayApi):send();
});
await new Promise(r=>api.listen(port,'127.0.0.1',r));
const server = spawn(process.execPath,['--import','tsx','--input-type=module','-e', "const {createServer}=await import('./server/index.ts');(await createServer()).listen(process.env.PORT,'127.0.0.1')"],{
  cwd,env:{...process.env,NODE_ENV:'production',PORT:String(front),API_SSR_BASE_URL:'http://127.0.0.1:'+port+'/api/v1'},stdio:['ignore','ignore','pipe'],detached:true,
});
let stderr='';
server.stderr.on('data',d=>stderr+=d);
async function ready() {
  for(let n=0;n<80;n++) {
    try {const r=await fetch(origin+'/');if(r.ok) return await r.text();}catch {}
    await new Promise(r=>setTimeout(r,150));
  }
  throw Error(stderr);
}
let browser;
try {
  const html = await ready();
  save(tag+'-ssr.html',html);
  browser = await ({ chromium, firefox, webkit })[engine].launch(engine==='chromium' ? {
    executablePath:process.env.A05_CHROME || process.env.A04_CHROME,
    args:['--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE localhost, EXCLUDE 127.0.0.1','--disable-background-networking'],
  } : engine==='firefox'&&process.env.A06_FIREFOX ? {executablePath:process.env.A06_FIREFOX} : {});

  const scenarios=[
    {id:'01',name:'catalog-first',path:'/catalog/chairs',displayed:1},
    {id:'02',name:'catalog-direct-five',path:'/catalog/chairs?page=5',displayed:1},
    {id:'03',name:'catalog-load-one-five',path:'/catalog/chairs',more:4,displayed:5},
    {id:'04',name:'catalog-load-three-five',path:'/catalog/chairs?page=3',more:2,displayed:3},
    {id:'05',name:'catalog-filtered',path:'/catalog/chairs?on_sale=1',displayed:1},
    {id:'06',name:'catalog-sorted',path:'/catalog/chairs?sort=expensive',displayed:1},
    {id:'07',name:'catalog-sorted-filtered-page',path:'/catalog/chairs?sort=expensive&on_sale=1&page=2',displayed:1},
    {id:'08',name:'search-first',path:'/search?q=стул',displayed:1},
    {id:'09',name:'search-page-sorted',path:'/search?q=стул&page=3&sort=expensive',displayed:1},
    {id:'10',name:'multiple-products',path:'/catalog/chairs',more:2,displayed:3,cycles:2,multiple:true},
    {id:'15',name:'back-forward',path:'/catalog/chairs',more:2,displayed:3,cycles:3,forward:true},
    {id:'16',name:'slow-warm-return',path:'/catalog/chairs',more:2,displayed:3,slow:true},
    {id:'19',name:'mobile-filter-drawer',path:'/catalog/chairs',displayed:1,drawer:true},
    {id:'20',name:'resize',path:'/catalog/chairs',more:1,displayed:2,resize:true}
  ].filter(x=>!process.env.SCENARIOS||process.env.SCENARIOS.split(',').includes(x.id));
  const sizes=(process.env.SIZES??'390x844,1440x900').split(',').map(s=>s.split('x').map(Number));
  const aged = new Set();
  for (const spec of scenarios) for (const [width,height] of sizes) for (let run=0;run<Number(process.env.RUNS??1);run++) {
    if(spec.drawer&&width>=980)continue;
    if(run===1&&Number(process.env.A06_WARM_AGE)>0&&!aged.has(spec.id)){
      aged.add(spec.id);
      await new Promise(resolve=>setTimeout(resolve,Number(process.env.A06_WARM_AGE)));
    }
    const context=await browser.newContext({viewport:{width,height},reducedMotion:'reduce'});
    try {
      if(process.env.TRACES==='1'&&run===0)await context.tracing.start({screenshots:true,snapshots:true,sources:false});
      await context.route(/^https?:\/\/(?!127\.0\.0\.1(?::|\/))/,r=>r.abort());
      await context.route('https://fonts.googleapis.com/**',r=>r.fulfill({ path:fontCss,contentType:'text/css' }));
      await context.route('https://fonts.gstatic.com/**',async r=>{
        if(mode==='blocked') return r.fulfill({status:503,headers:{'access-control-allow-origin':'*'}});
        const file=new URL(r.request().url()).pathname.split('/').pop();
        if(!/^[A-Za-z0-9._-]+\.woff2$/.test(file))throw Error('unexpected font '+file);
        await r.fulfill({path:join(fontDir,file),contentType:'font/woff2',headers:{'access-control-allow-origin':'*'}});
      });
      // Browser requests build-time URL; same fixture is shared with the SSR API.
      await context.route(/^http:\/\/(?:127\.0\.0\.1|localhost):\d+\/api\/v1(?:\/|$)/,async r=>{
        const u=new URL(r.request().url());
        if(u.hostname==='127.0.0.1'&&Number(u.port)===port)return r.continue();
        try{
          const response=await r.fetch({url:'http://127.0.0.1:'+port+u.pathname+u.search,timeout:3000});
          await r.fulfill({response});
        }catch(error){
          if(!finished && !p?.isClosed())proxyErrors.push({path:u.pathname,error:String(error)});
          await r.abort().catch(()=>{});
        }
      });
      await context.addInitScript(()=>{localStorage.setItem('region_first_visit_modal_shown','true');localStorage.setItem('cookie_consent_v1','accepted');});
      const p=await context.newPage();p.setDefaultTimeout(7500);
      const errors=[];const errorDetails=[];const proxyErrors=[];const routes=[];let phase='initial',finished=false;
      p.on('pageerror',e=>{errors.push(String(e.message));errorDetails.push({url:p.url(),phase,stack:e.stack});});
      p.on('console',e=>{if(e.type()==='error'&&/hydration|minified react error #4[12]/i.test(e.text()))errors.push(e.text())});
      p.on('request',req=>{if(req.isNavigationRequest()&&req.resourceType()==='document')routes.push(new URL(req.url()).pathname)});
      const gt='main [data-product-shop]';
      const selector=gt+' a[href^="/product/fixture-chair-"]';
      const snap=(target=null)=>p.evaluate(({selector,gt,target})=>{
        const entries=[...new Set(Array.from(document.querySelectorAll(selector),a=>a.getAttribute('href')))];
        const a=target?Array.from(document.querySelectorAll(selector)).find(e=>e.getAttribute('href')===target):null;
        return {url:location.pathname+location.search,time:performance.now(),y:scrollY,ids:entries.map(x=>Number(x.split('-').at(-1))+100),
        targetY:a?.getBoundingClientRect().top??null,busy:document.querySelector(gt)?.getAttribute('aria-busy')==='true',
        listPresent:!!document.querySelector(gt),skeleton:!!document.querySelector('main [aria-busy=\"true\"]:not([data-product-shop])')};
      },{selector,gt,target});
      const settled=async ()=>{await p.locator(selector).first().waitFor({state:'attached'});await p.waitForFunction(gt=>document.querySelector(gt)?.getAttribute('aria-busy')!=='true',gt);};
      const cycles=[];
      let drawer=null;
      const res=await p.goto(origin+spec.path,{waitUntil:'domcontentloaded'});
      assert.equal(res.status(),200);
      await settled();
      if(spec.drawer){
        const trigger=p.getByRole('button',{name:/^Фильтры/}).filter({visible:true}).first();
        await trigger.click();
        const dialog=p.getByRole('dialog',{name:'Фильтры'});
        await dialog.waitFor({state:'visible'});
        const opened=await p.evaluate(()=>({url:location.pathname+location.search,overflow:document.body.style.overflow}));
        await p.keyboard.press('Escape');
        await dialog.waitFor({state:'hidden'});
        const closed=await p.evaluate(()=>({url:location.pathname+location.search,overflow:document.body.style.overflow,focus:document.activeElement?.getAttribute('aria-label')}));
        await trigger.click();
        await dialog.waitFor({state:'visible'});
        await p.goBack({waitUntil:'commit'});
        await dialog.waitFor({state:'hidden'});
        const afterNativeBack=await p.evaluate(()=>({url:location.pathname+location.search,overflow:document.body.style.overflow,focus:document.activeElement?.getAttribute('aria-label')}));
        assert.equal(afterNativeBack.url,opened.url,'Back closes drawer on the same listing URL');
        drawer={opened,closed,afterNativeBack};
      }
      phase='listing-show-more';
      if(spec.more) for(let j=0;j<spec.more;j++) {
        const n=(await snap()).ids.length;
        await p.getByRole('button',{name:'Показать ещё',exact:true}).click();
        await p.waitForFunction(({selector,n})=>new Set(Array.from(document.querySelectorAll(selector),x=>x.getAttribute('href'))).size>n,{selector,n});
        await settled();
      }
      for(let cycle=0;cycle<(spec.cycles??1);cycle++){
        const ids=(await snap()).ids;assert.ok(ids.length>=12,'expected >=12 unique products');
        const replay=spec.forward&&cycle>0;
        const target=replay?cycles[0].target:'/product/fixture-chair-'+(ids[Math.floor(ids.length*(cycle===1&&spec.multiple ? .5 : .65))]-100);
        const link=p.locator(gt+' a[href="'+target+'"]').first();
        if(!replay)await link.evaluate(e=>{e.scrollIntoView({block:'center',behavior:'instant'});});
        await p.evaluate(()=>new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r))));
        const before=replay?cycles[0].before:await snap(target);
        if(cycle===0&&run===0&&process.env.SHOTS==='1')await p.screenshot({path:join(output,tag+'-'+spec.id+'-'+width+'-before.png')});
        phase='product';
        if(spec.forward&&cycle>0)await p.goForward({waitUntil:'commit'});else await link.click();
        await p.waitForURL('**'+target);
        await p.locator('main h1').first().waitFor({state:'visible'});
        if(spec.slow) await context.route(new RegExp('/api/v1/(products|search)([/\\?]|$)'),async r=>{await new Promise(resolve=>setTimeout(resolve,900));await r.fallback();});
        if(spec.resize)await p.setViewportSize({width:width===390?844:1024,height:width===390?390:768});
        const first=apiRequests.length;
        await p.evaluate(({selector,gt,pathname,target})=>{
          window.__a06={samples:[],start:performance.now(),popAt:null};
          addEventListener('popstate',()=>{if(window.__a06)window.__a06.popAt=performance.now();},{once:true});
          const tick=()=>{const out=window.__a06;if(!out||performance.now()-out.start>4000)return;
            if(location.pathname===pathname){
              const es=[...document.querySelectorAll(selector)];
              const found=es.find(x=>x.getAttribute('href')===target);
              const row={at:Math.round(performance.now()-(out.popAt??out.start)),y:Math.round(scrollY),count:new Set(es.map(x=>x.getAttribute('href'))).size,
                anchor:found?Math.round(found.getBoundingClientRect().top):null, skeleton:!!document.querySelector('main [aria-busy=\"true\"]:not([data-product-shop])')};
              if(out.samples.length===0||JSON.stringify({...out.samples.at(-1),at:0})!==JSON.stringify({...row,at:0}))out.samples.push(row);
            }requestAnimationFrame(tick);
          };
          requestAnimationFrame(tick);
        },{selector,gt,pathname:new URL(before.url,origin).pathname,target});
        phase='back';
        await p.goBack({waitUntil:'commit'});
        await p.waitForURL(u=>u.pathname===new URL(before.url,origin).pathname);
        await settled();
        await p.waitForTimeout(1000);
        const after=await snap(target);
        const samples=await p.evaluate(()=>window.__a06?.samples??[]);
        const hits=apiRequests.slice(first).filter(x=>/\/products$|\/products\/(?:filters|search)$/.test(x.path));
        const range=ids=> Array.from(new Set(ids.map(id=>1+Math.floor((id-100)/12))));
        const firstAnchor=samples.find(x=>x.anchor!==null&&before.targetY!==null&&Math.abs(x.anchor-before.targetY)<=10);
        cycles.push({before,after,target,fixtureIdBucketsBefore:range(before.ids),fixtureIdBucketsAfter:range(after.ids),sameIds:JSON.stringify(before.ids)===JSON.stringify(after.ids),anchorError:before.targetY===null||after.targetY===null?null:Math.abs(before.targetY-after.targetY),
          listMs:samples.find(x=>x.count>0)?.at??null,anchorMs:firstAnchor?.at??null,skel:samples.some(x=>x.skeleton),jump:samples.some(s=>s.y<5)&&before.y>100,
          samples,requests:hits,requestCounts:{products:hits.filter(x=>x.path.endsWith('/products')).length,facets:hits.filter(x=>x.path.endsWith('/filters')).length,search:hits.filter(x=>x.path.endsWith('/search')).length},bytes:hits.reduce((n,x)=>n+(x.bytes??0),0)});
        if(cycle===0&&run===0&&process.env.SHOTS==='1')await p.screenshot({path:join(output,tag+'-'+spec.id+'-'+width+'-after.png')});
      }
      const expectedBefore=spec.displayed*12;
      const regressions=process.env.ASSERT_WARM==='1' ? cycles.flatMap(v=>[
        ...(v.before.ids.length!==expectedBefore?['unexpected starting card count']:[]),
        ...(!v.sameIds?['card IDs/order differ after return']:[]),
        ...(v.after.url!==v.before.url?['URL differs after return']:[]),
        ...(v.requests.length>0?['warm return requested list data']:[]),
        ...(!spec.resize&&(v.anchorError===null||v.anchorError>10)?['anchor error >10 CSS px or missing']:[]),
        ...(errors.length?['page or hydration errors']:[]),
      ]) : [];
      rows.push({id:spec.id,name:spec.name,path:spec.path,width,height,run,engine,routes,errors,errorDetails,proxyErrors,cycles,drawer,regressions});
      if(regressions.length)console.error(spec.id,width,run,regressions,errorDetails);
      finished=true;
      console.log(JSON.stringify({id:spec.id,width,run,before:cycles.at(-1).before.ids.length,after:cycles.at(-1).after.ids.length,anchorError:cycles.at(-1).anchorError,afterY:cycles.at(-1).after.y,requestCounts:cycles.at(-1).requestCounts,errors}));
    }catch(error){rows.push({id:spec.id,name:spec.name,width,height,run,engine,error:String(error)});console.error(spec.id,width,run,String(error));}
    finally{if(process.env.TRACES==='1'&&run===0)await context.tracing.stop({path:join(output,tag+'-'+spec.id+'-'+width+'.trace.zip')});await context.unrouteAll({behavior:'wait'});await context.close();save(tag+'.json',JSON.stringify({sha:process.env.A06_SHA, browser:browser.version(),rows},null,2));}
  }
} finally {
  await browser?.close();
  try{process.kill(-server.pid,'SIGTERM')}catch{}
  api.closeAllConnections();
  await new Promise(r=>api.close(r));
}


if(rows.length===0 || rows.some(row=>row.error || row.regressions?.length))process.exitCode=1;
