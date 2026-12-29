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
          /^data\.(?:manual_address(?:\.(?:number|latitude|longitude|confirmed|no_street))?|directory_(?:region|locality|street)|address_external_id|physical_site_id)$/.test(key)));
        if(Object.keys(updates).length || component.calls?.some(call=>call.method==='create')) {
          console.log('MANUAL_WAREHOUSE_SYNTHETIC_UPDATES', updates, Object.keys(component.updates??{}), component.calls?.map(call=>call.method));
        }
      }
    }
  });

  const field = name => form.locator(`[id$=".${name}"]:visible`);
  const wireState = () => form.evaluate(() => {
    let element=document.querySelector('[id$=".manual_address.number"]');
    while(element && !element.hasAttribute('wire:id')) element=element.parentElement;
    if(!element) throw new Error('Warehouse Livewire component not found');
    const wire=window.Livewire.find(element.getAttribute('wire:id'));
    return JSON.parse(JSON.stringify({manual:wire.$get('data.manual_address')}));
  });
  const waitUpdate = key => form.waitForResponse(response => {
    if (response.request().method() !== 'POST' || !new URL(response.url()).pathname.includes('/livewire/update')) return false;
    return response.request().postDataJSON()?.components?.some(component => Object.hasOwn(component.updates??{},key));
  });
  const settleUpdate = async response => {
    const received = await response;
    assert.equal(received.status(),200);
    await received.finished();
    await form.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));
  };
  const typeAndBlur = async (name, value) => {
    const input=field(name);
    await input.fill('');
    await input.pressSequentially(value);
    assert.equal(await input.inputValue(),value,'keyboard input '+name);
    const response = name.startsWith('manual_address.') ? waitUpdate('data.'+name) : null;
    await input.press('Tab');
    if(response) await settleUpdate(response);
  };

  const select = async (name, label) => {
    await form.locator(`div[x-load][x-data*="data.${name}"] .fi-select-input-btn:visible`).click();
    const response = waitUpdate('data.'+name);
    await form.getByRole('option', {name: label}).click();
    await settleUpdate(response);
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
    await typeAndBlur('name','Тест ручного склада');
    const pendingUpdate = waitUpdate('data.address_pending');
    await field('address_pending').check();
    await settleUpdate(pendingUpdate);
    await save.click();
    await form.waitForURL(url=>url.pathname===listPath);
    const pending = fixture('manual-warehouse-state');
    assert.equal(pending.pending, true);
    assert.equal(pending.address, null);
    assert.equal(pending.pickup_enabled, false);
    await form.goto(pending.edit);
    assert.equal(await field('address_pending').isChecked(), true);
    await openAddress();
    await select('directory_region', /Тестовая область/);
    await select('directory_locality', /Тестовый город/);
    await select('directory_street', /Тестовая/);
    await form.getByText('Здания нет в справочнике', {exact:true}).click();
    await typeAndBlur('manual_address.number', '14Б');
    await typeAndBlur('manual_address.latitude', '51.1234567');
    await typeAndBlur('manual_address.longitude', '39.7654321');
    const confirmUpdate=waitUpdate('data.manual_address.confirmed');
    await field('manual_address.confirmed').check();
    await settleUpdate(confirmUpdate);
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
    assert.deepEqual(fixture('manual-warehouse-state'), pending, 'no save before explicit submit');
    await form.screenshot({path: screenshots+'/manual-warehouse-before-save.png', fullPage: true, animations:'disabled'});
    await save.click();
    await form.waitForURL(url=>url.pathname===listPath);
    let state = fixture('manual-warehouse-state');
    const edit = state.edit;
    assert.equal(edit, pending.edit);
    assert.equal(state.pending, false);
    assert.equal(state.pickup_enabled, false);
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
    assert.equal(fixture('manual-warehouse-mysql-json-order'), true);
    const reordered = fixture('manual-warehouse-state');
    assert.deepEqual(reordered, state, 'only JSON object key order changed');
    assert.notDeepEqual(Object.keys(reordered.address_snapshot.manualSelection), Object.keys(state.address_snapshot.manualSelection));
    await form.goto(edit);
    await field('pickup_enabled').click();
    await form.getByRole('button', {name: 'Пн–Пт рабочие, Сб–Вс выходные'}).click();
    await save.click(); // Do not open the address tab or re-confirm the saved point.
    await form.waitForURL(url=>url.pathname===listPath);
    const afterSchedule=fixture('manual-warehouse-state');
    assert.equal(afterSchedule.pickup_enabled, true);
    assert.equal(afterSchedule.pickup_opening_hours.length, 7);
    assert.deepEqual(afterSchedule.address_snapshot, reordered.address_snapshot);
    assert.equal(afterSchedule.address,reordered.address);
    assert.equal(afterSchedule.latitude,reordered.latitude);
    assert.equal(afterSchedule.longitude,reordered.longitude);
    console.log('MANUAL_WAREHOUSE_UNRELATED_SAVE_PASS');
    await form.goto(edit);
    await openAddress();
    await select('address_external_id', /д. 12/);
    await form.getByText('Тестовая область, Тестовый город, ул. Тестовая, д. 12', {exact:true}).waitFor();
    await save.click();
    await form.waitForURL(url=>url.pathname===listPath);
    state = fixture('manual-warehouse-state');
    assert.equal(state.address_external_id, '9900100000000010001');
    assert.equal(state.kladr_code, '9900100000000010001');
    console.log('PENDING_TO_MANUAL_WAREHOUSE_BROWSER_PASS');
    console.log('MANUAL_WAREHOUSE_BROWSER_PASS');

  } catch (error) {
    await form.screenshot({path:screenshots+'/manual-warehouse-error.png',fullPage:true,animations:'disabled'}).catch(()=>{});
    console.log('MANUAL_WAREHOUSE_BROWSER_FIELDS', await form.locator('input:visible,button[id]:visible').evaluateAll(nodes=>nodes.map(node=>node.id).filter(Boolean)));
    console.log('MANUAL_WAREHOUSE_BROWSER_PAGE', new URL(form.url()).pathname);
    console.log('MANUAL_WAREHOUSE_SYNTHETIC_WIRE_STATE', await wireState().catch(()=>null));
    throw error;
  } finally { await context.close(); }
}
