import assert from 'node:assert/strict';
import { mkdirSync } from 'node:fs';

const work = (day, opens='09:00', closes='18:00') => ({day,is_closed:false,intervals:[{opens,closes}]});
const closed = day => ({day,is_closed:true,intervals:[]});
const partial = [{day:5,is_closed:false,intervals:[{opens:'09:00',closes:'12:00'},{opens:'13:00',closes:'17:30'}]},closed(7)];
const sorted = rows => [...rows].sort((a,b)=>a.day-b.day);

export async function checkWeeklySchedule(page, warehouseUrl, storeUrl, fixture) {
  const errors = [];
  const origin = new URL(warehouseUrl).origin;
  assert.equal(new URL(storeUrl).origin,origin);
  const keepLocal = route => new URL(route.request().url()).origin === origin ? route.continue() : route.abort();
  await page.route('**/*',keepLocal);
  const onError = error => errors.push(error.message);
  page.on('pageerror', onError);
  const save = async () => {
    const result = page.waitForResponse(response => response.request().method()==='POST' &&
      new URL(response.url()).pathname.includes('/livewire/update') &&
      response.request().postDataJSON()?.components?.some(c=>c.calls?.some(call=>call.method==='save')));
    await page.getByRole('button',{name:'Сохранить',exact:true}).click();
    assert.equal((await result).status(),200);
  };
  const editor = () => page.locator('[data-weekly-schedule]');
  const row = day => editor().locator(`[data-weekday="${day}"]`);
  const status = day => row(day).locator('select');
  const interval = (day,index) => row(day).locator('[data-working-interval]').nth(index);
  const times = (day,index) => interval(day,index).locator('input[data-schedule-time]');
  async function checkValue(day, mode, ranges=[]) {
    await page.waitForFunction(({day,mode,ranges}) => {
      const row=document.querySelector(`[data-weekly-schedule] [data-weekday="${day}"]`);
      if(!row || row.querySelector('select')?.value!==mode) return false;
      if(mode!=='working') return true;
      const actual=Array.from(row.querySelectorAll('[data-working-interval]')).map(element=>Array.from(element.querySelectorAll('input[data-schedule-time]')).map(input=>input.value));
      return JSON.stringify(actual)===JSON.stringify(ranges);
    },{day,mode,ranges});
    assert.equal(await status(day).inputValue(),mode,`day ${day}`);
    if(mode==='working') {
      assert.equal(await row(day).locator('[data-working-interval]').count(),ranges.length);
      for(const [index,[opens,closes]] of ranges.entries()) {
        assert.equal(await times(day,index).nth(0).inputValue(),opens);
        assert.equal(await times(day,index).nth(1).inputValue(),closes);
      }
    }
  }
  const screenshots='/tmp/staff-notifications-browser';
  mkdirSync(screenshots,{recursive:true});
  await page.setViewportSize({width:1440,height:1100});
  await page.goto(warehouseUrl);
  await editor().waitFor({state:'visible'});
  assert.equal(await editor().locator('[data-weekday]').count(),7);
  await checkValue(1,'unknown');
  await checkValue(5,'working',[['09:00','12:00'],['13:00','17:30']]);
  await checkValue(7,'closed');
  assert.deepEqual(fixture('weekly-warehouse-state'),partial);
  await save();
  assert.deepEqual(fixture('weekly-warehouse-state'),partial,'unrelated save must not alter partial legacy schedule');
  await page.goto(warehouseUrl);
  await editor().getByRole('button',{name:'Пн–Пт рабочие, Сб–Вс выходные'}).click();
  for(let day=1;day<=5;day++) await checkValue(day,'working',[['09:00','18:00']]);
  await checkValue(6,'closed'); await checkValue(7,'closed');
  await times(5,0).nth(1).fill('12:00');
  await row(5).getByRole('button',{name:'+ Добавить интервал'}).click();
  await times(5,1).nth(0).fill('13:00');
  await times(5,1).nth(1).fill('17:00');
  const edited=[work(1),work(2),work(3),work(4),{day:5,is_closed:false,intervals:[{opens:'09:00',closes:'12:00'},{opens:'13:00',closes:'17:00'}]},closed(6),closed(7)];
  await save();
  assert.deepEqual(sorted(fixture('weekly-warehouse-state')),edited);
  await page.goto(warehouseUrl);
  await checkValue(5,'working',[['09:00','12:00'],['13:00','17:00']]);
  await checkValue(6,'closed');
  // The actual form must show the exact 24-hour HH:MM text under either
  // browser locale. A native time control previously clipped AM/PM.
  const storageState = await page.context().storageState();
  for (const locale of ['en-US','ru-RU']) {
    const context = await page.context().browser().newContext({locale,storageState,viewport:{width:1440,height:1100}});
    try {
      await context.route('**/*',keepLocal);
      const localePage = await context.newPage();
      await localePage.goto(warehouseUrl);
      const field = localePage.locator('[data-weekly-schedule]');
      await field.waitFor({state:'visible'});
      await localePage.waitForFunction(()=>document.querySelector('[data-weekday="5"] [data-working-interval] input[data-schedule-time]')?.value==='09:00');
      for (const width of [1440,390]) {
        await localePage.setViewportSize({width,height:width===1440?1100:900});
        const evidence = await field.locator('input[data-schedule-time]:visible').evaluateAll(inputs=>inputs.map(input=>{
          const css=getComputedStyle(input);
          const canvas=document.createElement('canvas');
          const ctx=canvas.getContext('2d');
          ctx.font=`${css.fontWeight} ${css.fontSize} ${css.fontFamily}`;
          return {value:input.value,type:input.type, fits:ctx.measureText(input.value).width<=input.clientWidth-parseFloat(css.paddingLeft)-parseFloat(css.paddingRight)+1};
        }));
        assert.equal(evidence.length,14,`${locale}/${width}: visible template + six working intervals`);
        assert.ok(evidence.every(({value,type,fits})=>type==='text' && /^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/.test(value) && fits),JSON.stringify({locale,width,evidence}));
        assert.ok(evidence.some(({value})=>value==='18:00'));
        await field.screenshot({path:`${screenshots}/weekly-schedule-${locale}-${width}.png`,animations:'disabled'});
        console.log(`WEEKLY_SCHEDULE_24H_PASS ${locale} ${width}`);
      }
    } finally { await context.close(); }
  }
  // Explicit inclusive holiday range adds to the form without saving;
  // the existing shortened day must survive untouched.
  const special = {date:'2027-01-02',is_closed:false,intervals:[{opens:'10:00',closes:'14:00'}]};
  const holidayClosed = date=>({date,is_closed:true,intervals:[]});
  const sortedDates = rows=>[...rows].sort((a,b)=>a.date.localeCompare(b.date));
  const openRange = async (from,until) => {
    await page.getByRole('button',{name:'Закрыть на период',exact:true}).click();
    const modal = page.locator('.fi-modal-window:visible').last();
    await modal.getByText('Закрыть на период',{exact:true}).waitFor();
    const dates = modal.locator('input[type=date]');
    assert.equal(await dates.count(),2);
    await dates.nth(0).fill(from);
    await dates.nth(1).fill(until);
    return modal;
  };
  await page.goto(warehouseUrl);
  assert.deepEqual(fixture('holiday-warehouse-state'),[special]);
  const range = await openRange('2027-01-01','2027-01-03');
  await range.screenshot({path:`${screenshots}/holiday-period-1440.png`,animations:'disabled'});
  await page.setViewportSize({width:390,height:900});
  await range.screenshot({path:`${screenshots}/holiday-period-390.png`,animations:'disabled'});
  await page.setViewportSize({width:1440,height:1100});
  await range.getByRole('button',{name:'Добавить закрытые дни'}).click();
  await page.getByText('Добавлено закрытых дней: 2',{exact:true}).waitFor();
  await page.getByText('Уже заданные даты сохранены: 1.',{exact:false}).waitFor();
  await page.getByText('03.01.2027 — Закрыто',{exact:true}).waitFor();
  assert.deepEqual(fixture('holiday-warehouse-state'),[special],'action must not save the form');
  await save();
  assert.deepEqual(sortedDates(fixture('holiday-warehouse-state')),[holidayClosed('2027-01-01'),special,holidayClosed('2027-01-03')]);
  await page.goto(warehouseUrl);
  const closedException = page.locator('.fi-fo-repeater-item').filter({has:page.getByText('03.01.2027 — Закрыто',{exact:true})});
  const itemKey = await closedException.getAttribute('wire:key');
  assert.ok(itemKey,'exception row must have a stable Livewire key');
  // The label changes from «Закрыто» to «Особые часы» when the toggle
  // changes. Keep targeting the same actual repeater item by its key.
  const exception = page.locator(`.fi-fo-repeater-item[wire\\:key=${JSON.stringify(itemKey)}]`);
  await exception.getByText('03.01.2027 — Закрыто',{exact:true}).click();
  const toggle = exception.getByRole('switch');
  assert.equal(await toggle.getAttribute('aria-checked'),'true');
  await toggle.click();
  await page.waitForFunction(key=>Array.from(document.querySelectorAll('.fi-fo-repeater-item')).find(row=>row.getAttribute('wire:key')===key)?.querySelector('[role=switch]')?.getAttribute('aria-checked')==='false',itemKey);
  await exception.getByRole('button',{name:'Добавить интервал',exact:true}).click();
  await exception.locator('input[placeholder="09:00"]').fill('11:00');
  await exception.locator('input[placeholder="18:00"]').fill('15:00');
  await save();
  assert.deepEqual(sortedDates(fixture('holiday-warehouse-state')),[holidayClosed('2027-01-01'),special,{date:'2027-01-03',is_closed:false,intervals:[{opens:'11:00',closes:'15:00'}]}]);
  console.log('HOLIDAY_RANGE_BROWSER_PASS inclusive open range, preserved special date, no autosave, explicit saved and individual correction');
  await page.goto(storeUrl);
  await editor().waitFor({state:'visible'});
  for(let day=1;day<=7;day++) await checkValue(day,'unknown');
  await save();
  assert.equal(fixture('weekly-store-state'),null,'untouched unknown must stay null');
  await page.goto(storeUrl);
  const opens = editor().locator('input[id$="template-open"]');
  await opens.fill('');
  await opens.pressSequentially('1000');
  assert.equal(await opens.inputValue(),'10:00','numeric keyboard digits must insert colon');
  await editor().locator('input[id$="template-close"]').fill('16:00');
  await editor().getByRole('button',{name:'Всю неделю'}).click();
  await status(3).selectOption('unknown');
  await checkValue(3,'unknown');
  await save();
  assert.deepEqual(sorted(fixture('weekly-store-state')),[1,2,4,5,6,7].map(day=>work(day,'10:00','16:00')));
  await page.goto(storeUrl);
  await checkValue(3,'unknown');
  await checkValue(4,'working',[['10:00','16:00']]);
  await editor().screenshot({path:`${screenshots}/weekly-store-1440.png`,animations:'disabled'});
  // Native Filament exception Repeater already serialized an empty list
  // as [] on ordinary saves in base f77c7754. Weekly unknown stays null
  // (strictly asserted above); capture the exact stored exception state.
  const persistedEmptyExceptions = fixture('holiday-store-state');
  assert.deepEqual(persistedEmptyExceptions,[]);
  const storeRange = await openRange('2026-12-31','2027-01-01');
  await storeRange.getByRole('button',{name:'Добавить закрытые дни'}).click();
  await page.getByText('Добавлено закрытых дней: 2',{exact:true}).waitFor();
  assert.deepEqual(fixture('holiday-store-state'),persistedEmptyExceptions,'range click must not save the form');
  await save();
  assert.deepEqual(sortedDates(fixture('holiday-store-state')),[holidayClosed('2026-12-31'),holidayClosed('2027-01-01')]);
  await page.goto(storeUrl);
  await page.getByText('31.12.2026 — Закрыто',{exact:true}).waitFor();
  console.log('HOLIDAY_RANGE_STORE_BROWSER_PASS cross-year range survives reopening');
  // Real Filament warehouse list: select only two physical records. The bulk
  // operation persists immediately, retaining each warehouse's existing dates.
  const bulkBefore = fixture('bulk-warehouse-state');
  assert.equal(new URL(bulkBefore.url).origin,origin);
  assert.deepEqual(bulkBefore.records.map(record=>record.name),[
    'Тестовый склад (график)','Тестовый склад (массовый 2)','Тестовый склад (массовый 3)',
  ]);
  assert.deepEqual(sortedDates(bulkBefore.records[0].exceptions),[
    holidayClosed('2027-01-01'),special,{date:'2027-01-03',is_closed:false,intervals:[{opens:'11:00',closes:'15:00'}]},
  ]);
  assert.deepEqual(bulkBefore.records[1].exceptions,[
    {date:'2027-01-02',is_closed:false,intervals:[{opens:'08:00',closes:'13:00'}]},
  ]);
  assert.equal(bulkBefore.records[2].exceptions,null);
  assert.equal(bulkBefore.records[2].timezone,null);
  assert.equal(bulkBefore.records[2].weekly,null);
  assert.equal(bulkBefore.records[1].timezone,'Asia/Yekaterinburg');
  // Legacy blank timezone is visible as Moscow without mutating persisted state.
  await page.goto(bulkBefore.records[2].edit);
  const tz = page.getByLabel('Часовой пояс самовывоза').and(page.locator('select[id="form.pickup_timezone"]'));
  // Filament uses form.* for HTML id and data.* for the Livewire model.
  await tz.waitFor({state:'visible'});
  assert.equal(await tz.inputValue(),'Europe/Moscow');
  assert.equal((await tz.locator('option:checked').textContent()).trim(),'Москва (UTC+3)');
  for(const width of [1440,390]) {
    await page.setViewportSize({width,height:width===1440?1100:900});
    await tz.scrollIntoViewIfNeeded();
    await page.screenshot({path:`${screenshots}/pickup-timezone-${width}.png`,animations:'disabled'});
  }
  await page.setViewportSize({width:1440,height:1100});
  assert.deepEqual(fixture('bulk-warehouse-state'),bulkBefore,'opening legacy record must not write a timezone');

  const bulkButton = 'Закрыть выбранные склады на период';
  const selectedBox = id=>page.locator(`input.fi-ta-record-checkbox[value=${JSON.stringify(id)}]`);
  const selectWarehouses = async (selected=[0,1]) => {
    await page.goto(bulkBefore.url);
    for (const [index,record] of bulkBefore.records.entries()) {
      const checkbox = selectedBox(record.id);
      await checkbox.waitFor({state:'visible'});
      if(selected.includes(index)) await checkbox.check();
      assert.equal(await checkbox.isChecked(),selected.includes(index),record.name);
    }
  };
  const openBulkRange = async (from,until,selected=[0,1]) => {
    await selectWarehouses(selected);
    await page.getByRole('button',{name:bulkButton,exact:true}).click();
    const modal = page.locator('.fi-modal-window:visible').last();
    await modal.getByText(bulkButton,{exact:true}).waitFor();
    await modal.getByText(new RegExp(`Выбрано складов: ${selected.length}\\.`)).waitFor();
    const dates=modal.locator('input[type=date]');
    assert.equal(await dates.count(),2);
    await dates.nth(0).fill(from);
    await dates.nth(1).fill(until);
    assert.equal(await dates.nth(0).inputValue(),from);
    assert.equal(await dates.nth(1).inputValue(),until);
    return modal;
  };
  const submitBulk = async modal => {
    const result = page.waitForResponse(response=>response.request().method()==='POST' &&
      new URL(response.url()).pathname.includes('/livewire/update') &&
      response.request().postDataJSON()?.components?.some(c=>c.calls?.some(call=>call.method==='callMountedAction')));
    await modal.getByRole('button',{name:'Закрыть выбранные склады',exact:true}).click();
    assert.equal((await result).status(),200);
    await modal.waitFor({state:'hidden'});
  };
  const expectedBulk = (previous,added) => ({
    ...previous,
    records:previous.records.map((record,index)=>index<2 ? {
      ...record,exceptions:sortedDates([...record.exceptions,...added[index].map(holidayClosed)]),
    } : record),
  });
  const normalizeBulk = state=>({
    ...state,
    records:state.records.map(record=>({...record,exceptions:record.exceptions===null?null:sortedDates(record.exceptions)})),
  });
  const bulkFirst = await openBulkRange('2027-01-02','2027-01-04');
  await bulkFirst.screenshot({path:`${screenshots}/bulk-holiday-period-1440.png`,animations:'disabled'});
  await page.setViewportSize({width:390,height:900});
  await bulkFirst.screenshot({path:`${screenshots}/bulk-holiday-period-390.png`,animations:'disabled'});
  await page.setViewportSize({width:1440,height:1100});
  assert.deepEqual(fixture('bulk-warehouse-state'),bulkBefore,'opening modal must not change persisted state');
  await submitBulk(bulkFirst);
  const afterFirst=expectedBulk(bulkBefore,[['2027-01-04'],['2027-01-03','2027-01-04']]);
  assert.deepEqual(normalizeBulk(fixture('bulk-warehouse-state')),normalizeBulk(afterFirst),
    'bulk closure saved immediately for both selected warehouses only; preserve existing dates, hours and store');
  const repeated = await openBulkRange('2027-01-03','2027-01-05');
  await submitBulk(repeated);
  const afterRepeated=expectedBulk(afterFirst,[['2027-01-05'],['2027-01-05']]);
  assert.deepEqual(normalizeBulk(fixture('bulk-warehouse-state')),normalizeBulk(afterRepeated),
    'overlapping range preserves prior dates and only fills the new missing date');
  await page.goto(bulkBefore.url);
  assert.deepEqual(normalizeBulk(fixture('bulk-warehouse-state')),normalizeBulk(afterRepeated));
  console.log('BULK_HOLIDAY_RANGE_BROWSER_PASS two selected physical warehouses, immediate inclusive save, existing special days preserved, overlapping ranges, unselected unaffected');
  const legacyRange=await openBulkRange('2027-01-02','2027-01-04',[2]);
  assert.deepEqual(normalizeBulk(fixture('bulk-warehouse-state')),normalizeBulk(afterRepeated));
  await submitBulk(legacyRange);
  const afterDefault=normalizeBulk(fixture('bulk-warehouse-state'));
  assert.deepEqual(afterDefault,normalizeBulk({...afterRepeated,records:afterRepeated.records.map((record,index)=>index!==2?record:{...record,timezone:'Europe/Moscow',exceptions:['2027-01-02','2027-01-03','2027-01-04'].map(holidayClosed)})}));
  console.log('PICKUP_MOSCOW_DEFAULT_BROWSER_PASS legacy blank restored only on explicit closure, non-Moscow preserved, unknown weekly stays null');
  assert.deepEqual(errors,[],'weekly editor browser errors');
  page.off('pageerror',onError);
  await page.unroute('**/*',keepLocal);
  console.log('WEEKLY_SCHEDULE_BROWSER_PASS fixed weekdays, one-click working week, breaks, unchanged partial/unknown, persistence and store sharing');
}
