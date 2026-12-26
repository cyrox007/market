/*
 * Run against Vite with VITE_API_BASE_URL=/api/v1:
 * NODE_PATH=/path/to/playwright/node_modules node scripts/check-city-dialog-layout.mjs
 * Optional: CITY_TEST_ORIGIN, E2E_CHROMIUM_PATH, CITY_EVIDENCE_DIR, CITY_OBSERVE_ONLY=1 (baseline).
 */
import assert from 'node:assert/strict';
import { mkdir, writeFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { join } from 'node:path';

const { chromium } = createRequire(import.meta.url)('playwright');
const origin = new URL(process.env.CITY_TEST_ORIGIN || 'http://127.0.0.1:18583');
assert.ok(['127.0.0.1','localhost','[::1]'].includes(origin.hostname),'Isolated fixture only');
const fixture = new URL('/src/test/fixtures/city-dialog.html', origin).href;
const output = process.env.CITY_EVIDENCE_DIR;
const observationOnly = process.env.CITY_OBSERVE_ONLY === '1';
const longCity = 'ДемонстрационноеСверхдлинноенеразрывноеназвание'.repeat(4);
const id = '11a11111-2222-4333-8444-555555555555';
const locality = { externalId: id, name: longCity, label: `${longCity}, демонстрационный район` };
const regions = [{externalId:'1',name:'Демонстрационная область',label:'Демонстрационная область'}];
const acknowledge = (pause) => new Promise(resolve => setTimeout(resolve, pause));
const deferred = () => {
    let release;
    const pending = new Promise(resolve => { release = resolve; });
    return {pending, release};
};
const browser = await chromium.launch({executablePath:process.env.E2E_CHROMIUM_PATH});
const evidence = [];
try {
    for (const [width, height] of [[320,600],[390,844],[1440,900]]) {
        for (const scenario of ['detected','missing','failure']) {
            const context = await browser.newContext({viewport:{width,height}, permissions:['geolocation'],
                geolocation:{latitude:52.6,longitude:39.6}});
            try {
                await context.addInitScript(() => {
                    const shifts = window.cityShifts = [];
                    if (PerformanceObserver.supportedEntryTypes.includes('layout-shift')) {
                        new PerformanceObserver(list => {
                            for (const entry of list.getEntries()) if (!entry.hadRecentInput) {
                                shifts.push({value:entry.value, time:entry.startTime,
                                    nodes:entry.sources.map(source => ({
                                        node:source.node?.nodeName,
                                        inDialog:!!source.node?.closest?.('[role="dialog"]'),
                                        oldY:source.previousRect.y, newY:source.currentRect.y,
                                    }))});
                            }
                        }).observe({type:'layout-shift',buffered:true});
                    }
                    // The API and viewport are real browser flows; supply deterministic fixture coordinates.
                    navigator.geolocation.getCurrentPosition = (ok) => {
                        setTimeout(() => ok({coords:{latitude:52.6,longitude:39.6},timestamp:Date.now()}),300);
                    };
                });
                const directoryGate = deferred(), detectGate = deferred(), searchGate = deferred();
                await context.route('**/api/v1/**',async route=>{
                    const url = new URL(route.request().url());
                    if (url.pathname.endsWith('/localities/regions')) {
                        await directoryGate.pending;
                        return route.fulfill({json:{data:regions}});
                    }
                    if (url.pathname.endsWith('/localities/detect')) {
                        await detectGate.pending;
                        return route.fulfill({
                            status:scenario==='failure'?503:200,
                            json: scenario==='failure'?{message:'Fixture failure'}:{data:scenario==='detected'?[locality]:[]},
                        });
                    }
                    if (url.pathname.endsWith('/address-directory/localities')) {
                        await searchGate.pending;
                        return route.fulfill({json:{data:[locality]}});
                    }
                    if (url.pathname.endsWith('/'+id)) return route.fulfill({json:{data:locality,shippingLocation:null}});
                    return route.fulfill({status:404,json:{message:'Unexpected fixture request'}});
                });
                await context.route('**/*',route=>{
                    const url = new URL(route.request().url());
                    return url.origin===origin.origin?route.fallback():route.abort();
                });
                const page = await context.newPage();
                page.setDefaultTimeout(12000);
                const errors = [];
                page.on('pageerror',error=>errors.push(error.message));
                await context.addInitScript(() => localStorage.setItem('customer_locality_initial_attempt','1'));
                await page.goto(fixture);
                assert.equal(await page.getByRole('dialog',{name:'Выберите город доставки'}).count(),0,'Первый визит не блокирует интерфейс');
                await page.getByRole('button',{name:'Выбрать город'}).click();
                const dialog = page.getByRole('dialog',{name:'Выберите город доставки'});
                const search = dialog.getByRole('textbox',{name:'Населённый пункт'});
                await dialog.waitFor();
                const snapshot = () => dialog.evaluate(node => {
                    const bounds = selector => {
                        const rect = node.querySelector(selector).getBoundingClientRect();
                        return {x:rect.x,y:rect.y,width:rect.width,height:rect.height};
                    };
                    const later = [...node.querySelectorAll('button')].find(button=>button.textContent.trim()==='Выбрать позже');
                    const detect = [...node.querySelectorAll('button')].find(button=>/Определить|Определяем/.test(button.textContent));
                    const coords = element => { const {x,y,width,height} = element.getBoundingClientRect(); return {x,y,width,height}; };
                    return {
                        top:node.getBoundingClientRect().top, height:node.getBoundingClientRect().height,
                        title:bounds('h2'), input:bounds('input[aria-label="Населённый пункт"]'),
                        close:bounds('button[aria-label="Закрыть"]'),
                        later:coords(later), detect:coords(detect),
                        scrollWidth: node.scrollWidth, clientWidth: node.clientWidth,
                    };
                });
                const initial = await snapshot();
                await dialog.getByRole('button',{name:'Определить моё местоположение'}).click();
                await dialog.getByText('Координаты получены. Ищем ближайшие населённые пункты…',{exact:true}).waitFor();
                const pending = await snapshot();
                directoryGate.release();
                await dialog.getByRole('textbox',{name:'Регион'}).waitFor();
                const directoryReady = await snapshot();
                detectGate.release();
                const status = {detected:'Ближайшие населённые пункты. Подтвердите ваш:',
                    missing:'Координаты получены, но населённый пункт не найден. Используйте поиск.',
                    failure:'Координаты получены, но справочник недоступен. Попробуйте позже или используйте поиск.'}[scenario];
                await dialog.getByText(status,{exact:true}).waitFor();
                const resolved = await snapshot();
                const autoShifts = await page.evaluate(()=>window.cityShifts);
                await search.fill('Липецк');
                await dialog.getByText('Ищем населённые пункты…',{exact:true}).waitFor();
                const searchPending = await snapshot();
                await acknowledge(550);
                searchGate.release();
                const choice = dialog.getByRole('button',{name:longCity,exact:false});
                await choice.waitFor();
                const searchResolved = await snapshot();
                if (width===390 && scenario==='detected') {
                    await page.setViewportSize({width,height:330});
                    const shortDialog = await dialog.boundingBox();
                    assert.ok(shortDialog && shortDialog.y + shortDialog.height <= 330,'Окно должно помещаться в низкую видимую область');
                    await search.focus();
                    assert.equal(await search.evaluate(node=>document.activeElement===node),true);
                    await page.setViewportSize({width,height});
                }
                if (!observationOnly) {
                    for (const state of [pending,directoryReady,resolved,searchPending,searchResolved]) {
                        for (const key of ['title','input','later','close','detect']) {
                            assert.ok(Math.abs(state[key].x-initial[key].x)<=1, `${width} ${scenario} ${key}: x`);
                            assert.ok(Math.abs(state[key].y-initial[key].y)<=1, `${width} ${scenario} ${key}: y`);
                        }
                        assert.ok(state.scrollWidth<=state.clientWidth+1,`${width} ${scenario}: переполнение`);
                        assert.ok(state.detect.x+state.detect.width <= state.later.x || state.detect.y+state.detect.height <= state.later.y,`${width} ${scenario}: основные действия не перекрываются`);
                    }
                }
                if (output && scenario==='detected') {
                    await mkdir(output,{recursive:true});
                    await page.screenshot({path:join(output,`city-${width}.png`)});
                }
                await choice.click();
                await dialog.waitFor({state:'hidden'});
                assert.equal(await page.evaluate(()=>JSON.parse(localStorage.getItem('customer_locality')).locality.externalId),id);
                await page.reload();
                await acknowledge(1800);
                assert.equal(await dialog.count(),0,'При повторном посещении автодиалог не открывается');
                if (!observationOnly) {
                    await page.getByRole('button',{name:'Выбрать город'}).click();
                    await dialog.getByText('Текущий выбор:',{exact:false}).waitFor();
                    await dialog.getByRole('button',{name:'Выбрать позже'}).click();
                    await dialog.waitFor({state:'hidden'});
                }
                assert.deepEqual(errors,[]);
                evidence.push({width,height,scenario,initial,pending,directoryReady,resolved,searchPending,searchResolved,
                    automaticCls:autoShifts.reduce((sum,entry)=>sum+entry.value,0),autoShifts});
                console.log(`${width} ${scenario}: ${initial.title.y}→${resolved.title.y}; поле ${initial.input.y}→${resolved.input.y}; автоматический CLS ${evidence.at(-1).automaticCls.toFixed(5)}`);
            } finally { await context.close(); }
        }
    }
} finally {
    await browser.close();
    if (output) {
        await mkdir(output,{recursive:true});
        await writeFile(join(output,'city-dialog.json'),JSON.stringify(evidence,null,2));
    }
}
