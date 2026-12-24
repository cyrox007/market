const engine = process.env.ENGINE ?? 'chromium';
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
const cwd=resolve(process.env.A05_APP ?? process.env.A04_APP ?? fileURLToPath(new URL('../',import.meta.url)));
const output=resolve(process.env.A05_OUTPUT ?? join(tmpdir(),'market-a05-evidence'));
const fontDir=resolve(process.env.A05_FONTS_DIR ?? join(output,'fonts'));
const fontCss=fileURLToPath(new URL('./a05-fixture/fonts.css',import.meta.url));
mkdirSync(output,{recursive:true});
const save=(name,data)=>writeFileSync(join(output,name),data);
if(!['chromium','firefox','webkit'].includes(engine))throw Error('ENGINE: chromium|firefox|webkit');
const tag = process.argv[2] ?? 'base';
const rows = [];
const apiRequests = [];
let imageEvents = [];
const port = Number(process.env.A05_API_PORT || 18550);
const resource = (role, ix, size) => 'http://127.0.0.1:' + port + '/img/' + role + '-' + ix + '-' + size + '.jpg';
const products = Array.from({length:8},(_,i)=>({id:100+i,name:i%2?'Удлинённое название товара — обеденный стул для гостиной из массива дуба №'+i:'Тестовый товар '+i,slug:'fixture-chair-'+i,sku:'TEST-'+i, price:i%2?1234567+i:8500+i,old_price:i%2?1987654:null, stock:8,in_stock:true,stock_known:true,rating:4.5,reviews_count:0,images:[resource('product',i,'desktop')],image:resource('product',i,'desktop'),variants:[],colors:[],specifications:[]}));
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
const category={id:99, name:'Стулья', slug:'chairs', children:[],products_count:8};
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
  apiRequests.push({path, query:parsed.search, via: req.headers.origin ? 'browser' : 'SSR', at:Date.now(), method:req.method});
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
  if(path.endsWith('/products')||path.endsWith('/search')) body={data:products,meta:{current_page:1,last_page:1,per_page:24,total:8}};
  if(path.endsWith('/products/fixture-chair-0')) body={product:{...products[1],id:100,sku:'TEST-0',slug:'fixture-chair-0'}};
  if(process.env.FAIL_FACETS&&path.endsWith('/products/filters')){
    return res.writeHead(503,{'Content-Type':'application/json'}).end('{"message":"fixture filters unavailable"}');
  }
  if(path.endsWith('/products/filters')) body={filters:{price:{min:500,max:15000}, attributes:[], colors:[{id:7,slug:'oak',name:'Дуб'}],sizes:[],manufacturers:[{id:1,slug:'fixture',name:'Тест'}],dimensions:{width:{min:500,max:1500}},has_sale:true}};
  if(failFeatured&&path.endsWith('/products/featured')&&!req.headers.origin){
    return res.writeHead(503,{'Content-Type':'application/json'}).end('{}');
  }
  const late=(failFeatured&&path.endsWith('/products/featured'))||path.endsWith('/products/filters')||path.endsWith('/related')||path.endsWith('/bundle')||(productContract&&path.endsWith('/reviews'));
  const send=()=>{if(!res.destroyed)res.writeHead(200,{'Content-Type':'application/json'}).end(JSON.stringify(body))};
  return late&&delayApi?setTimeout(send,delayApi):send();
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
  } : {});
  const pages = productContract ? Object.fromEntries(kinds.map(kind=>[kind,'/product/fixture-'+kind])) : {'home':'/','catalog':'/catalog/chairs','search':'/search?q=стул','product':'/product/fixture-chair-0'};
  const sizes=(process.env.SIZES??'390x844,1440x900').split(',').map(s=>s.split('x').map(Number));
  for (const [label,path] of Object.entries(pages).filter(([page])=>!process.env.PAGES||process.env.PAGES.split(',').includes(page))) for(const [width,height] of sizes) for(let run=0;run<Number(process.env.RUNS??1);run++) {
    const ctx=await browser.newContext({viewport:{width,height},reducedMotion:'reduce',javaScriptEnabled:!process.env.NO_JS});
    if(productContract && customerPath && process.env.SESSION_COOKIE==='1') await ctx.addCookies([{ name:'laravel-session', value:'a05-synthetic-session', url:origin }]);
    if(process.env.TRACES==='1') await ctx.tracing.start({screenshots:true,snapshots:true,sources:false});
    if(engine!=='chromium') await ctx.route(/^https?:\/\/(?!127\.0\.0\.1(?::|\/))/,r=>r.abort());
    await ctx.route(/^http:\/\/127\.0\.0\.1:\d+\/(api\/v1|img)\//, async r=>{
      const from=new URL(r.request().url());
      if(Number(from.port)===port) return r.continue();
      from.port=String(port);
      const response=await r.fetch({url:from.href});
      await r.fulfill({response});
    });
    const fontHttp=[];
    await ctx.route('https://fonts.googleapis.com/**',r=>r.fulfill({ path:fontCss,contentType:'text/css' }));
    await ctx.route('https://fonts.gstatic.com/**',async r=>{
      if(mode==='blocked') return r.fulfill({status:503,headers:{'access-control-allow-origin':'*'}});
      if(mode==='slow') await new Promise(resolve=>setTimeout(resolve,Number(process.env.FONT_DELAY||700)));
      const file=new URL(r.request().url()).pathname.split('/').pop();
      if(!/^[A-Za-z0-9._-]+\.woff2$/.test(file)) throw Error('unexpected font '+file);
      await r.fulfill({ path:join(fontDir,file),contentType:'font/woff2',headers:{'access-control-allow-origin':'*','timing-allow-origin':'*'} });
    });
    const p=await ctx.newPage();
    const errors=[];
    p.on('response',r=>{if(new URL(r.url()).hostname==='fonts.gstatic.com'||new URL(r.url()).hostname==='fonts.googleapis.com')fontHttp.push({url:r.url(),status:r.status()});});
    p.on('pageerror',e=>errors.push(String(e)));
    p.on('console',m=>{if(m.type()==='error')errors.push(m.text())});
    p.on('requestfailed',r=>errors.push(r.url()+' '+r.failure()?.errorText));
    await p.addInitScript(()=>{
      window.a05={frames:[],shifts:[],lcp:null};
      const identity=n=>n instanceof Element ? [n.tagName,n.id,n.className?.baseVal??n.className,n.textContent?.trim().slice(0,55)] : null;
      const rect=r=>[r.x,r.y,r.width,r.height].map(n=>Math.round(n*100)/100);
      if(PerformanceObserver.supportedEntryTypes.includes('layout-shift'))new PerformanceObserver(l=>{for(const e of l.getEntries())window.a05.shifts.push({at:e.startTime,value:e.value,input:e.hadRecentInput,sources:e.sources.map(s=>({node:identity(s.node),from:rect(s.previousRect),to:rect(s.currentRect)}))})}).observe({type:'layout-shift',buffered:true});
      if(PerformanceObserver.supportedEntryTypes.includes('largest-contentful-paint'))new PerformanceObserver(l=>{for(const e of l.getEntries())window.a05.lcp={at:e.startTime,url:e.url,node:identity(e.element)}}).observe({type:'largest-contentful-paint',buffered:true});
      let last='';
      function frame(t){
        const groups=Object.fromEntries(['header','main','footer','h1','[data-product-shop]','[data-product-title]','[aria-busy=true]','.swiper','.cookie-banner'].map(s=>[s,[...document.querySelectorAll(s)].slice(0,6).map(n=>rect(n.getBoundingClientRect()))]));
        const hash=JSON.stringify(groups);
        if(hash!==last){window.a05.frames.push({at:t,groups});last=hash;}
        if(t<4500)requestAnimationFrame(frame);
      }
      requestAnimationFrame(frame);
    });
    if(process.env.THROTTLE&&engine==='chromium'){
      const cdp=await ctx.newCDPSession(p);
      await cdp.send('Network.enable');
      await cdp.send('Network.emulateNetworkConditions',{offline:false,latency:120,downloadThroughput:400*1024,uploadThroughput:200*1024});
    }
    if(process.env.JS_DELAY)await p.route('**/assets/*.js',async route=>{
      await new Promise(r=>setTimeout(r,Number(process.env.JS_DELAY)));
      await route.continue();
    });
    const caches=process.env.WARM ? ['cold','warm'] : ['cold'];
    for(const cache of caches){
    const fromApi=apiRequests.length;
    const fromImage=imageEvents.length;
    if(productContract){
      cartCount=0;items=[];
      await p.addInitScript(()=>localStorage.setItem('region_first_visit_modal_shown','true'));
      if(process.env.REGION_MODE==='locality')await p.addInitScript(saved=>localStorage.setItem('customer_locality',JSON.stringify(saved)),{locality:place,shippingLocation:region});
    }
    await p.goto(origin+path,{waitUntil:'domcontentloaded'});
    await p.waitForTimeout(Number(process.env.WINDOW??1400));
    if(process.env.PROMO_CLICK&&label==='home'){
      await p.getByRole('button',{name:width<550?'Слайд 2':'Следующий слайд',exact:true}).first().press('Enter',{timeout:5000});
      await p.waitForTimeout(500);
    }
    let contract=null;
    if(productContract){
      const h1=p.locator('h1').first();
      await h1.waitFor();
      const read=async()=> p.evaluate(()=>({
        h1:document.querySelector('h1')?.textContent,
        text:document.querySelector('main')?.textContent,
        broken:[...document.images].filter(el=>el.currentSrc.includes('broken-img')).map(el=>({complete:el.complete,loaded:el.naturalWidth>0})),
      }));
      let variant=null;
      if(label==='variable'){
        const option=p.getByRole('combobox',{name:'Цвет:'});
        await option.selectOption('oak');
        await p.waitForTimeout(100);
        variant={selected:await option.inputValue(),buyText:(await read()).text};
      }
      const before=await read();
      let changedRegion=null;
      if(process.env.REGION_MODE==='interactive'&&label==='regular'){
        const open=p.getByRole('button',{name:/Выберите город/}).first();
        const dialog=p.getByRole('dialog',{name:'Выберите город доставки'});
        await open.click({timeout:5000});
        const list=dialog.getByRole('button',{name:'Сахалинская область',exact:true});
        await list.click({timeout:5000});
        await dialog.getByRole('textbox',{name:'Населённый пункт'}).fill('Александровск');
        await dialog.getByRole('button',{name:/Александровск-Сахалинский/}).click({timeout:5000});
        await p.waitForFunction(()=>/1\s476\s543\s*₽/.test(document.querySelector('main')?.textContent||''));
        changedRegion=await read();
      }
      let cart=null;
      if(process.env.CART_PROBE==='1'&&label==='regular'){
        const add=p.getByRole('button',{name:'Добавить в корзину',exact:true}).first();
        const req=p.waitForResponse(r=>r.request().method()==='POST'&&new URL(r.url()).pathname.endsWith('/cart'));
        await add.click({timeout:5000});
        const resp=await req;
        await p.waitForTimeout(200);
        await p.getByRole('link',{name:'Корзина, 1',exact:true}).or(p.getByRole('button',{name:'Корзина, 1',exact:true})).first().waitFor({state:'attached',timeout:5000});
        cart={http:resp.status(), count:cartCount, exposedCounter:'Корзина, 1', requestBody:resp.request().postDataJSON()};
        if(process.env.QUANTITY_PROBE==='1'){
          const increment=p.getByRole('button',{name:'Увеличить количество',exact:true}).first();
          const update=p.waitForResponse(r=>r.request().method()==='PUT'&&new URL(r.url()).pathname.endsWith('/cart/1'));
          await increment.click({timeout:5000});
          const changed=await update;
          await p.getByRole('link',{name:'Корзина, 2',exact:true}).or(p.getByRole('button',{name:'Корзина, 2',exact:true})).first().waitFor({state:'attached',timeout:5000});
          cart.update={status:changed.status(),requestBody:changed.request().postDataJSON(),count:cartCount,exposedCounter:'Корзина, 2'};
          const rect=async locator=>await locator.first().boundingBox();
          const dec=await rect(p.getByRole('button',{name:'Уменьшить количество',exact:true}));
          const inc=await rect(increment);
          const link=await rect(p.getByRole('link',{name:'Перейти в корзину',exact:true}));
          const click=await rect(p.getByRole('button',{name:'Купить в 1 клик',exact:true}));
          const intersects=(a,b)=>a.x<b.x+b.width && b.x<a.x+a.width && a.y<b.y+b.height && b.y<a.y+a.height;
          const controls=[dec,inc,link,click];
          const overlap=controls.some((a,i)=>controls.slice(i+1).some(b=>intersects(a,b)));
          cart.layout={dec,inc,link,click,viewportWidth:width,overlap,overflows:link.x+link.width>width, outsideBuyBlock:Math.max(0, link.x+link.width-click.x-click.width)};
          if(process.env.QUANTITY_OBSERVE_ONLY!=='1' && (changed.status()!==200 || cartCount!==2 || overlap || cart.layout.outsideBuyBlock>.5 || cart.layout.overflows)) {
            throw Error('Cart control outside layout: '+JSON.stringify(cart));
          }
        }
      }
      const sessionUi=await p.evaluate(()=>({
        signedIn:[...document.querySelectorAll('button,[role=button],a')].filter(el=> el.getAttribute('aria-label')==='Кабинет' && el.getBoundingClientRect().width>0).length,
        signIn:[...document.querySelectorAll('button,[role=button],a')].filter(el=> el.getAttribute('aria-label')==='Войти' && el.getBoundingClientRect().width>0).length,
        mobileProfile:[...document.querySelectorAll('a')].filter(el=>el.textContent.includes('Профиль') && el.getBoundingClientRect().width>0).map(el=>el.getAttribute('href')),
      }));
      contract={before,variant,cart,changedRegion,sessionUi,locale:process.env.REGION_MODE||'default',authProbe:customerPath};
    }
    const beforeFonts=await p.evaluate(()=>document.fonts.status);
    await p.evaluate(()=>document.fonts.ready.then(()=>undefined));
    await p.evaluate(()=>new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r))));
    const fontUsage=await p.evaluate(()=>{
      const sample=[...document.querySelectorAll('h1,h2,h3,[data-product-title],s,button')].filter(el=>{
        const r=el.getBoundingClientRect();
        return /[а-яё₽]/i.test(el.textContent) && r.width>1 && r.height>1 && r.right>0&&r.left<innerWidth && getComputedStyle(el).visibility==='visible';
      });
      const groups=Object.fromEntries(['headings','names','old','controls'].map(k=>[k,[]]));
      const seen=new Set();
      for(const el of sample){
        const c=getComputedStyle(el);
        const key=el.matches('button')?'controls':el.matches('s')?'old':el.matches('[data-product-title]')?'names':'headings';
        const id=[key,c.fontFamily,c.fontWeight,key==='names'&&el.textContent.length>25].join('|');
        if(seen.has(id)||groups[key].length>=6)continue;
        seen.add(id);
        const i=Object.values(groups).flat().length;
        el.dataset.a05FontSample=String(i);
        groups[key].push({i,name:el.tagName,text:el.textContent.trim().slice(0,125),font:c.fontFamily,weight:c.fontWeight, ready:document.fonts.check(c.fontWeight+' 20px '+c.fontFamily.split(',')[0],el.textContent),clipping:el.scrollWidth>el.clientWidth+1&&['hidden','clip'].includes(c.overflowX),intentionalEllipsis:c.textOverflow==='ellipsis'});
      }
      return {groups, status:document.fonts.status};
    });
    if(engine==='chromium'){
      const cdp=await ctx.newCDPSession(p);
      await cdp.send('DOM.enable');
      await cdp.send('CSS.enable');
      const {root}=await cdp.send('DOM.getDocument');
      const all=Object.values(fontUsage.groups).flat();
      await Promise.all(all.map(async entry=>{
        const {nodeId}=await cdp.send('DOM.querySelector',{nodeId:root.nodeId,selector:'[data-a05-font-sample="'+entry.i+'"]'});
        if(nodeId)entry.platformFonts=(await cdp.send('CSS.getPlatformFontsForNode',{nodeId})).fonts;
      }));
      await cdp.detach();
    }
    const data=await p.evaluate(()=>{
      const a=window.a05??{frames:[],shifts:[],lcp:null};
      let max=0,score=0,first=0,last=0;
      for(const s of a.shifts.filter(s=>!s.input)){
        if(s.at-last>1000||s.at-first>5000){score=0;first=s.at;}
        score+=s.value;last=s.at;max=Math.max(max,score);
      }
      return {...a,cls:PerformanceObserver.supportedEntryTypes.includes('layout-shift')&&window.a05 ? max : null,
        fonts:[...document.fonts].filter(f=>f.status==='loaded').map(f=>[f.family,f.weight]),
        bodyWidth:document.documentElement.clientWidth,
        rightOverflows:[...document.querySelectorAll('body *')].flatMap(e=>{
          const rect=e.getBoundingClientRect();
          if(rect.right<=document.documentElement.clientWidth+0.5||!rect.height)return [];
          const clips=[...function*(n){while(n){yield n;n=n.parentElement}}(e.parentElement)].some(n=>['auto','hidden','clip','scroll'].includes(getComputedStyle(n).overflowX)&&n!==document.body);
          return clips?[]:[[e.tagName,e.className?.baseVal??e.className,rect.right]];
        }).slice(0,20),
        present:{main:!!document.querySelector('main'),grid:!!document.querySelector('[data-product-shop]'),hero:!!document.querySelector('img[src*="/img/hero-0-"]'),h1:document.querySelector('h1')?.textContent,
          carousel:document.querySelector('.category-carousel .swiper-slide')?.getBoundingClientRect()?.toJSON(),
          logo:document.querySelector('header img')?.getBoundingClientRect()?.toJSON(),
          firstProductLink:document.querySelector('[data-product-shop] a')?.getAttribute('href'),
          activeHero:document.querySelector('.swiper-slide-active img[src*="/img/hero-"]')?.getAttribute('src')},
        scrollWidth:document.documentElement.scrollWidth,
        fcp:performance.getEntriesByName('first-contentful-paint')[0]?.startTime??null,
        resources:performance.getEntriesByType('resource').map(e=>[e.name,e.initiatorType,e.transferSize,e.encodedBodySize,e.startTime,e.responseEnd])};
    });
    if(process.env.SHOTS&&run===0)await p.screenshot({path:join(output,tag+'-'+label+'-'+width+(cache==='warm'?'-warm':'')+'.png')});
    rows.push({label,width,height,run,cache,engine, mode, contract, beforeFonts, fontHttp:[...fontHttp],fontUsage, errors:[...errors],...data,apiRequests:apiRequests.slice(fromApi),imageEvents:imageEvents.slice(fromImage)});
    if (mode!=='blocked' && !process.env.NO_JS && (fontUsage.status!=='loaded' || !fontHttp.some(r=>r.status===200 && r.url.endsWith('.woff2')))) {
      save(tag+'.partial.json',JSON.stringify(rows,null,2));
      throw Error('Font transfer/readiness not established: '+label+' '+width);
    }
    console.log(label,width,run,data.cls?.toFixed(5),data.lcp?.at,errors.filter(e=>!e.includes('Failed to load resource')));
    }
    if(process.env.TRACES==='1') await ctx.tracing.stop({path:join(output,tag+'-'+label+'-'+width+'.trace.zip')});
    await ctx.close();
    save(tag+'.partial.json',JSON.stringify(rows,null,2));
  }
    save(tag+'.json',JSON.stringify(rows,null,2));
} finally {
  await browser?.close();
  process.kill(-server.pid,'SIGTERM');
  api.closeAllConnections();
  await new Promise(r=>api.close(r));
}
