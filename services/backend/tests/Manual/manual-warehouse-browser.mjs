import assert from 'node:assert/strict';
import { mkdirSync } from 'node:fs';

export async function checkManualWarehouse(page, warehouseEdit, fixture) {
  const create = warehouseEdit.replace(/\/[^/]+\/edit$/, '/create');
  const context = await page.context().browser().newContext({
    storageState: await page.context().storageState(),
    viewport: {width: 1440, height: 1100},
    extraHTTPHeaders: {'X-Manual-Warehouse-Smoke': '1'},
  });
  const origin = new URL(create).origin;
  await context.route('**/*', route => new URL(route.request().url()).origin === origin ? route.continue() : route.abort());
  const form = await context.newPage();
  form.on('request', request => {
    if(request.method()==='POST' && new URL(request.url()).pathname.includes('/livewire/update')) {
      for(const component of request.postDataJSON()?.components??[]) {
        const updates=Object.fromEntries(Object.entries(component.updates??{}).filter(([key])=>
          /^data\.(?:manual_address(?:\.(?:number|latitude|longitude|confirmed|no_street))?|directory_(?:region|locality|street)|address_external_id|physical_site_id|address_pending)$/.test(key)));
        if(Object.keys(updates).length || component.calls?.some(call=>call.method==='create')) {
          console.log('MANUAL_WAREHOUSE_SYNTHETIC_UPDATES', updates, Object.keys(component.updates??{}), component.calls?.map(call=>call.method));
        }
      }
    }
  });

  const field = name => form.locator(`[id$=".${name}"]:visible`);
  const wireState = () => form.evaluate(() => {
    let element=document.querySelector('[id$=".address_pending"]');
    while(element && !element.hasAttribute('wire:id')) element=element.parentElement;
    if(!element) throw new Error('Warehouse Livewire component not found');
    const wire=window.Livewire.find(element.getAttribute('wire:id'));
    return JSON.parse(JSON.stringify({manual:wire.$get('data.manual_address'),pending:wire.$get('data.address_pending')}));
  });
  const typeAndBlur = async (name, value) => {
    const input=field(name);
    await input.fill('');
    await input.pressSequentially(value);
    await input.press('Tab');
    await form.waitForLoadState('networkidle');
  };

  const select = async (name, label) => {
    await form.locator(`div[x-load][x-data*="data.${name}"] .fi-select-input-btn:visible`).click();
    await form.getByRole('option', {name: label}).click();
    await form.waitForLoadState('networkidle');
  };
  const openAddress = async () => {
    await form.getByText('Адрес', {exact: true}).first().click();
    await form.getByText('Здания нет в справочнике', {exact:true}).waitFor();
  };
  const save = form.getByRole('button', {name: 'Сохранить', exact: true});
  const listPath = new URL(create).pathname.replace(/\/create$/, '');
  const screenshots = '/tmp/staff-notifications-browser';
  mkdirSync(screenshots, {recursive: true});
  try {
    await form.goto(create);
    await typeAndBlur('name','Тест склада без адреса');
    await openAddress();
    await field('address_pending').check();
    await form.waitForLoadState('networkidle');
    assert.equal((await wireState()).pending, true);
    assert.equal(fixture('pending-warehouse-state'), null);
    await save.click();
    await form.waitForURL(url=>url.pathname===listPath);
    const pending = fixture('pending-warehouse-state');
    assert.equal(pending.pending, true);
    assert.equal(pending.address, null);
    assert.equal(pending.pickup_enabled, false);
    assert.equal(pending.profile_count, 0);
    await form.goto(pending.edit);
    await openAddress();
    assert.equal(await field('address_pending').isChecked(), true);
    await form.screenshot({path:screenshots+'/pending-warehouse-reopened.png',fullPage:true,animations:'disabled'});
    await select('directory_region', /Тестовая область/);
    await select('directory_locality', /Тестовый город/);
    await select('directory_street', /Тестовая/);
    await select('address_external_id', /д. 12/);
    await save.click();
    await form.waitForURL(url=>url.pathname===listPath);
    const completed = fixture('pending-warehouse-state');
    assert.equal(completed.pending, false);
    assert.equal(completed.address, 'Тестовая область, Тестовый город, ул. Тестовая, д. 12');
    assert.equal(completed.pickup_enabled, false);
    console.log('PENDING_WAREHOUSE_BROWSER_PASS');
    await form.goto(create);
    await typeAndBlur('name','Тест ручного склада');
    await openAddress();
    await select('directory_region', /Тестовая область/);
    await select('directory_locality', /Тестовый город/);
    await select('directory_street', /Тестовая/);
    await form.getByText('Здания нет в справочнике', {exact:true}).click();
    await typeAndBlur('manual_address.number', '14Б');
    await typeAndBlur('manual_address.latitude', '51.1234567');
    await typeAndBlur('manual_address.longitude', '39.7654321');
    await field('manual_address.confirmed').check();
    await form.waitForLoadState('networkidle');
    const actual=await wireState();
    console.log('MANUAL_WAREHOUSE_SYNTHETIC_WIRE_STATE',actual);
    assert.equal(actual.manual.number,'14Б');
    assert.equal(Number(actual.manual.latitude),51.1234567);
    assert.equal(Number(actual.manual.longitude),39.7654321);
    assert.equal(actual.manual.confirmed,true);
    assert.equal(await field('manual_address.confirmed').isChecked(), true);
    assert.equal(await field('manual_address.number').inputValue(), '14Б');
    assert.equal(await field('manual_address.latitude').inputValue(), '51.1234567');
    assert.equal(await field('manual_address.longitude').inputValue(), '39.7654321');
    assert.equal(fixture('manual-warehouse-state'), null, 'no save before explicit submit');
    await form.screenshot({path: screenshots+'/manual-warehouse-before-save.png', fullPage: true, animations:'disabled'});
    await save.click();
    await form.waitForURL(url=>url.pathname===listPath);
    let state = fixture('manual-warehouse-state');
    const edit = state.edit;
    assert.equal(state.address, 'Тестовая область, Тестовый город, ул. Тестовая, д. 14Б');
    assert.equal(state.gar_guid, null);
    assert.equal(state.kladr_code, null);
    assert.equal(state.address_external_id, null);
    assert.equal(Number(state.latitude), 51.1234567);
    assert.equal(Number(state.longitude), 39.7654321);
    await form.goto(edit);
    await openAddress();
    await field('manual_address.number').waitFor();
    assert.equal(await field('manual_address.number').inputValue(), '14Б');
    await form.screenshot({path: screenshots+'/manual-warehouse-reopened.png', fullPage:true, animations:'disabled'});
    await save.click();
    await form.waitForURL(url=>url.pathname===listPath);
    assert.deepEqual(fixture('manual-warehouse-state'), state);
    await form.goto(edit);
    await openAddress();
    await select('address_external_id', /д. 12/);
    await form.getByText('Тестовая область, Тестовый город, ул. Тестовая, д. 12', {exact:true}).waitFor();
    await save.click();
    await form.waitForURL(url=>url.pathname===listPath);
    state = fixture('manual-warehouse-state');
    assert.equal(state.address_external_id, '9900100000000010001');
    assert.equal(state.kladr_code, '9900100000000010001');
    console.log('MANUAL_WAREHOUSE_BROWSER_PASS');

  } catch (error) {
    await form.screenshot({path:screenshots+'/manual-warehouse-error.png',fullPage:true,animations:'disabled'}).catch(()=>{});
    console.log('MANUAL_WAREHOUSE_BROWSER_FIELDS', await form.locator('input:visible,button[id]:visible').evaluateAll(nodes=>nodes.map(node=>node.id).filter(Boolean)));
    console.log('MANUAL_WAREHOUSE_BROWSER_PAGE', new URL(form.url()).pathname);
    console.log('MANUAL_WAREHOUSE_SYNTHETIC_WIRE_STATE', await wireState().catch(()=>null));
    throw error;
  } finally { await context.close(); }
}
