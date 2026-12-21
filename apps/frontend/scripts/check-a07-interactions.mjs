import assert from 'node:assert/strict';

export async function checkInteractions(browser,origin,port) {
  const results=[];
  async function check(name, run, viewport={width:1366,height:650}) {
    if(process.env.A07_ONLY_INTERACTION && !name.includes(process.env.A07_ONLY_INTERACTION)) return;
    const context=await browser.newContext({viewport,reducedMotion:'reduce'});
    await context.route(/^https?:\/\/(?!127\.0\.0\.1(?::|\/))/,r=>r.abort());
    await context.route(/^http:\/\/127\.0\.0\.1:\d+\/api\/v1(?:\/|$)/,async r=>{
      const u=new URL(r.request().url());
      if(Number(u.port)===port)return r.continue();
      await r.fulfill({response:await r.fetch({url:'http://127.0.0.1:'+port+u.pathname+u.search})});
    });
    await context.addInitScript(()=>{
      localStorage.setItem('region_first_visit_modal_shown','true');
      localStorage.setItem('cookie_consent_v1','accepted');
    });
    const page=await context.newPage();
    page.setDefaultTimeout(7500);
    const errors=[];
    page.on('pageerror',e=>errors.push(e.message));
    try {
      const result=await run(page);
      assert.deepEqual(errors,[]);
      results.push({name,passed:true,result});
      console.log('PASS', name, JSON.stringify(result));
    } catch (error) {
      results.push({name,passed:false,error:String(error),url:page.url(),errors});
      console.error('FAIL',name,page.url(),String(error));
    } finally {await context.close();}
  }

  const shop='main [data-product-shop]';
  const product=shop+' a[href^="/product/fixture-chair-"]';
  const go=async(p,path)=>{
    const response=await p.goto(origin+path,{waitUntil:'domcontentloaded'});
    assert.equal(response?.status(),200);
    await ready(p);
  };
  const ready=p=>p.waitForFunction(()=>performance.getEntriesByName('storefront-route-ready').length>0);
  const links=p=>p.locator(product);
  const filter=p=>p.getByRole('button',{name:/^Фильтры/}).first();
  const back=async(p,where)=>{await p.goBack();await p.waitForURL('**'+where);await links(p).first().waitFor();};
  const noOverflow=p=>p.evaluate(()=>document.documentElement.scrollWidth<=document.documentElement.clientWidth);

  await check('Главная → каталог → товар → назад, Tab/Enter, подгрузка и позиция', async p=>{
    await go(p,'/');
    const homeLink=p.locator('main .swiper-slide-active a[href="/catalog"]').first();
    await homeLink.focus();
    await p.keyboard.press('Tab');
    await p.keyboard.press('Shift+Tab');
    assert(await homeLink.evaluate(el=>el===document.activeElement));
    await p.keyboard.press('Enter');
    await p.waitForURL('**/catalog');
    const categories=p.getByRole('region',{name:'Категории каталога'});
    const category=categories.locator('a[href="/catalog/chairs"]');
    await category.scrollIntoViewIfNeeded();
    await category.press('Enter');
    await p.waitForURL(url=>url.pathname==='/catalog/chairs');
    await links(p).first().waitFor();
    const count=()=>links(p).evaluateAll(els=>new Set(els.map(e=>e.getAttribute('href'))).size);
    const counts=[await count()];
    for(let i=0;i<2;i++){
      await p.getByRole('button',{name:'Показать ещё',exact:true}).click();
      await p.waitForFunction(({sel,n})=>new Set([...document.querySelectorAll(sel)].map(e=>e.getAttribute('href'))).size>n,{sel:product,n:counts.at(-1)});
      counts.push(await count());
    }
    const allHrefs=await links(p).evaluateAll(els=>[...new Set(els.map(e=>e.getAttribute('href')))]);
    const href=allHrefs[counts[0]];
    const card=p.locator(`main [data-product-shop] a[href="${href}"]`).first();
    await card.evaluate(e=>e.scrollIntoView({block:'center',behavior:'instant'}));
    const y=await card.evaluate(e=>e.getBoundingClientRect().top);
    const savedLocation=new URL(p.url());
    const locationBefore=savedLocation.pathname+savedLocation.search;
    await card.click();
    await p.waitForURL('**'+href);
    await back(p,locationBefore);
    await p.waitForFunction(({sel,n})=>new Set([...document.querySelectorAll(sel)].map(e=>e.getAttribute('href'))).size===n,{sel:product,n:counts.at(-1)});
    const restored=()=>p.locator(`main [data-product-shop] a[href="${href}"]`).first().evaluate(e=>e.getBoundingClientRect().top);
    await p.waitForFunction(({href,y})=>{
      const e=document.querySelector(`main [data-product-shop] a[href="${href}"]`);
      return e&&Math.abs(e.getBoundingClientRect().top-y)<11;
    },{href,y});
    assert(await noOverflow(p));
    return {counts,href,locationBefore,delta:Math.abs(await restored()-y)};
  });

  await check('Поиск → карточка → назад',async p=>{
    await go(p,'/search?q=стул');
    const card=links(p).first();
    const href=await card.getAttribute('href');
    await card.click();
    await p.waitForURL('**'+href);
    await back(p,'/search?q=%D1%81%D1%82%D1%83%D0%BB');
    assert.equal(await links(p).first().getAttribute('href'),href);
    return {href};
  });

  await check('Выбор варианта, корзина, количество, переход в оформление',async p=>{
    await go(p,'/product/fixture-variable');
    const option=p.getByRole('combobox',{name:'Цвет:'});
    await option.selectOption('oak');
    await p.waitForURL(u=>u.searchParams.get('variant')==='901');
    await p.waitForFunction(()=>[...document.querySelectorAll('main select')].some(e=>e.value==='oak'));
    assert.equal(await option.inputValue(),'oak');
    await go(p,'/product/fixture-regular');
    const added=p.waitForResponse(r=>r.request().method()==='POST'&&/\/cart$/.test(new URL(r.url()).pathname));
    await p.getByRole('button',{name:'Добавить в корзину',exact:true}).click();
    assert.equal((await added).status(),200);
    await p.getByRole('link',{name:'Перейти в корзину'}).click();
    const panel=p.getByRole('dialog',{name:/корзина/i});
    await panel.waitFor();
    const changed=p.waitForResponse(r=>r.request().method()==='PUT'&&/\/cart\/1$/.test(new URL(r.url()).pathname));
    await panel.getByRole('button',{name:'Увеличить количество'}).click();
    assert.equal((await changed).status(),200);
    await panel.getByRole('button',{name:'Перейти к оформлению'}).click();
    await p.waitForURL('**/checkout');
    assert(await noOverflow(p));
    return {variant:'901',added:'POST 200',quantity:'PUT 200',checkout:new URL(p.url()).pathname};
  });

  await check('Сортировка, фильтры и мобильная шторка',async p=>{
    await go(p,'/catalog/chairs');
    const sort=p.getByRole('button',{name:'По популярности',exact:true}).first();
    await sort.click();
    const sortDialog=p.getByRole('dialog');
    await sortDialog.waitFor();
    await sortDialog.getByText(/сначала дешевле|по возрастанию цены|сначала недорогие/i).first().click();
    await p.waitForURL(url=>url.searchParams.has('sort'));
    await filter(p).click();
    const filters=p.getByRole('dialog',{name:'Фильтры',exact:true});
    await filters.waitFor();
    const discount=filters.getByText('По акции',{exact:true}).first();
    await discount.click();
    const apply=filters.getByRole('button',{name:/применить|показать/i}).first();
    await apply.click();
    await p.waitForURL(url=>url.searchParams.get('on_sale')==='1');
    assert(await noOverflow(p));
    return {sort:true,filter:true,url:p.url()};
  },{width:390,height:844});

  await check('Регион: открытие шторки, выбор населённого пункта',async p=>{
    await go(p,'/product/fixture-regular');
    await p.getByRole('button',{name:/Выберите город/}).first().click();
    const dialog=p.getByRole('dialog',{name:'Выберите город доставки'});
    await dialog.getByRole('button',{name:'Сахалинская область',exact:true}).click();
    await dialog.getByRole('textbox',{name:'Населённый пункт'}).fill('Александровск');
    await dialog.getByRole('button',{name:/Александровск-Сахалинский/}).click();
    await dialog.waitFor({state:'hidden'});
    await p.getByRole('button',{name:/Александровск-Сахалинский/}).first().waitFor();
    assert(await noOverflow(p));
    return {location:'Александровск-Сахалинский'};
  });

  await check('Карусель категорий: края, стрелки и плавное изменение 960–1600',async p=>{
    await go(p,'/');
    const swiper=p.locator('.category-carousel');
    await p.locator('.category-carousel.swiper-initialized .swiper-slide').first().waitFor();
    const firstAndLast=()=>swiper.evaluate(e=>{
      const slides=[...e.querySelectorAll('.swiper-slide')];
      const promo=document.querySelector('.storefront-promo-board').getBoundingClientRect();
      return {first:slides[0].getBoundingClientRect().left,last:slides.at(-1).getBoundingClientRect().right,
        expectedLeft:promo.left,expectedRight:promo.right,overflow:document.documentElement.scrollWidth-document.documentElement.clientWidth};
    });
    const initial=await firstAndLast();
    assert(Math.abs(initial.first-initial.expectedLeft)<2,JSON.stringify(initial));
    const next=p.getByRole('button',{name:'Следующие категории'});
    const prev=p.getByRole('button',{name:'Предыдущие категории'});
    for(let i=0;i<20&&await next.count();i++){
      await next.click();
      await p.waitForFunction(()=>!document.querySelector('.category-carousel').swiper.animating,null,{timeout:4500});
    }
    const end=await firstAndLast();
    assert(Math.abs(end.last-end.expectedRight)<2,JSON.stringify(end));
    for(let i=0;i<20&&await prev.count();i++){
      await prev.click();
      await p.waitForFunction(()=>!document.querySelector('.category-carousel').swiper.animating,null,{timeout:4500});
    }
    const samples=[];
    for(const width of [...new Set([979,980,1239,1240,1439,1440,1441,...Array.from({length:129},(_,i)=>960+5*i)])].sort((a,b)=>a-b)){
      await p.setViewportSize({width,height:650});
      // Force layout at every width, then verify Swiper's responsive update at checkpoints.
      assert(await noOverflow(p),`horizontal overflow at ${width}`);
      if([960,979,980,1024,1280,1366,1440,1600].includes(width)){
        await p.waitForFunction(()=>{const a=document.querySelector('.category-carousel .swiper-slide');
          const b=document.querySelector('.storefront-promo-board');
          return Math.abs(a.getBoundingClientRect().left-b.getBoundingClientRect().left)<2;});
        samples.push({width,...await firstAndLast()});
      }
    }
    return {initial,end,samples};
  });

  await check('Геометрия до гидратации: карусель и промо в SSR',async p=>{
    // Block external modules only; inline React SSR stream completion remains allowed.
    await p.route('**/assets/*.js',r=>r.abort());
    const response=await p.goto(origin+'/',{waitUntil:'load'});
    assert.equal(response.status(),200);
    await p.waitForFunction(()=>document.querySelector('.storefront-promo-board')?.getBoundingClientRect().height>0);
    const geometry=await p.evaluate(()=>{
      const a=document.querySelector('.category-carousel .swiper-slide').getBoundingClientRect();
      const b=document.querySelector('.storefront-promo-board').getBoundingClientRect();
      return {categoryX:a.left,mainX:b.left,heroHeight:b.height,initialized:!!document.querySelector('.category-carousel.swiper-initialized'),
        routeHydrated:performance.getEntriesByName('storefront-route-ready').length>0};
    });
    assert.equal(geometry.initialized,false);
    assert.equal(geometry.routeHydrated,false);
    assert(geometry.heroHeight>300);
    assert(Math.abs(geometry.categoryX-geometry.mainX)<2);
    return geometry;
  },{width:1366,height:650});
  return results;
}
