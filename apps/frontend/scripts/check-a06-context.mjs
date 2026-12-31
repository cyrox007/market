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
const products = Array.from({length:60},(_,i)=>({id:100+i,on_sale:i%2===1, name:i%2?'Удлинённое название товара — обеденный стул для гостиной из массива дуба №'+i:'Тестовый товар '+i,slug:'fixture-chair-'+i,sku:'TEST-'+i, price:i%2?1234567+i:8500+i,old_price:i%2?1987654:null, stock:8,in_stock:true,stock_known:true,rating:4.5,reviews_count:process.env.OZON_SELECTION_CONTRACT==='1'&&i===1?3:0,images:[resource('product',i,'desktop')],image:resource('product',i,'desktop'),variants:[],colors:[],specifications:[]}));
const galleryContract=process.env.PRODUCT_GALLERY_CONTRACT==='1';
const galleryBaseline=process.env.PRODUCT_GALLERY_BASELINE==='1';
const descriptionContract=process.env.DESCRIPTION_CONTRACT==='1';
const ozonContract=process.env.OZON_SELECTION_CONTRACT==='1';
const unifiedNativeReviewContract=process.env.UNIFIED_NATIVE_REVIEW_CONTRACT==='1';
const nativeReviewContract=process.env.NATIVE_REVIEW_CONTRACT==='1'||unifiedNativeReviewContract;
const productContract=galleryContract||descriptionContract||ozonContract||nativeReviewContract||process.env.PRODUCT_CONTRACT==='1';
const customer={id:73,name:'Тестовый покупатель',email:'synthetic@example.test'};
const customerB={id:74,name:'Второй покупатель',email:'buyer-b@example.test'};
const currentBuyer=()=>buyer===2 ? customerB : buyer ? customer : null;
const region={id:47,slug:'test-long-city',type:'city',name:'Александровск-Сахалинский — тестовый населённый пункт'};
const place={externalId:'1234567890123',name:region.name,label:'Сахалинская область, '+region.name,source:'gar'};
const kinds=['regular','variable','bundle'];
const customerPath=(process.env.AUTH_MODE||'restored')==='restored';
let cartCount=0, items=[], buyer=false, listFailure=0;
let moderationReviewScenario=false, textWithdrawn=false, ratingWithdrawn=false;
let nativeWithdrawn=false, nativeFailOnce=false, nativeLatestCount=1;
const nativeSummary=count=>({rating:count?3:null,count,published_count:count,source_count:0,period_start:null,period_end:null});
const applyContext=(v,params,offer)=> {
  const local=params.get('directory_external_id')===place.externalId||params.get('region_id')==='47';
  if(buyer===1&&offer==='42') return {...v,price:420000+v.id,old_price:null,stock:5};
  const prefix=buyer===2?'Цена второго покупателя':buyer?'Личная цена':local?'Цена в городе':'Общая цена';
  return {...v,name:prefix+' / '+v.name,price:(buyer===2?415000:buyer?325000:local?270000:180000)+v.id,old_price:null,stock:local?2:8};
};
const variants=[['pine','Сосна',8500],['oak','Дуб',9800]].map(([key,name,price],i)=>({
 id:900+i,sku:'TEST-0'+i,price,old_price:11990,stock:8,in_stock:true,stock_known:true,specifications:[],
 variation_attributes:[{attribute_slug:'variant',value_slug:key,value_name:name}],
 images:[0,1].map(n=>resource('variant-'+key,n,'desktop')),
}));
const category={id:99, name:'Стулья', slug:'chairs', children:[],products_count:products.length,
  ...(descriptionContract?{description:'&lt;p&gt;Описание категории.&lt;/p&gt;&lt;p&gt;Вторая строка.&lt;/p&gt;',description_text:'Описание категории.\nВторая строка.'}:{})};
const delayApi=Number(process.env.API_DELAY??0);
const failFeatured=process.env.FEATURED_PARTIAL==='1';
const delayImage=Number(process.env.IMAGE_DELAY??0);
let amount = 5, lowerAmount = 5, broken = {};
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
  res.setHeader('Access-Control-Expose-Headers','Retry-After');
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
    return galleryContract&&path.includes('/gallery-4-')?setTimeout(send,1600):delayImage?setTimeout(send,delayImage):send();
  }
  const hit={path, query:parsed.search, via: req.headers.origin ? 'browser' : 'SSR', at:Date.now(), method:req.method}; apiRequests.push(hit);
  hit.offer=req.headers['x-private-price-context']??null;
  let body={data:[]};
  hit.buyer=buyer; hit.destination=parsed.searchParams.get('directory_external_id');
  if(path.endsWith('/auth/login')&&req.method==='POST') {
    let chunks='';req.on('data',x=>chunks+=x);req.on('end',()=>{
      const login=JSON.parse(chunks);buyer=login.email==='buyer-b@example.test'?2:1;
      res.writeHead(200,{'Content-Type':'application/json'}).end(JSON.stringify({user:currentBuyer()}));
    });return;
  }
  if(path.endsWith('/auth/logout')&&req.method==='POST') { buyer=false; return res.writeHead(200,{'Content-Type':'application/json'}).end('{}'); }
  if(path.endsWith('/auth/settings'))body={data:{login_enabled:true,registration_enabled:true}};

  const categoryData=n=>({items,subtotal:n*1234567,item_count:n,is_empty:!n});
  if(path.endsWith('/cart')&&req.method==='POST') {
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
  if(path.endsWith('/storefront/bootstrap')) body={user:currentBuyer(),counters:{cart:cartCount,wishlist:0,compare:0},cart:categoryData(cartCount),wishlist:{data:[]},compare:{products:[],count:0}};
  if(path.endsWith('/counters'))body={cart:cartCount,wishlist:0,compare:0};
  if(path.endsWith('/cart'))body=categoryData(cartCount);
  if(path.endsWith('/wishlist'))body={data:[]};
  if(path.endsWith('/compare'))body={products:[],count:0};
  if(path.endsWith('/stores/cities'))body={cities:[]};
  if(path.endsWith('/auth/me'))body={user:currentBuyer()};
  if(path.endsWith('/localities/regions'))body={data:[{externalId:'test-region-47',name:'Сахалинская область',label:'Сахалинская область'}]};
  if(path.endsWith('/address-directory/localities'))body={data:[place]};
  if(path.endsWith('/localities/'+place.externalId))body={data:place,shippingLocation:region};
  if(path.endsWith('/shipping/quote'))body={available:true,selected:{delivery:{days_min:2,days_max:3}},options:[],pickup:[{warehouse_id:47,name:'Тестовый ПВЗ',address:'Тестовая ул., 17',ready:{days_min:1,days_max:1,label:'Завтра'}}]};
  if(path.endsWith('/shipping/pickup-options'))body={pickup:[{warehouse_id:47,store_id:47,name:'Тестовый ПВЗ',address:'Тестовая ул., 17',ready:{days_min:1,days_max:1,label:'Завтра'}}]};
  if(productContract && path.includes('/products/fixture-')) {
    const kind=path.split('/').at(-1).replace(/^fixture-/,'');
    const moderationKind=ozonContract&&kind==='moderation';
    const nativeKind=nativeReviewContract&&['native-moderation','native-moderation-race'].includes(kind);
    if(kinds.includes(kind)||moderationKind||nativeKind){
      const local=parsed.searchParams.has('directory_external_id')||parsed.searchParams.get('region_id')==='47';
      const n=moderationKind||nativeKind?0:kinds.indexOf(kind);
      const price=local?1476543:1234567;
      body={product:{...products[1],id:100+n,slug:'fixture-'+kind,sku:'TEST-'+n,
        name:(kind==='regular'||moderationKind||nativeKind)?'Обычный товар с длинным названием — стул из массива дуба':kind==='bundle'?'Продаваемый комплект — стол и стулья':'Вариативный товар — стол из массива',
        price,stock:local?3:8,stock_scope:local?'destination':'global',old_price:1987654,reviews_count:nativeKind?(nativeWithdrawn?1:2):ozonContract?(kind==='regular'||moderationKind?1:0):1,
        ...(nativeKind?{selected_reviews_count:0,rating:3,...(unifiedNativeReviewContract?{review_summary:nativeSummary(nativeWithdrawn?1:2)}:{})}:{}),
        ...(ozonContract?{selected_reviews_count:moderationKind?24:kind==='regular'?21:0,...(kind==='regular'||moderationKind?{rating:3}:{})}:{}),
        ...(descriptionContract?{description:'<p>Описание <strong>товара</strong>.</p><p>Вторая строка.</p>'}:{}),
        ...(kind==='regular'?{images:galleryContract?Array.from({length:8},(_,i)=>resource(i===6?'broken-img':'gallery',i,'desktop')):[resource('broken-img',0,'desktop'),products[1].image]}:{}),
        ...(kind==='variable'?{is_variable:true,variants:variants.map(v=>({...v,...(ozonContract?{selected_reviews_count:v.id===900?1:2}:{}),price:v.price+(local?1000:0),stock:local?3:8})),variation_attributes:[{attribute_slug:'variant',attribute_name:'Цвет',type:'string',values:[{slug:'pine',name:'Сосна'},{slug:'oak',name:'Дуб'}]}]}:{}),
        ...(kind==='bundle'?{is_sellable_bundle:true,is_bundle_configured:true,sellable_bundle_components:[{id:3001,product_id:100,sku:'CHAIR',name:'Состав: тестовый стул',quantity:2,unit_price:2000,total:4000}]}:{}),
      }};
    }
  }
  if(ozonContract && path.endsWith('/ozon-selected-reviews')){
    const id=Number(path.split('/').at(-2));
    const ratingOnly=parsed.searchParams.get('kind')==='rating_only';
    const page=Number(parsed.searchParams.get('page')||1);
    if(moderationReviewScenario && id===100){
      if(!ratingOnly && page===2)textWithdrawn=true;
      if(ratingOnly)ratingWithdrawn=true;
      const textCount=textWithdrawn?20:21, ratingCount=ratingWithdrawn?2:3;
      const amount=ratingOnly?ratingCount:textCount;
      const values=Math.max(0,Math.min(20,amount-(page-1)*20));
      body={total:textCount+ratingCount,text_count:textCount,rating_only_count:ratingCount,last_page:Math.max(1,Math.ceil(amount/20)),
        data:Array.from({length:values},(_,i)=>({id:id*100+i+(page-1)*20,rating:5,source_published_at:'2026-12-01T05:33:04Z',
          comment:ratingOnly?'':'Модерируемый отзыв '+(i+1)}))};
    }else{
      const total=id===100?21:id===900?1:id===901?2:0;
      const textCount=id===100?7:id===900?1:0;
      const amount=ratingOnly?total-textCount:textCount;
      body={total,text_count:textCount,rating_only_count:total-textCount,last_page:1,
        data:Array.from({length:amount},(_,i)=>({id:id*100+i,rating:5,source_published_at:'2026-12-01T05:33:04Z',
          comment:ratingOnly?'':'Синтетический отзыв '+id+' / '+(i+1)}))};
    }
  }
  if(productContract && /\/products\/10[0-2]\/reviews$/.test(path))body={data:[{id:1,name:'Тестовый автор',rating:ozonContract?3:5,comment:'Поздний тестовый отзыв',created_at:'2026-01-01T10:00:00Z',is_approved:true}]};
  if(nativeReviewContract && path.endsWith('/ozon-selected-reviews'))body={total:0,text_count:0,rating_only_count:0,last_page:1,data:[]};
  if(nativeReviewContract && path.endsWith('/products/100/reviews')){
    const storefront=parsed.searchParams.get('view')==='storefront';
    if(nativeWithdrawn&&nativeFailOnce&&(!unifiedNativeReviewContract||storefront)){
      nativeFailOnce=false;
      return setTimeout(()=>res.writeHead(503,{'Content-Type':'application/json'}).end('{}'),400);
    }
    const retained={id:1,name:'Тестовый автор',rating:3,comment:'Сохранившийся собственный отзыв',created_at:'2026-01-01T10:00:00Z'};
    const removed={...retained,id:2,comment:'Снятый SSR отзыв'};
    const replacement={...retained,id:3,comment:'Новый собственный отзыв'};
    // The native revalidation may see one review, while the later full storefront list sees the next moderation event.
    const count=nativeWithdrawn?(unifiedNativeReviewContract&&!storefront?1:nativeLatestCount):2;
    body={data:nativeWithdrawn?(count===0?[]:count===2?[replacement,retained]:[retained]):[removed,retained],
      ...(unifiedNativeReviewContract&&storefront?{review_summary:nativeSummary(count),published_count:count}:{})};
  }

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
    if(listFailure) { const status=listFailure;return res.writeHead(status,{'Content-Type':'application/json','Retry-After':'1'}).end('{"error":"fixture response"}'); }
    body={data:list.slice((p-1)*per,p*per).map(v=>applyContext(v,parsed.searchParams,hit.offer)),meta:{current_page:p,last_page:Math.ceil(list.length/per),per_page:per,total:list.length}};
  }
  if(/\/products\/fixture-chair-\d+$/.test(path)) {
    const i=Number(path.split('-').at(-1));
    const p=products[i];
    body={product:p?{...applyContext(p,parsed.searchParams,hit.offer),
      ...(p.slug==='fixture-chair-0'?{is_variable:true,variants,variation_attributes:[{attribute_slug:'variant',attribute_name:'Цвет',type:'string',values:[
        {slug:'pine',name:'Сосна'},{slug:'oak',name:'Дуб'}]}]}:{})}:null};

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

  const probes=(process.env.SCENARIOS??'11,12,12b,13,14,18').split(',');
  for (const id of probes) {
    buyer=false;
    cartCount=0;
    items=[];
    listFailure=0;
    const galleryWidth=(galleryContract||ozonContract||nativeReviewContract)?Number(id):1440;
    const c=await browser.newContext({viewport:{width:galleryWidth,height:900},reducedMotion:'reduce',...(galleryContract&&galleryWidth<768?{hasTouch:true,isMobile:true}: {})});
    await c.route(/^https?:\/\/(?!127\.0\.0\.1(?::|\/))/,r=>r.abort());
    await c.route(/^http:\/\/(?:127\.0\.0\.1|localhost):\d+\/api\/v1(?:\/|$)/,async r=>{
      const u=new URL(r.request().url());
      if(u.hostname==='127.0.0.1'&&Number(u.port)===port)return r.continue();
      await r.fulfill({response:await r.fetch({url:'http://127.0.0.1:'+port+u.pathname+u.search})});
    });
    await c.addInitScript(()=>{localStorage.setItem('region_first_visit_modal_shown','true');localStorage.setItem('cookie_consent_v1','accepted');});
    const p=await c.newPage(); p.setDefaultTimeout(7500);
    const errors=[];const changes=[];const start=apiRequests.length;
    p.on('pageerror',e=>errors.push(e.message));
    if(process.env.TRACES==='1')await c.tracing.start({screenshots:true,snapshots:true});
    const shop='main [data-product-shop]';
    const findPrice=async n=>p.waitForFunction(({shop,n})=>[...document.querySelectorAll(shop+' *')].some(e=>e.childElementCount===0&&new RegExp('^(?:от)?'+n+'(?:₽|р\\.)$','i').test(e.textContent.replace(/\s/g,''))),{shop,n});
    const allText=()=>p.locator(shop).innerText();
    const card=async index=>{
      const to='/product/fixture-chair-'+index;
      await p.locator(shop+' a[href="'+to+'"]').first().click();
      await p.waitForURL('**'+to);
      await p.locator('main h1').first().waitFor();
    };
    const back=async()=>{ await p.goBack({waitUntil:'commit'}); await p.waitForURL('**/catalog/chairs'); };
    const login=async()=>{
      if(galleryWidth<550){
        await p.getByRole('navigation',{name:'Нижнее меню'}).getByRole('button',{name:'Профиль',exact:true}).click();
      }else{
        await p.getByRole('button',{name:'Войти',exact:true}).filter({visible:true}).first().click();
        await p.getByRole('dialog',{name:'Меню профиля'}).getByRole('button',{name:'Войти',exact:true}).click();
      }
      const dlg=p.getByRole('dialog',{name:'Авторизация / Регистрация'});
      await dlg.getByRole('textbox',{name:'Email'}).fill('synthetic@example.test');
      await dlg.getByLabel('Пароль',{exact:true}).fill('fixture-not-a-real-password');
      await dlg.getByRole('button',{name:'Войти',exact:true}).click();
      if(galleryWidth<550){
        await p.waitForFunction(()=>document.querySelector('nav[aria-label="Нижнее меню"] button[aria-label="Профиль"]')?.getAttribute('aria-expanded')==='false');
      }else await p.getByRole('button',{name:'Кабинет',exact:true}).filter({visible:true}).first().waitFor();
    };
    try{
      if(galleryContract){
        const response=await p.goto(origin+'/product/fixture-regular',{waitUntil:'domcontentloaded'});
        assert.equal(response.status(),200);
        await p.waitForFunction(()=>performance.getEntriesByName('storefront-route-ready').length>0);
        const next=p.getByRole('button',{name:'Следующее фото',exact:true}).filter({visible:true});
        const prev=p.getByRole('button',{name:'Предыдущее фото',exact:true}).filter({visible:true});
        const gallery=galleryWidth>=768?p.getByRole('button',{name:'Открыть фото 1 на весь экран'}).filter({visible:true}):p.getByTestId('gallery-strip');
        await gallery.waitFor();
        await gallery.scrollIntoViewIfNeeded();
        await p.waitForFunction(()=>[...document.querySelectorAll('button[aria-label="Открыть фото 1 на весь экран"] img')].some(img=>img.getClientRects().length&&img.complete&&img.naturalWidth>0));
        if(process.env.SHOTS==='1')await p.screenshot({path:join(output,tag+'-'+id+'-initial.png')});
        if(galleryBaseline){
          assert.equal(await next.count(),0);
          const animation=await gallery.locator('img').first().evaluate(img=>getComputedStyle(img).animationName);
          changes.push({width:galleryWidth,baseline:true,arrows:false,animation});
        }else{
        await next.waitFor();
        const active=async n=>{
          if(galleryWidth>=768) await p.getByRole('button',{name:'Фото '+n+' из 8',exact:true}).filter({visible:true}).waitFor();
          await p.waitForFunction(({n,desktop})=>desktop
            ? document.querySelector('[aria-label="Фото '+n+' из 8"]')?.getAttribute('aria-current')==='true'
            : document.querySelector('[data-testid="gallery-dots"]')?.children[n-1]?.getAttribute('data-active')==='true'
          ,{n,desktop:galleryWidth>=768});
        };
        await active(1);
        if(galleryWidth>=768){
          const strip=p.getByTestId('gallery-thumbnails');
          await strip.scrollIntoViewIfNeeded();
          const before=await p.evaluate(()=>scrollY);
          await strip.hover();
          await p.mouse.wheel(0,100);
          await p.getByRole('button',{name:'Фото 5 из 8',exact:true}).waitFor();
          assert.equal(await p.evaluate(()=>scrollY),before);
          await p.mouse.wheel(0,-100);
          await p.getByRole('button',{name:'Фото 1 из 8',exact:true}).waitFor();
        }
        await next.click();await active(2);
        await next.press('ArrowRight');await active(3);
        await prev.click();await active(2);
        // Go directly to a distant end and immediately return; a broken/late
        // image must never change the selection after the user moves on.
        await prev.click();await active(1);
        await prev.click();await active(8);
        await prev.click();await active(7);
        if(galleryWidth>=768) await p.getByText('Фото не загрузилось',{exact:true}).waitFor();
        await next.click();await active(8);
        await next.click();await active(1);
        if(galleryWidth>=768){
          const fifth=p.getByRole('button',{name:'Фото 5 из 8',exact:true});
          // Scroll the thumbnail window without selecting the main image.
          await p.getByTestId('gallery-thumbnails').hover();
          await p.mouse.wheel(0,100);
          await fifth.click();await active(5);
          await next.click();await active(6);
          await p.waitForFunction(()=>document.querySelector('[aria-label="Открыть фото 6 на весь экран"] img')?.complete);
          await p.waitForTimeout(1700);
          await active(6);
          const image=p.getByRole('button',{name:'Открыть фото 6 на весь экран'}).filter({visible:true}).locator('img');
          assert.match(await image.getAttribute('src'),/gallery-5-desktop/);
          assert.equal(await image.evaluate(img=>img.naturalWidth>0),true);
        }
        if(galleryWidth<768&&engine==='chromium'){
          const strip=p.getByTestId('gallery-strip');
          const box=await strip.boundingBox();
          const cdp=await c.newCDPSession(p);
          const x=box.x+box.width*.75,y=box.y+box.height*.5;
          await cdp.send('Input.dispatchTouchEvent',{type:'touchStart',touchPoints:[{x,y}]});
          for(let i=1;i<=8;i++) {
            await cdp.send('Input.dispatchTouchEvent',{type:'touchMove',touchPoints:[{x:x-box.width*.65*i/8,y}]});
            await p.waitForTimeout(60);
          }
          await cdp.send('Input.dispatchTouchEvent',{type:'touchEnd',touchPoints:[]});
          await active(2);
          await cdp.detach();
        }
        assert.equal(await p.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),true);
        changes.push({width:galleryWidth,arrows:true,keyboard:true,wrap:true,images:imageEvents.filter(e=>e.path.includes('/gallery-')||e.path.includes('/broken-img-')).map(e=>e.path)});
        }
      }else if(unifiedNativeReviewContract){
        nativeWithdrawn=false;nativeFailOnce=false;nativeLatestCount=1;
        try {
          const liveList=()=>p.getByRole('region',{name:'Список отзывов'}).filter({visible:true});
          const reads=(offset,storefront)=>apiRequests.slice(offset).filter(r=>r.path.endsWith('/products/100/reviews')&&r.via==='browser'&&(new URLSearchParams(r.query).get('view')==='storefront')===storefront);
          const assertSummary=async count=>{
            await p.getByRole('tab',{name:count?`Отзывы (${count})`:'Отзывы',exact:true}).waitFor();
            const rating=p.getByRole('region',{name:'Оценка товара'}).filter({visible:true});
            if(count){
              const caption=count===1?'1 оценка':'2 оценки';
              await p.getByRole('button',{name:new RegExp(`3,0\\s*${caption}`)}).filter({visible:true}).waitFor();
              assert.match(await rating.innerText(),new RegExp(caption));
            }else{
              await p.getByRole('button',{name:'Нет отзывов',exact:true}).filter({visible:true}).waitFor();
              assert.equal(await rating.count(),0);
            }
          };
          const openInitial=async (slug,offset)=>{
            const response=await p.goto(origin+'/product/'+slug,{waitUntil:'domcontentloaded'});
            assert.equal(response.status(),200);
            const initialHtml=await response.text();
            assert.match(initialHtml,/Снятый SSR отзыв/);
            assert.match(initialHtml,/Сохранившийся собственный отзыв/);
            assert.match(initialHtml,/review_summary/);
            await p.waitForFunction(()=>performance.getEntriesByName('storefront-route-ready').length>0);
            assert.equal(reads(offset,false).length,0,'valid native SSR seed must not duplicate request on hydration');
            assert.equal(reads(offset,true).length,0,'storefront list is lazy until review tab');
            await p.getByRole('tab',{name:'Отзывы (2)',exact:true}).filter({visible:true}).click();
            await liveList().getByText('Снятый SSR отзыв',{exact:true}).filter({visible:true}).waitFor();
            await liveList().getByText('Сохранившийся собственный отзыв',{exact:true}).filter({visible:true}).waitFor();
            assert.equal(await liveList().locator('article').count(),2);
            assert.equal(reads(offset,true).length,1,'must use unified storefront endpoint');
            await assertSummary(2);
          };
          await openInitial('fixture-native-moderation',start);
          if(process.env.SHOTS==='1')await p.locator('#product-details').screenshot({path:join(output,tag+'-'+id+'-before.png')});
          nativeWithdrawn=true;nativeFailOnce=true;
          await login();
          await p.getByRole('tab',{name:'Отзывы (1)',exact:true}).filter({visible:true}).click();
          await liveList().getByText('Не удалось загрузить отзывы',{exact:true}).waitFor();
          assert.equal(await liveList().getByText('Снятый SSR отзыв',{exact:true}).count(),0);
          assert.equal(await liveList().locator('article').count(),0);
          assert.equal(reads(start,true).length,2);
          await assertSummary(1);
          await liveList().getByRole('button',{name:'Повторить',exact:true}).click();
          await liveList().getByText('Сохранившийся собственный отзыв',{exact:true}).waitFor();
          assert.equal(await liveList().getByText('Снятый SSR отзыв',{exact:true}).count(),0);
          assert.equal(await liveList().locator('article').count(),1);
          assert.equal(reads(start,true).length,3);
          await assertSummary(1);
          await p.getByRole('tab',{name:'Описание'}).click();
          await p.getByRole('tab',{name:'Отзывы (1)',exact:true}).click();
          await liveList().getByText('Сохранившийся собственный отзыв',{exact:true}).waitFor();
          assert.equal(reads(start,true).length,3,'tab revisit must not loop requests');
          if(process.env.SHOTS==='1')await p.locator('#product-details').screenshot({path:join(output,tag+'-'+id+'-after.png')});
          changes.push({width:galleryWidth,unified:true,ssrNative:2,hydrationNativeRequests:0,totalNativeRequests:reads(start,false).length,initialStorefrontRequests:1,withdrawnAbsentOnError:true,newNative:1,storefrontRequests:3,retryRestored:true,headerTabListConsistent:true});

          buyer=false;nativeWithdrawn=false;nativeFailOnce=false;
          const raceOffset=apiRequests.length;
          await openInitial('fixture-native-moderation-race',raceOffset);
          nativeLatestCount=galleryWidth<550?0:2;nativeWithdrawn=true;
          await login();
          // Auth refresh resets the active panel; open the fresh core summary before the newer unified response.
          await p.getByRole('tab',{name:'Отзывы (1)',exact:true}).filter({visible:true}).click();
          if(nativeLatestCount===0){
            await liveList().getByText('Опубликованных отзывов с текстом пока нет.',{exact:true}).waitFor();
            assert.equal(await liveList().locator('article').count(),0);
          }else{
            await liveList().getByText('Новый собственный отзыв',{exact:true}).waitFor();
            assert.equal(await liveList().locator('article').count(),2);
          }
          await assertSummary(nativeLatestCount);
          assert.equal(await liveList().getByText('Снятый SSR отзыв',{exact:true}).count(),0);
          assert.equal(reads(raceOffset,true).length,2,'one initial and one authoritative newer storefront read');
          if(process.env.SHOTS==='1')await p.locator('#product-details').screenshot({path:join(output,tag+'-'+id+'-concurrent.png')});
          changes.push({width:galleryWidth,unified:true,summaryNative:1,latestNative:nativeLatestCount,headerTabListConsistent:true,storefrontRequests:2});
        } finally {nativeWithdrawn=false;nativeFailOnce=false;nativeLatestCount=1;}
      }else if(nativeReviewContract){
        nativeWithdrawn=false;nativeFailOnce=false;nativeLatestCount=1;
        try{
          const response=await p.goto(origin+'/product/fixture-native-moderation',{waitUntil:'domcontentloaded'});
          assert.equal(response.status(),200);
          const initialHtml=await response.text();
          assert.match(initialHtml,/Снятый SSR отзыв/);
          assert.match(initialHtml,/Сохранившийся собственный отзыв/);
          await p.waitForFunction(()=>performance.getEntriesByName('storefront-route-ready').length>0);
          await p.getByRole('tab',{name:'Отзывы (2)'}).click();
          const section=p.getByRole('region',{name:'Список отзывов'});
          await section.getByText('Снятый SSR отзыв',{exact:true}).waitFor();
          await section.getByText('Сохранившийся собственный отзыв',{exact:true}).waitFor();
          const ownReads=()=>apiRequests.slice(start).filter(r=>r.path.endsWith('/products/100/reviews')&&r.via==='browser');
          assert.equal(ownReads().length,0,'valid SSR seed must not duplicate native request on hydration');
          if(process.env.SHOTS==='1')await p.locator('#product-details').screenshot({path:join(output,tag+'-'+id+'-before.png')});
          // Real login changes the buyer context and refreshes the product
          // while the same document/SSR seed stays alive, without dev hooks.
          nativeWithdrawn=true;nativeFailOnce=true;
          await login();
          const updatedTab=p.getByRole('tab',{name:'Отзывы (1)'});
          await updatedTab.waitFor();
          await updatedTab.click();
          await section.getByText('Не удалось загрузить отзывы',{exact:true}).waitFor();
          assert.equal(await section.getByText('Снятый SSR отзыв',{exact:true}).count(),0);
          assert.equal(await section.locator('article').count(),0);
          assert.equal(ownReads().length,1);
          await section.getByRole('button',{name:'Повторить',exact:true}).click();
          await section.getByText('Сохранившийся собственный отзыв',{exact:true}).waitFor();
          assert.equal(await section.getByText('Снятый SSR отзыв',{exact:true}).count(),0);
          assert.equal(await section.locator('article').count(),1);
          assert.equal(ownReads().length,2);
          assert.equal(await p.getByRole('tab',{name:'Отзывы (1)'}).count(),1);
          await p.getByRole('tab',{name:'Описание'}).click();
          await updatedTab.click();
          await section.getByText('Сохранившийся собственный отзыв',{exact:true}).waitFor();
          assert.equal(ownReads().length,2);
          if(process.env.SHOTS==='1')await p.locator('#product-details').screenshot({path:join(output,tag+'-'+id+'-after.png')});
          changes.push({width:galleryWidth,ssrNative:2,hydrationNativeRequests:0,withdrawnAbsentOnError:true,newNative:1,browserNativeRequests:2,retryRestored:true});

          // A complete, successful native response may itself be newer than
          // the fresh product count of one. Exercise both directions using
          // real browser navigation/auth, with a fresh document and SSR seed.
          buyer=false;nativeWithdrawn=false;nativeFailOnce=false;
          const raceOffset=apiRequests.length;
          await p.goto(origin+'/product/fixture-native-moderation-race',{waitUntil:'domcontentloaded'});
          await p.waitForFunction(()=>performance.getEntriesByName('storefront-route-ready').length>0);
          await p.getByRole('tab',{name:'Отзывы (2)'}).click();
          // React's streaming SSR can retain a hidden pre-reveal fragment;
          // assert exactly one visible review in the actual active panel.
          const raceSection=p.getByRole('region',{name:'Список отзывов'}).filter({visible:true});
          const priorReview=raceSection.getByText('Снятый SSR отзыв',{exact:true}).filter({visible:true});
          await priorReview.waitFor();
          assert.equal(await priorReview.count(),1);
          const raceReads=()=>apiRequests.slice(raceOffset).filter(r=>r.path.endsWith('/products/100/reviews')&&r.via==='browser');
          assert.equal(raceReads().length,0);
          nativeLatestCount=galleryWidth<550?0:2;
          nativeWithdrawn=true;
          await login();
          if(nativeLatestCount===0){
            await p.getByRole('tab',{name:'Отзывы',exact:true}).click();
            await p.getByText('Отзывов пока нет',{exact:true}).waitFor();
            await p.getByRole('button',{name:'Нет отзывов',exact:true}).waitFor();
            assert.equal(await p.getByRole('region',{name:'Оценка товара'}).count(),0);
          }else{
            await p.getByRole('tab',{name:'Отзывы (2)'}).click();
            await p.getByText('Новый собственный отзыв',{exact:true}).waitFor();
            const latest=p.getByRole('region',{name:'Список отзывов'});
            assert.equal(await latest.locator('article').count(),2);
            await p.getByRole('button',{name:/3,0\s*на сайте\s*2 отзыва/}).waitFor();
            assert.match(await p.getByRole('region',{name:'Оценка товара'}).innerText(),/2 отзыва на сайте/);
          }
          assert.equal(await p.getByText('Снятый SSR отзыв',{exact:true}).count(),0);
          assert.equal(raceReads().length,1);
          if(process.env.SHOTS==='1')await p.locator('#product-details').screenshot({path:join(output,tag+'-'+id+'-concurrent.png')});
          changes.push({width:galleryWidth,summaryNative:1,latestNative:nativeLatestCount,headerTabListConsistent:true,browserNativeRequests:1});

        }finally{nativeWithdrawn=false;nativeFailOnce=false;nativeLatestCount=1;}
      }else if(ozonContract){
        const listing=await p.goto(origin+'/catalog/chairs',{waitUntil:'domcontentloaded'});
        assert.equal(listing.status(),200);
        await p.waitForFunction(()=>performance.getEntriesByName('storefront-route-ready').length>0);
        const rated=p.locator('.storefront-listing-card').filter({has:p.locator('a[href="/product/fixture-chair-1"]')}).first();
        const unrated=p.locator('.storefront-listing-card').filter({has:p.locator('a[href="/product/fixture-chair-0"]')}).first();
        await rated.getByRole('img',{name:'Средняя оценка 4,5 из 5'}).waitFor();
        assert.equal(await unrated.locator('[data-product-rating]').count(),0);
        if(process.env.SHOTS==='1') {
          await rated.screenshot({path:join(output,tag+'-'+id+'-card.png')});
          await p.screenshot({path:join(output,tag+'-'+id+'-catalog.png')});
        }
        const regular=await p.goto(origin+'/product/fixture-regular',{waitUntil:'domcontentloaded'});
        assert.equal(regular.status(),200);
        await p.waitForFunction(()=>performance.getEntriesByName('storefront-route-ready').length>0);
        const tab=p.getByRole('tab',{name:'Отзывы (22)'});
        await tab.waitFor();
        await p.getByRole('button',{name:/3,0\s*на сайте\s*22 отзыва/}).waitFor();
        assert.equal(apiRequests.slice(start).filter(r=>r.path.endsWith('/ozon-selected-reviews')&&r.query.includes('kind=text')).length,0);
        if(process.env.SHOTS==='1')await p.screenshot({path:join(output,tag+'-'+id+'-detail.png'),fullPage:true});
        await tab.click();
        await p.getByText('21 выбранная оценка с маркетплейса, из них 7 с текстом.',{exact:false}).waitFor();
        assert.equal(apiRequests.slice(start).filter(r=>r.path.endsWith('/ozon-selected-reviews')&&r.query.includes('kind=text')).length,1);
        const section=p.getByRole('region',{name:'Список отзывов'});
        await section.getByText('Поздний тестовый отзыв',{exact:true}).waitFor();
        assert.equal(await section.locator('article').count(),8);
        assert.equal(await section.getByRole('heading',{name:'Отзывы',exact:true}).count(),0);
        assert.equal(await p.getByRole('region',{name:'Оценка товара'}).count(),1);
        assert.equal(await p.getByText('Отзывов пока нет',{exact:true}).count(),0);
        assert.equal(await p.getByRole('button',{name:'Написать отзыв',exact:true}).count(),1);
        assert.equal(apiRequests.slice(start).filter(r=>r.path.endsWith('/ozon-selected-reviews')&&r.query.includes('rating_only')).length,0);
        if(process.env.SHOTS==='1'){
          await p.screenshot({path:join(output,tag+'-'+id+'-compact.png')});
          await p.locator('#product-details').screenshot({path:join(output,tag+'-'+id+'-reviews.png')});
        }
        await section.getByText('Оценки без текста (14)',{exact:true}).click();
        await section.locator('li').first().waitFor();
        assert.equal(await section.locator('li').count(),14);
        assert.equal(await section.locator('article').count(),8);
        await p.goto(origin+'/product/fixture-variable',{waitUntil:'domcontentloaded'});
        await p.waitForFunction(()=>performance.getEntriesByName('storefront-route-ready').length>0);
        const option=p.getByRole('combobox',{name:'Цвет:'});
        await option.selectOption('pine');
        await p.getByRole('tab',{name:/Отзывы/}).click();
        await p.getByText('Синтетический отзыв 900 / 1',{exact:true}).waitFor();
        assert.equal(await p.getByRole('tab',{name:'Отзывы (1)'}).count(),1);
        await option.selectOption('oak');
        await p.getByText('2 выбранные оценки с маркетплейса, из них 0 с текстом.',{exact:false}).waitFor();
        assert.equal(await p.getByRole('tab',{name:'Отзывы (2)'}).count(),1);
        assert.equal(await p.getByText('Синтетический отзыв 900 / 1',{exact:true}).count(),0);
        assert.equal(await p.getByText('Отзывов пока нет',{exact:true}).count(),0);
        assert.equal(await p.getByRole('region',{name:'Список отзывов'}).locator('article').count(),0);
        assert.equal(await p.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),true);
        assert.equal(await p.getByRole('region',{name:'Оценка товара'}).count(),0);
        changes.push({width:galleryWidth,regularText:7,nativeText:1,unifiedList:true,ratingOnlyCollapsed:14,variantFirst:900,variantSecond:901,secondText:0,nativeRatingSummaryAbsent:true});
        // A moderator withdraws the sole item from page 2 while a real PDP
        // is open. The next rating page also reports a concurrent withdrawal.
        moderationReviewScenario=true;textWithdrawn=false;ratingWithdrawn=false;
        try{
          await p.goto(origin+'/product/fixture-moderation',{waitUntil:'domcontentloaded'});
          await p.waitForFunction(()=>performance.getEntriesByName('storefront-route-ready').length>0);
          await p.getByRole('tab',{name:'Отзывы (25)'}).click();
          const moderation=p.getByRole('region',{name:'Список отзывов'});
          await moderation.getByText('Модерируемый отзыв 20',{exact:true}).waitFor();
          await moderation.getByRole('button',{name:'Далее',exact:true}).click();
          await p.getByRole('tab',{name:'Отзывы (24)'}).waitFor();
          await moderation.getByText('Модерируемый отзыв 20',{exact:true}).waitFor();
          assert.equal(await moderation.getByRole('button',{name:'Далее',exact:true}).count(),0);
          await moderation.getByText('Оценки без текста (3)',{exact:true}).click();
          await p.getByRole('tab',{name:'Отзывы (23)'}).waitFor();
          await p.getByRole('button',{name:/3,0\s*на сайте\s*23 отзыва/}).waitFor();
          await moderation.getByText('Оценки без текста (2)',{exact:true}).waitFor();
          await moderation.locator('li').first().waitFor();
          assert.equal(await moderation.locator('li').count(),2);
          changes.push({width:galleryWidth,moderationPageClamped:true,ratingsCountRefreshed:true});
        }finally{moderationReviewScenario=false;textWithdrawn=false;ratingWithdrawn=false;}

      }else if(descriptionContract){
        const categoryResponse=await p.goto(origin+'/catalog/chairs',{waitUntil:'domcontentloaded'});
        assert.equal(categoryResponse.status(),200);
        const section=p.locator('section').filter({has:p.getByRole('heading',{name:'Стулья',exact:true})}).filter({hasText:'Описание категории.'});
        await section.waitFor();
        assert.match(await section.innerText(),/Описание категории\./);
        assert.doesNotMatch(await section.innerText(),/<p>|&lt;p&gt;/);
        await p.waitForFunction(()=>performance.getEntriesByName('storefront-route-ready').length>0);
        assert.doesNotMatch(await section.innerText(),/<p>|&lt;p&gt;/);
        const productResponse=await p.goto(origin+'/product/fixture-regular',{waitUntil:'domcontentloaded'});
        assert.equal(productResponse.status(),200);
        const panel=p.locator('#product-panel-description');
        await panel.locator('p').first().waitFor({state:'attached'});
        assert.match(await panel.textContent(),/Описание товара\./);
        assert.equal(await panel.locator('strong').textContent(),'товара');
        assert.equal(await panel.locator('p').count(),2);
        assert.doesNotMatch(await panel.textContent(),/<p>|&lt;p&gt;/);
        await p.waitForFunction(()=>performance.getEntriesByName('storefront-route-ready').length>0);
        assert.equal(await panel.locator('p').count(),2);
        changes.push({categoryBeforeAfterHydration:true,productParagraphs:2,productStrong:true});
      }else if(id==='r06-offer'){
        buyer=1;
        await c.addCookies([{name:'laravel-session',value:'fixture-a06-auth',url:origin}]);
        const catalog=await p.goto(origin+'/catalog/chairs?offer=42',{waitUntil:'domcontentloaded'});
        assert.equal(catalog.status(),200);
        assert.match((await catalog.allHeaders())['cache-control'],/no-store/);
        await findPrice(420100);
        await p.waitForFunction(()=>performance.getEntriesByName('storefront-route-ready').length>0);
        const second=p.getByRole('link',{name:'Страница 2',exact:true});
        assert.equal(new URL(await second.getAttribute('href'),origin).searchParams.get('offer'),'42');
        await second.click();
        await p.waitForURL(u=>u.searchParams.get('offer')==='42'&&u.searchParams.get('page')==='2');
        await findPrice(420112);
        const search=await p.goto(origin+'/search?q=chair&offer=42',{waitUntil:'domcontentloaded'});
        assert.equal(search.status(),200);
        await findPrice(420100);
        const input=p.getByRole('searchbox',{name:'Поиск по каталогу'});
        await input.fill('oak chair');
        await input.press('Enter');
        await p.waitForURL(u=>u.searchParams.get('q')==='oak chair'&&u.searchParams.get('offer')==='42');
        await findPrice(420100);
        const offerHits=apiRequests.slice(start).filter(r=>/\/products(?:\/search|\/filters)?$/.test(r.path));
        assert(offerHits.some(r=>r.path.endsWith('/products/filters')&&r.via==='browser'));
        assert(offerHits.some(r=>r.path.endsWith('/search')&&r.via==='SSR'));
        assert(offerHits.length>=4&&offerHits.every(r=>r.offer==='42'),JSON.stringify(offerHits));
        const guestStart=apiRequests.length;
        buyer=false;
        await c.clearCookies();
        await p.goto(origin+'/catalog/chairs',{waitUntil:'domcontentloaded'});
        await findPrice(180100);
        assert(apiRequests.slice(guestStart).some(r=>r.path.endsWith('/products')&&r.offer===null));
        changes.push({firstPrice:420100,secondPagePrice:420112,publicPrice:180100,offerRequests:offerHits.length});
      }else{
      assert.equal((await p.goto(origin+'/catalog/chairs',{waitUntil:'domcontentloaded'})).status(),200);
      await findPrice(180100);
      await p.waitForFunction(()=>performance.getEntriesByName('storefront-route-ready').length>0);
      if(id==='11'){
        await card(2);
        await p.getByRole('button',{name:/Выберите город/}).first().click();
        const dialog=p.getByRole('dialog',{name:'Выберите город доставки'});
        await dialog.getByRole('button',{name:'Сахалинская область',exact:true}).click();
        await dialog.getByRole('textbox',{name:'Населённый пункт'}).fill('Александровск');
        await dialog.getByRole('button',{name:/Александровск-Сахалинский/}).click();
        await dialog.waitFor({state:'hidden'});
        await back();
        await findPrice(270100);
        assert.doesNotMatch(await allText(),/Общая цена/);
        changes.push({oldPrice:180100,newPrice:270100,destination:place.externalId});
      }
      if(id==='12'){
        await card(2); await login(); await back();
        await findPrice(325100);
        assert.doesNotMatch(await allText(),/Общая цена/);
        await card(2);
        await p.getByRole('button',{name:'Кабинет',exact:true}).filter({visible:true}).first().click();
        await p.getByRole('button',{name:'Выйти',exact:true}).click();
        await p.waitForURL('**/login');
        await back();
        await findPrice(180100);
        assert.doesNotMatch(await allText(),/Личная цена/);
        changes.push({prices:[180100,325100,180100]});
      }
      if(id==='12b'){
        await card(2); await login(); await back(); await findPrice(325100);
        await card(2);
        // The fixture API models account switches; expose a fixture-only cookie so
        // the peer's real Node SSR knows to resolve the current buyer.
        await c.addCookies([{name:'laravel-session',value:'fixture-a06-auth',url:origin}]);
        const peer=await c.newPage(); peer.setDefaultTimeout(7500);
        await peer.goto(origin+'/product/fixture-chair-2',{waitUntil:'domcontentloaded'});
        await peer.getByRole('button',{name:'Кабинет',exact:true}).filter({visible:true}).first().click();
        await peer.getByRole('button',{name:'Выйти',exact:true}).click();
        await peer.waitForURL('**/login');
        await peer.getByRole('textbox',{name:'Email'}).fill('buyer-b@example.test');
        await peer.getByLabel('Пароль',{exact:true}).fill('fixture-not-a-real-password');
        await peer.locator('main').getByRole('button',{name:'Войти',exact:true}).click();
        await peer.getByRole('button',{name:'Кабинет',exact:true}).filter({visible:true}).first().waitFor();
        await p.bringToFront();
        await back();
        await findPrice(415100);
        assert.doesNotMatch(await allText(),/Личная цена/);
        changes.push({firstBuyerPrice:325100,secondBuyerPrice:415100,crossTab:true});
        await peer.close();
      }
      if(id==='13'){
        await card(2);
        const post=p.waitForResponse(r=>r.request().method()==='POST'&&/\/cart$/.test(new URL(r.url()).pathname));
        await p.getByRole('button',{name:'Добавить в корзину',exact:true}).first().click();
        assert.equal((await post).status(),200);
        const offset=apiRequests.length;
        await back();
        await findPrice(180100);
        assert.equal(apiRequests.slice(offset).filter(h=>h.path.endsWith('/products')).length,0);
        changes.push({cartCount,productsOnReturn:0});
      }
      if(id==='14'){
        await card(0);
        const option=p.getByRole('combobox',{name:'Цвет:'});
        await option.selectOption('oak');
        await p.waitForURL(u=>u.searchParams.get('variant')==='901',{timeout:5000});
        await p.waitForFunction(()=>[...document.querySelectorAll('main select')].some(el=>el.value==='oak'));
        assert.equal(await option.inputValue(),'oak');
        const offset=apiRequests.length;
        await back();
        await findPrice(180100);
        assert.equal(apiRequests.slice(offset).filter(h=>h.path.endsWith('/products')).length,0);
        changes.push({selected:'oak',productsOnReturn:0});
      }
      if(id==='18'){
        await card(2);
        const fault=Number(process.env.FAULT_STATUS||503);
        listFailure=fault;
        await p.waitForTimeout(15_100);
        await back();
        await p.getByRole('alert').getByText('Не удалось загрузить товары').waitFor();
        listFailure=0;
        if(fault===429)await p.waitForTimeout(1_100); // fixture Retry-After: 1
        await p.getByRole('button',{name:'Повторить загрузку',exact:true}).click();
        await findPrice(180100);
        await p.getByRole('alert').getByText('Не удалось загрузить товары').waitFor({state:'hidden'});
        changes.push({fault,retryRestored:true});
      }
      }
      assert.equal(errors.length,0);
      if(process.env.SHOTS==='1')await p.screenshot({path:join(output,tag+'-'+id+'.png')});
      rows.push({id,passed:true,changes,requests:apiRequests.slice(start),errors});
      console.log(id,JSON.stringify(changes));
    }catch(error){rows.push({id,passed:false,changes,requests:apiRequests.slice(start),errors,error:String(error)});console.error(id,String(error));}
    finally{if(process.env.TRACES==='1')await c.tracing.stop({path:join(output,tag+'-'+id+'.trace.zip')});await c.close();save(tag+'.json',JSON.stringify({sha:process.env.A06_SHA,browser:browser.version(),rows},null,2));}
  }
} finally {
  await browser?.close();
  try{process.kill(-server.pid,'SIGTERM')}catch{}
  api.closeAllConnections();
  await new Promise(r=>api.close(r));
}
if(!rows.length||rows.some(r=>!r.passed))process.exitCode=1;
