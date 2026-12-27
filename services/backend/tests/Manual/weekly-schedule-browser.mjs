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
  const times = (day,index) => interval(day,index).locator('input[type=time]');
  async function checkValue(day, mode, ranges=[]) {
    await page.waitForFunction(({day,mode,ranges}) => {
      const row=document.querySelector(`[data-weekly-schedule] [data-weekday="${day}"]`);
      if(!row || row.querySelector('select')?.value!==mode) return false;
      if(mode!=='working') return true;
      const actual=Array.from(row.querySelectorAll('[data-working-interval]')).map(element=>Array.from(element.querySelectorAll('input[type=time]')).map(input=>input.value));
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
  await editor().screenshot({path:`${screenshots}/weekly-schedule-1440.png`,animations:'disabled'});
  await page.setViewportSize({width:390,height:900});
  await editor().scrollIntoViewIfNeeded();
  await editor().screenshot({path:`${screenshots}/weekly-schedule-390.png`,animations:'disabled'});
  await page.setViewportSize({width:1440,height:1100});
  await page.goto(storeUrl);
  await editor().waitFor({state:'visible'});
  for(let day=1;day<=7;day++) await checkValue(day,'unknown');
  await save();
  assert.equal(fixture('weekly-store-state'),null,'untouched unknown must stay null');
  await page.goto(storeUrl);
  await editor().locator('input[id$="template-open"]').fill('10:00');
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
  assert.deepEqual(errors,[],'weekly editor browser errors');
  page.off('pageerror',onError);
  await page.unroute('**/*',keepLocal);
  console.log('WEEKLY_SCHEDULE_BROWSER_PASS fixed weekdays, one-click working week, breaks, unchanged partial/unknown, persistence and store sharing');
}
