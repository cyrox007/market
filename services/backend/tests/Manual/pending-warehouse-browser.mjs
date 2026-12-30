import assert from 'node:assert/strict';
import { mkdirSync } from 'node:fs';

export async function checkPendingWarehouse(page, warehouseEdit, fixture) {
  const create = warehouseEdit.replace(/\/[^/]+\/edit$/, '/create');
  const listPath = new URL(create).pathname.replace(/\/create$/, '');
  const context = await page.context().browser().newContext({
    storageState: await page.context().storageState(),
    viewport:{width:1440,height:1100},
    extraHTTPHeaders:{'X-Manual-Warehouse-Smoke':'1'},
  });
  const origin=new URL(create).origin;
  await context.route('**/*', route=>new URL(route.request().url()).origin===origin ? route.continue() : route.abort());
  const form=await context.newPage();
  const field=name=>form.locator(`[id$=".${name}"]:visible`);
  const select=async(name,label)=>{
    await form.locator(`div[x-load][x-data*="data.${name}"] .fi-select-input-btn:visible`).click();
    await form.getByRole('option',{name:label}).click();
    await form.waitForLoadState('networkidle');
  };
  const wirePending=()=>form.evaluate(()=>{
    let element=document.querySelector('[id$=".address_pending"]');
    while(element && !element.hasAttribute('wire:id')) element=element.parentElement;
    return window.Livewire.find(element.getAttribute('wire:id')).$get('data.address_pending');
  });
  const save=form.getByRole('button',{name:'Сохранить',exact:true});
  const screenshots='/tmp/staff-notifications-browser';
  mkdirSync(screenshots,{recursive:true});
  try {
    await form.goto(create);
    await field('name').pressSequentially('Тест склада без адреса');
    await field('name').press('Tab');
    await field('address_pending').check();
    await form.waitForLoadState('networkidle');
    assert.equal(await wirePending(),true);
    assert.equal(fixture('pending-warehouse-state'),null);
    await form.screenshot({path:screenshots+'/pending-warehouse-before-save.png',fullPage:true,animations:'disabled'});
    await save.click();
    await form.waitForURL(url=>url.pathname===listPath);
    const pending=fixture('pending-warehouse-state');
    assert.equal(pending.pending,true);
    assert.equal(pending.address,null);
    assert.equal(pending.pickup_enabled,false);
    assert.equal(pending.profile_count,0);
    await form.goto(pending.edit);
    assert.equal(await field('address_pending').isChecked(),true);
    await form.screenshot({path:screenshots+'/pending-warehouse-reopened.png',fullPage:true,animations:'disabled'});
    console.log('PENDING_WAREHOUSE_CREATED_REOPENED_PASS');
    await form.getByText('Адрес',{exact:true}).first().click();
    await select('directory_region',/Тестовая область/);
    await select('directory_locality',/Тестовый город/);
    await select('directory_street',/Тестовая/);
    await select('address_external_id',/д. 12/);
    await save.click();
    await form.waitForURL(url=>url.pathname===listPath);
    const completed=fixture('pending-warehouse-state');
    assert.equal(completed.pending,false);
    assert.equal(completed.address,'Тестовая область, Тестовый город, ул. Тестовая, д. 12');
    assert.equal(completed.pickup_enabled,false);
    console.log('PENDING_WAREHOUSE_BROWSER_PASS');
  } catch(error) {
    await form.screenshot({path:screenshots+'/pending-warehouse-error.png',fullPage:true,animations:'disabled'}).catch(()=>{});
    console.log('PENDING_WAREHOUSE_SYNTHETIC_STATE',await wirePending().catch(()=>null));
    throw error;
  } finally { await context.close(); }
}
