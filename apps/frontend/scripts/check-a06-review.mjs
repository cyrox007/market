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
const products = Array.from({length:324},(_,i)=>({id:100+i,on_sale:i%2===1, name:i%2?'Удлинённое название товара — обеденный стул для гостиной из массива дуба №'+i:'Тестовый товар '+i,slug:'fixture-chair-'+i,sku:'TEST-'+i, price:i%2?1234567+i:8500+i,old_price:i%2?1987654:null, stock:8,in_stock:true,stock_known:true,rating:4.5,reviews_count:0,images:[resource('product',i,'desktop')],image:resource('product',i,'desktop'),variants:[],colors:[],specifications:[]}));
const listingReviewFixture = process.env.LISTING_REVIEW_CONTRACT === '1';
if (listingReviewFixture) {
  Object.assign(products[0], {is_variant:true,parent_id:999,selected_reviews_count:7,rating:4.5,reviews_count:0});
  Object.assign(products[1], {is_variant:true,parent_id:999,selected_reviews_count:3,rating:2.4,reviews_count:2});
  Object.assign(products[2], {selected_reviews_count:0,rating:4.5,reviews_count:0});
  Object.assign(products[3], {selected_reviews_count:null,rating:3.2,reviews_count:2});
  Object.assign(products[4], {selected_reviews_count:2,rating:4.5});
  delete products[4].reviews_count;
  Object.assign(products[5], {selected_reviews_count:0,rating:4,reviews_count:2});
}
const unifiedRatingFixture = process.env.UNIFIED_RATING_CONTRACT === '1';
if (unifiedRatingFixture) {
  const summary = (rating,count,source_count=0) => ({rating,count,source_count,
    period_start:source_count?'2026-01-01':null,period_end:source_count?'2026-12-29':null});
  products[0].review_summary=summary(4.4,9,9);
  Object.assign(products[1], { rating:2, reviews_count:1, review_summary:{...summary(3.6,5,4),published_count:4} });
  products[2].review_summary=summary(null,0);
  products[3].review_summary=null;
  products[4].review_summary={rating:null,count:null,published_count:2,source_count:null,period_start:null,period_end:null};
  products[5].review_summary=summary(4,2);
}
const a07Fixture = process.env.A07_FIXTURE === '1';
const galleryFixture = process.env.A08_FIXTURE === '1';
const galleryCount = Number(process.env.A08_URL_COUNT ?? 5);
if (galleryFixture) products.forEach((product, index) => {
  product.thumbnail = product.image;
  if (index === 2) { product.thumbnail = null; product.image = null; }
  if (index !== 1 && index !== 2 && galleryCount > 0) {
    product.card_gallery = Array.from({length:galleryCount},(_,photo)=>
      resource(index === 0 && photo === 2 ? 'card-err' : 'card-thumb-'+photo, index, 'desktop'));
  }
});

const fixtureProducts = [
  'Стул обеденный «Лион» из массива дуба, мягкая обивка цвета слоновой кости',
  'Обеденный стол «Севилья» с раздвижной столешницей, 140 × 80 см',
  'Диван-кровать «Онтарио» в бежевом велюре',
  'Двуспальная кровать «Мадрид» с подъёмным механизмом',
  'Шкаф распашной «Вена» с зеркалом и антресолью',
  'Тумба для прихожей «Лофт» с мягким сиденьем',
  'Комод «Гранада» с четырьмя ящиками',
  'Матрас «Баланс» средней жёсткости, 160 × 200 см',
  'Кухонный гарнитур «Оливия», светлый дуб',
];
if (a07Fixture) products.forEach((product, index) => {
  product.name = fixtureProducts[index % fixtureProducts.length] + (index > 8 ? ' · ' + (index + 1) : '');
  if (index % 9 === 8) { product.stock = 0; product.in_stock = false; }
  if (process.env.A07_CARD_PRESSURE === '1' && index === 1) {
    product.stock_label = 'В наличии на складе в регионе';
    product.stock = 999;
    product.colors = [{code:'#a38265',name:'Дуб'}, {code:'#303030',name:'Антрацит'}];
  }
});
const productContract=process.env.PRODUCT_CONTRACT==='1';
const customer={id:73,name:'Тестовый покупатель',email:'synthetic@example.test'};
const region={id:47,slug:'test-long-city',type:'city',name:'Александровск-Сахалинский — тестовый населённый пункт'};
const place={externalId:'1234567890123',name:region.name,label:'Сахалинская область, '+region.name,source:'gar'};
const kinds=['regular','variable','bundle'];
const customerPath=(process.env.AUTH_MODE||'restored')==='restored';
let cartCount=0, items=[];
const selected = {wishlist:new Set(),compare:new Set()};
const variants=[['pine','Сосна',8500],['oak','Дуб',9800]].map(([key,name,price],i)=>({
 id:900+i,sku:'TEST-0'+i,price,old_price:11990,stock:8,in_stock:true,stock_known:true,specifications:[],
 variation_attributes:[{attribute_slug:'variant',value_slug:key,value_name:name}],
 images:[0,1].map(n=>resource('variant-'+key,n,'desktop')),
}));
const category={id:99, name:'Стулья', slug:'chairs', children:[],products_count:products.length,
  ...(a07Fixture ? {image:resource('product',0,'desktop')} : {})};
const allCategories = a07Fixture ? [
    category, ...['Столы','Диваны','Кровати','Шкафы','Прихожие','Комоды','Матрасы','Кухни'].map((name,index) =>
      ({id:200+index,name,slug:['tables','sofas','beds','wardrobes','hallway','dressers','mattresses','kitchens'][index],
        children:[],products_count:products.length,image:resource('product',index+1,'desktop')}))
  ] : [category];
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
const photoGroups = {
  hero: ['hero-1.jpg','hero-2.jpg','hero-3.jpg'],
  side: ['promo-credit.jpg','promo-showroom.jpg'],
  lower: ['hero-3.jpg','hero-2.jpg','hero-1.jpg'],
  furniture: ['cat-stulya.jpg','cat-stoly.jpg','cat-divany.jpg','cat-krovati.jpg','cat-shkafy.jpg',
    'cat-prihozhie.jpg','cat-hranenie.jpg','cat-matrasy.jpg','cat-kuhni.jpg'],
};
const photos = new Map(a07Fixture ? [...new Set(Object.values(photoGroups).flat())].map(name =>
  [name, readFileSync(join(cwd, 'public/home', name))]) : []);
function imageFor(path) {
  if (!a07Fixture) return fixtureImage;
  const match = /\/img\/(.+)-(\d+)-(desktop|mobile)\.jpg$/.exec(path);
  if (!match) return fixtureImage;
  const group = photoGroups[match[1]] ?? photoGroups.furniture;
  return photos.get(group[Number(match[2]) % group.length]) ?? fixtureImage;
}

const front = port + 1;
const mode = process.env.FONT_MODE || 'fast';
if (!['fast','slow','blocked'].includes(mode)) throw new Error('FONT_MODE: fast, slow, blocked');
const origin = 'http://127.0.0.1:' + front;
const slide = (role, i) => ({
  id: i+1, title: 'Новая коллекция: мебель для гостиной '+(i+1), description: 'Длинное описание сезонной коллекции',
  image: resource(role,i,'desktop'), image_mobile: i === 3 ? null : resource(role,i,'mobile'),
  link: '/catalog', button_text: 'Смотреть каталог', badge_text: 'Акция',
});
const galleryAttempts = new Map();
const heroRetryAllowed = new Set();
let heroFaultArmed = false;
const api = createServer((req,res)=>{
  const parsed = new URL(req.url,'http://127.0.0.1');
  const path=parsed.pathname;
  if (galleryFixture && process.env.A08_HERO_RECOVERY === '1' && path === '/__fixture/a08-arm-hero-fault' && req.method === 'POST') {
    heroRetryAllowed.clear();
    heroFaultArmed = true;
    return res.writeHead(204).end();
  }
  if (heroFaultArmed && path === '/__fixture/a08-allow-hero-retry' && req.method === 'POST') {
    const index = parsed.searchParams.get('index');
    if (!['0','4'].includes(index)) return res.writeHead(400).end();
    heroRetryAllowed.add(`/img/product-${index}-desktop.jpg`);
    return res.writeHead(204).end();
  }
  if(path==='/audit-other')return res.writeHead(200,{'Content-Type':'text/html; charset=utf-8'}).end('<!doctype html><title>Distinct synthetic document</title><p>Navigation fixture</p>');
  res.setHeader('Access-Control-Allow-Origin',origin);
  res.setHeader('Access-Control-Allow-Credentials','true');
  res.setHeader('Access-Control-Allow-Headers',req.headers['access-control-request-headers'] ?? 'content-type');
  res.setHeader('Access-Control-Allow-Methods','GET, POST, PUT, DELETE, OPTIONS');
  if(req.method==='OPTIONS')return res.writeHead(204).end();
  res.setHeader('Timing-Allow-Origin',origin);
  if(path.startsWith('/img/')) {
    imageEvents.push({path,at:Date.now()});
    if (productContract && path.includes('broken-img')) return res.writeHead(404).end();
    const heroFault = heroFaultArmed && /^\/img\/product-(0|4)-desktop\.jpg$/.test(path);
    if (heroFault && !heroRetryAllowed.has(path)) {
      return res.writeHead(503, {'Cache-Control':'no-store'}).end();
    }
    if (galleryFixture && path.includes('card-err')) {
      const previous = galleryAttempts.get(path) ?? 0;
      galleryAttempts.set(path, previous + 1);
      if (previous % 2 === 0) return res.writeHead(503, {'Cache-Control':'no-store'}).end();
    }
    const send=()=>{
      if(res.destroyed) return;
      const err=broken[path];
      res.writeHead(err||200,{'Content-Type':a07Fixture?'image/jpeg':fixtureMime,'Cache-Control':'public, max-age=3600'}).end(err?'':imageFor(path));
    };
    const imageDelay = heroFault ? 1250
      : galleryFixture && path.includes("card-thumb-1-0-") ? Number(process.env.A08_IMG_DELAY ?? 750) : delayImage;
    return imageDelay ? setTimeout(send,imageDelay) : send();
  }
  const hit={path, query:parsed.search, via: req.headers.origin ? 'browser' : 'SSR', at:Date.now(), method:req.method}; apiRequests.push(hit);
  let body={data:[]};
  const categoryData=n=>({items,subtotal:n*1234567,item_count:n,is_empty:!n});
  if(productContract&&path.endsWith('/cart')&&req.method==='POST') {
    let chunks='';req.on('data',x=>chunks+=x);req.on('end',()=>{
      const payload=JSON.parse(chunks), quantity=payload.quantity||1;
      const pressure = process.env.A07_CARD_PRESSURE === '1';
      // A07 exercises three-digit quantities without sending dozens of writes.
      cartCount += (pressure && cartCount===0 ? 99 : 0) + quantity;
      items=[{id:1,product_id:payload.product_id,name:'Тестовая покупка',slug:'fixture-regular',price:1234567,quantity:cartCount,total:cartCount*1234567,image:null,sku:'TEST-0',in_stock:true,stock:pressure?999:8,stock_known:true,available_to_order:true}];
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
  const selectionMatch = galleryFixture && path.match(/\/(wishlist|compare)\/(\d+)(?:\/toggle)?$/);
  if (selectionMatch && ['POST','DELETE'].includes(req.method)) {
    const [,kind,idString] = selectionMatch;
    const id = Number(idString), set = selected[kind];
    if (req.method === 'DELETE' || (path.endsWith('/toggle') && set.has(id))) set.delete(id);
    else set.add(id);
    return res.writeHead(200,{'Content-Type':'application/json'}).end(JSON.stringify({
      message:'Список обновлён', count:set.size, in_wishlist:set.has(id),
    }));
  }
  if(path.endsWith('/storefront/bootstrap')) body={user:productContract&&customerPath?customer:null,counters:{cart:cartCount,wishlist:0,compare:0},cart:categoryData(cartCount),wishlist:{data:[]},compare:{products:[],count:0}};
  if(path.endsWith('/counters'))body={cart:cartCount,wishlist:0,compare:0};
  if(path.endsWith('/cart'))body=categoryData(cartCount);
  if(path.endsWith('/wishlist'))body={data:[...selected.wishlist].map(id=>({product_id:id}))};
  if(path.endsWith('/compare'))body={products:products.filter(it=>selected.compare.has(it.id)),count:selected.compare.size};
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
  if(unifiedRatingFixture && path.endsWith('/products/101/reviews')) {
    const native={id:1,name:'Тестовый автор',rating:2,comment:'Синтетический комментарий покупателя',created_at:'2026-01-01T10:00:00Z'};
    const selected={id:-1,rating:5,comment:'Синтетический опубликованный комментарий',created_at:'2026-12-29T10:00:00Z'};
    body=parsed.searchParams.get('view')==='storefront'
      ? {data:[selected,native],review_summary:products[1].review_summary,published_count:4}
      : {data:[native]};
  }

  if (path.endsWith('/tree')) body={tree:a07Fixture&&path.endsWith('/categories/tree') ? allCategories : []};
  if (path.endsWith('/contact')) body={contact:{home_meta_title:'Market fixture',social_networks:[],phones:[],working_hours:[]}};
  if (path.endsWith('/sliders/home')) body={data:{
    top:{main:Array.from({length:amount},(_,i)=>slide('hero',i)),
    right_top:a07Fixture&&process.env.A07_PROMO_SIDES==='0'?null:{...slide('side',0),image_mobile:null},
    right_bottom:a07Fixture&&['0','1'].includes(process.env.A07_PROMO_SIDES)?null:{...slide('side',1),image_mobile:null}},
    bottom:Array.from({length:lowerAmount},(_,i)=>slide('lower',i)),
  }};
  if(path.endsWith('/categories')) body={data:allCategories};
  if(path.endsWith('/categories/chairs')) body={category};
  if(path.endsWith('/products/featured')||path.endsWith('/related')||path.endsWith('/bundle')) body={data:products};
  if(listingReviewFixture && ['/products/featured','/products/new','/products/sale'].some(suffix=>path.endsWith(suffix)))body={data:products.slice(0,12)};
  if(path.endsWith('/products')||path.endsWith('/search')) {
    const per=Number(parsed.searchParams.get('per_page')||24)||24;
    const p=Math.max(1,Number(parsed.searchParams.get('page')||1)||1);
    const sort=parsed.searchParams.get('sort_by')||parsed.searchParams.get('sort')||'';
    const direction=parsed.searchParams.get('sort_order')||'';
    const source=['1','true'].includes(parsed.searchParams.get('on_sale')) ? products.filter(p=>p.on_sale) : products;
    const list=sort==='price'?[...source].sort((a,b)=>(direction==='desc'?-1:1)*(a.price-b.price)):source;
    body={data:list.slice((p-1)*per,p*per),meta:{current_page:p,last_page:Math.ceil(list.length/per),per_page:per,total:list.length}};
  }
  if(/\/products\/fixture-chair-\d+$/.test(path)) {
    const i=Number(path.split('-').at(-1));
    body={product:products[i]?{...products[i],description:"<p>Пример длинного описания товара для тестовой прокрутки.</p>".repeat(32),...(a07Fixture?{specifications:[{slug:"material",name:"Материал",value:"Массив дуба"}]}:{}),images:[0,1,2,3].map(n=>resource("product",a07Fixture?i+n:i*4+n,"desktop"))}:null};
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
  for(let n=0;n<Number(process.env.A06_WAIT_ATTEMPTS ?? 80);n++) {
    try {const r=await fetch(origin+'/');if(r.ok) return await r.text();}catch {}
    await new Promise(r=>setTimeout(r,150));
  }
  throw Error(stderr);
}

let browser;
try {
  await ready();
  if (process.env.A06_FIXTURE_ONLY === '1') {
    console.log('fixture ready', origin);
    await new Promise(resolve => {
      process.once('SIGINT', resolve);
      process.once('SIGTERM', resolve);
    });
  } else {
  if (!['chromium','firefox'].includes(engine)) throw Error('Audit currently uses Chromium or Firefox');
  browser=engine==='firefox'?await firefox.launch({executablePath:process.env.A06_FIREFOX}):await chromium.launch({
    executablePath:process.env.A05_CHROME,
    ignoreDefaultArgs:['--disable-back-forward-cache'],
    args:['--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE localhost, EXCLUDE 127.0.0.1','--disable-background-networking','--enable-features=BackForwardCache,CacheControlNoStoreEnterBackForwardCache'],
  });
  const matrix=process.env.MATRIX??'range';
  const ns=(process.env.PAGES??'19,20,21,25').split(',').map(Number);
  const ts=(process.env.TARGETS??'first,middle,last').split(',');
  const delays=(process.env.DELAYS??'300,750,1500,3000').split(',').map(Number);
  const assets=(process.env.LATE??'facets,font,image,api,chunk,layout').split(',');
  const cases=matrix==='range'?ns.flatMap(n=>ts.map(target=>({n,target,id:'r01-'+n+'-'+target})))
    :matrix==='forward'?assets.flatMap(asset=>delays.map(ms=>({n:1,target:'middle',asset,ms,id:'r05-'+asset+'-'+ms})))
    :matrix==='bfcache'?[{n:3,target:'middle',id:'bf'}]
    :assets.flatMap(asset=>delays.map(ms=>({n:3,target:'last',asset,ms,id:'r04-'+asset+'-'+ms})));
  const [width,height]=(process.env.VIEWPORT??'1440x900').split('x').map(Number);
  const gt='main [data-product-shop]';
  const selector=gt+' a[href^="/product/fixture-chair-"]';
  const chunkPattern=process.env.PDP_CHUNK || readProductChunk(cwd);
  function readProductChunk(cwd) {
    const m=JSON.parse(readFileSync(join(cwd,'dist/client/.vite/manifest.json'),'utf8'));
    const key=Object.keys(m).find(k=>/src\/pages\/product\/page\.tsx$/.test(k));
    return key?'/'+m[key].file:null;
  }
  for(const s of cases){
    let phase='init', phaseStart=0; const delayed=[],errors=[],nav=[],bfcacheReasons=[];
    const context=await browser.newContext({viewport:{width,height},reducedMotion:'reduce'});
    try {
      if(process.env.TRACES==='1') await context.tracing.start({screenshots:true,snapshots:true,sources:false});
      await context.route('**/*',async r=>{
        const url=new URL(r.request().url()), path=url.pathname;
        const isLocal=url.hostname==='127.0.0.1'||url.hostname==='localhost';
        const type=r.request().resourceType();
        const isApi=/\/api\/v1(?:\/|$)/.test(path);
        const loadPhase=matrix==='forward'?phase==='pdp'||phase==='forward':phase==='return';
        let match=false;
        if(s.asset==='facets')match=isApi&&path.endsWith('/products/filters');
        if(s.asset==='font')match=type==='font';
        if(s.asset==='image')match=type==='image'&&path.startsWith('/img/');
        if(s.asset==='api')match=isApi&&(matrix==='forward'?/\/products\/fixture-chair-\d+$/.test(path):path.endsWith('/products'));
        if(s.asset==='chunk')match=!!chunkPattern&&path===chunkPattern;
        // Intercept only genuine browser requests; do not manufacture a duplicate asset
        // request when the app can reuse an already loaded module, font or image.
        if(loadPhase&&match){
          const evt={path,thing:s.asset,phase,ms:s.ms,at:Date.now()-phaseStart};
          delayed.push(evt);
          await new Promise(resolve=>setTimeout(resolve,s.ms));
        }
        try {
          if(url.hostname==='fonts.googleapis.com')return await r.fulfill({ path:fontCss,contentType:'text/css' });
          if(url.hostname==='fonts.gstatic.com'){
            const file=path.split('/').pop();
            if(!/^[A-Za-z0-9._-]+\.woff2$/.test(file))return await r.abort();
            return await r.fulfill({path:join(fontDir,file),contentType:'font/woff2',headers:{'access-control-allow-origin':'*'}});
          }
          if(!isLocal)return await r.abort();
          if(isApi&&Number(url.port)!==port){
            const response=await r.fetch({url:'http://127.0.0.1:'+port+path+url.search,timeout:6000});
            return await r.fulfill({response});
          }
          return await r.continue();
        }catch(error){ return r.abort().catch(()=>{}); }
      });
      await context.addInitScript(()=>{
        localStorage.setItem('region_first_visit_modal_shown','true');
        localStorage.setItem('cookie_consent_v1','accepted');
        window.__auditPageShow=[];
        window.__auditDoc={id:crypto.randomUUID()};
        addEventListener('pageshow',e=>window.__auditPageShow.push({persisted:e.persisted,y:scrollY,type:performance.getEntriesByType('navigation')[0]?.type}));
      });
      const p=await context.newPage(); p.setDefaultTimeout(9_000);
      if(matrix==='bfcache'&&engine==='chromium'){
        const cdp=await context.newCDPSession(p);
        await cdp.send('Page.enable');
        cdp.on('Page.backForwardCacheNotUsed',reason=>bfcacheReasons.push(reason));
      }
      p.on('pageerror',error=>errors.push({phase,url:p.url(),message:error.message}));
      p.on('request',req=>{if(req.isNavigationRequest()&&req.resourceType()==='document')nav.push(new URL(req.url()).pathname);});
      const waitList=()=>p.locator(selector).first().waitFor({state:'attached'});
      const snap=(target=null)=>p.evaluate(({selector,target})=>{
        const links=Array.from(document.querySelectorAll(selector));
        const el=links.find(e=>e.getAttribute('href')===target);
        const card=el?.closest('[data-product-shop] > *')??el;
        return {url:location.pathname+location.search,y:scrollY,height:document.documentElement.scrollHeight,
          ids:[...new Set(links.map(e=>Number(e.getAttribute('href').split('-').at(-1))+100))],targetY:card?.getBoundingClientRect().top??null,
          doc:window.__auditDoc?.id,pageshow:window.__auditPageShow};
      },{selector,target});
      const startHits=apiRequests.length;
      await p.goto(origin+'/catalog/chairs',{waitUntil:'domcontentloaded'}); await waitList();
      for(let i=1;i<s.n;i++){
        const count=i*12;
        await p.getByRole('button',{name:'Показать ещё',exact:true}).click();
        await p.waitForFunction(({selector,count})=>new Set(Array.from(document.querySelectorAll(selector),node=>node.getAttribute('href'))).size>count,{selector,count});
      }
      const raw=(await snap()).ids;
      const at=s.target==='first'?3:s.target==='last'?raw.length-4:Math.floor(raw.length/2);
      const target='/product/fixture-chair-'+(raw[at]-100);
      const link=p.locator(gt+' a[href="'+target+'"]').first();
      await link.evaluate(e=>e.scrollIntoView({block:'center',behavior:'instant'}));
      await p.waitForTimeout(100);
      const before=await snap(target);
      if(process.env.SHOTS==='1')await p.screenshot({path:join(output,tag+'-'+s.id+'-before.png')});
      let productBefore=null,productAfter=null,layoutFrames=null;
      phase='pdp'; phaseStart=Date.now();
      if(matrix==='bfcache') {
        // A real distinct document at the API origin, not a Router POP in the application.
        await p.goto('http://127.0.0.1:'+port+'/audit-other',{waitUntil:'load'});
      }else{
        await link.click();
        await p.waitForURL('**'+target);
        await p.locator('main h1').first().waitFor();
        if(matrix==='forward'){
          await p.waitForFunction(()=>document.documentElement.scrollHeight-innerHeight>220);
          await p.evaluate(()=>scrollTo({top:Math.min(800,document.documentElement.scrollHeight-innerHeight-20),behavior:'instant'}));
          await p.waitForTimeout(150);
          productBefore=await snap();
        }
      }
      // An existing listing response is intentionally aged for R04 API/facets,
      // without changing application time or switching customer context.
      if(matrix==='geometry'&&(s.asset==='api'||s.asset==='facets'))await p.waitForTimeout(16_000);
      const beforeHits=apiRequests.length;
      if(matrix==='geometry'&&s.asset==='layout') await p.evaluate(({ms,gt})=>{
        document.documentElement.style.overflowAnchor='none';
        addEventListener('popstate',()=>{
          setTimeout(()=>{
            const grid=document.querySelector(gt);
            if(!grid)return;
            const spacer=document.createElement('div');
            spacer.id='fixture-late-geometry';
            spacer.style.height='200px';
            spacer.setAttribute('aria-hidden','true');
            grid.before(spacer);
          },ms);
        },{once:true});
      },{ms:s.ms,gt});
      phase='return';phaseStart=Date.now();
      await p.goBack({waitUntil:'commit'});
      await p.waitForURL(u=>u.pathname==='/catalog/chairs');
      await waitList();
      let trustedCancel=null;
      if(matrix==='geometry'&&process.env.USER_CANCEL==='1'){
        await p.waitForTimeout(Math.min(250,Math.max(50,s.ms/2)));
        await p.mouse.wheel(0,-550);
        await p.waitForTimeout(100);
        trustedCancel=(await snap()).y;
      }
      await p.waitForTimeout(Math.max(1000,(s.ms??0)+350));
      const after=await snap(target);
      const afterHits=apiRequests.length;
      if(matrix==='forward'){
        if(s.asset==='layout') await p.evaluate((ms)=>{
          const style=document.createElement('style');
          style.id='fixture-clamp';
          style.textContent='html:has(#fixture-clamp), html:has(#fixture-clamp) body, html:has(#fixture-clamp) #root{height:100vh!important;max-height:100vh!important;min-height:0!important;overflow:hidden!important} html:has(#fixture-clamp) main{height:60px!important;min-height:0!important;overflow:hidden!important} html:has(#fixture-clamp) footer{display:none!important}';
          document.head.append(style);
          addEventListener('popstate',()=>{
            window.__layoutFrames=[];
            const start=performance.now();
            const sample=()=>{
              const el=document.documentElement;
              window.__layoutFrames.push({at:Math.round(performance.now()-start),height:el.scrollHeight,viewport:innerHeight,y:scrollY,clamp:style.isConnected});
              if(performance.now()-start<ms+200)requestAnimationFrame(sample);
            };
            requestAnimationFrame(sample);
            setTimeout(()=>style.remove(),ms);
          },{once:true});
        },s.ms);
        phase='forward';phaseStart=Date.now();
        await p.goForward({waitUntil:'commit'});
        await p.waitForURL('**'+target);
        await p.locator('main h1').first().waitFor();
        await p.waitForTimeout(Math.max(1000,(s.ms??0)+350));
        productAfter=await snap();
        if(s.asset==='layout')layoutFrames=await p.evaluate(()=>window.__layoutFrames??[]);
      }
      const anchorError=before.targetY===null||after.targetY===null?null:Math.abs(before.targetY-after.targetY);
      const productError=productBefore&&productAfter?Math.abs(productBefore.y-productAfter.y):null;
      const requestPaths=apiRequests.slice(beforeHits,afterHits).filter(x=>/\/products(?:\/filters)?$/.test(x.path)).map(x=>x.path+x.query);
      const initPages=apiRequests.slice(startHits,beforeHits).filter(x=>x.path.endsWith('/products')).map(x=>new URLSearchParams(x.query).get('page')??'1');
      const result={case:s.id,asset:s.asset,delay:s.ms,width,height,loadedBefore:before.ids.length,loadedAfter:after.ids.length,
        anchorError,productError,target,before,after,productBefore,productAfter,requestPaths,initPages,delayed,errors,nav,bfcacheReasons,layoutFrames,trustedCancel,layoutInjected:s.asset==='layout',
        bfcache:matrix==='bfcache'?after.doc===before.doc&&after.pageshow?.at(-1)?.persisted===true:undefined};
      rows.push(result);
      if(process.env.SHOTS==='1')await p.screenshot({path:join(output,tag+'-'+s.id+'-after.png')});
      console.log(JSON.stringify({case:s.id,before:before.ids.length,after:after.ids.length,anchorError,productError,
        actualDelays:delayed.length,requests:requestPaths.length,errors,bfcache:result.bfcache,bfcacheReasons:bfcacheReasons.map(x=>x.notRestoredExplanations),clamped:layoutFrames?.some(x=>x.clamp&&x.height<=x.viewport)}));
    }catch(error){rows.push({case:s.id,width,height,error:String(error),delayed,errors,nav});console.error(s.id,error);}
    finally{
      if(process.env.TRACES==='1')await context.tracing.stop({path:join(output,tag+'-'+s.id+'.trace.zip')});
      await context.unrouteAll({behavior:'wait'}); await context.close();
      save(tag+'.json',JSON.stringify({sha:process.env.A06_SHA,width,height,browser:browser.version(),matrix,rows},null,2));
    }
  }
  }
} finally {
  await browser?.close();
  try{process.kill(-server.pid,'SIGTERM')}catch{}
  api.closeAllConnections();
  await new Promise(r=>api.close(r));
}
