import assert from 'node:assert/strict';
import { readFileSync, writeFileSync, existsSync } from 'node:fs';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE);
assert.equal(process.env.STAFF_INBOX_HTTP_PROFILE,'1');
const origin='http://127.0.0.1:19847';
const fixture=JSON.parse(readFileSync(process.argv[2],'utf8'));
const output=process.argv[3], traceFile=process.env.STAFF_R05_TRACE;
const expected=fixture.expected;
const now=()=>Number(process.hrtime.bigint());
const pause=ms=>new Promise(r=>setTimeout(r,ms));
const browserInstances=[];
const results=[];
const failures=[];

function readTrace() {
    if (!existsSync(traceFile)) return [];
    return readFileSync(traceFile,'utf8').trim().split('\n').filter(Boolean).flatMap(line=>{
        try { return [JSON.parse(line)]; } catch { return []; }
    });
}
function safeReason(reason) {
    return /^net::ERR_[A-Z_]{1,60}$/.test(reason??'')?reason:'other';
}
async function browserStaff(actor,index) {
    // Separate real Chromium instances; each has one foreground page.
    const browser=await chromium.launch({executablePath:process.env.CHROME_BIN});
    browserInstances.push(browser);
    const context=await browser.newContext({viewport:{width:1440,height:950}});
    const equal=actor.cookie.indexOf('=');
    await context.addCookies([{name:actor.cookie.slice(0,equal),value:actor.cookie.slice(equal+1),url:origin,httpOnly:true,sameSite:'Lax'}]);
    const page=await context.newPage();
    const records=[],requests=new Map(),reads=[];
    const result={index,purpose:index<4?'concurrent-poll':'explicit-close-probe',nav:{},polls:records,diagnostics:{network:[],errors:[]}};
    results.push(result);
    const safePath=url=>{
        const parsed=new URL(url);
        return parsed.origin===origin?parsed.pathname:'external';
    };
    const push=(list,value)=>{list.push(value);if(list.length>40)list.shift();};
    page.on('console',message=>{
        if (!['error','warning'].includes(message.type())) return;
        const text=message.text();
        const category=/Alpine Expression Error/i.test(text)?'alpine':/Livewire/i.test(text)?'livewire':
            /SyntaxError/i.test(text)?'syntax':/ReferenceError|is not defined/i.test(text)?'reference':
            /Failed to load resource/i.test(text)?'resource':'other';
        push(result.diagnostics.errors,{kind:message.type(),category});
    });
    page.on('pageerror',error=>push(result.diagnostics.errors,{kind:'pageerror',category:error.name}));
    page.on('response',response=>{
        if(response.status()>=400) push(result.diagnostics.network,{path:safePath(response.url()),status:response.status(),type:response.request().resourceType()});
    });
    page.on('requestfailed',request=>push(result.diagnostics.network,{path:safePath(request.url()),failure:safeReason(request.failure()?.errorText),type:request.resourceType()}));
    const readiness=()=>page.evaluate(()=>{
        const root=document.querySelector('[data-unread-endpoint]');
        const state=root&&window.Alpine?.$data(root);
        return {root:Boolean(root),alpine:Boolean(window.Alpine),livewire:Boolean(window.Livewire),visibility:document.visibilityState,
            ready:document.readyState,badge:document.querySelector('[data-testid=staff-notifications-count]')?.textContent?.trim()??null,
            count:state?.count??null,interval:state?.interval!=null,request:Boolean(state?.request),blocked:state?.blocked??null,
            scripts:Array.from(document.scripts).filter(s=>s.src).map(s=>{const u=new URL(s.src);return u.origin===location.origin?u.pathname:'external';}).slice(0,30)};
    }).catch(()=>({unavailable:true}));
    let seq=0, controlled=false;
    await page.route('**/office/staff-notifications/unread',async route=>{
        const tag='browser-'+index+'-poll-'+(++seq);
        const item={tag,controlled,start_ns:now()};
        records.push(item);
        requests.set(route.request(),item);
        await route.continue({headers:{...await route.request().allHeaders(),'X-Staff-R05-Request':tag}});
    });
    const target='/office/products/'+fixture.product+'/edit';
    await page.route('**'+target,async route=>{
        await route.continue({headers:{...await route.request().allHeaders(),'X-Staff-R05-Request':'browser-'+index+'-nav'}});
    });
    page.on('response',response=>{
        const item=requests.get(response.request());
        if (!item) return;
        item.status=response.status();
        item.finish_ns=now();
        if (item.status===200) reads.push(response.json().then(body=>{
            item.count=body.count;
            assert.equal(body.count,expected,'Changed exact ACL count in browser response.');
        },()=>{item.bodyUnavailable=true;}));
    });
    page.on('requestfailed',request=>{
        const item=requests.get(request);
        if (!item) return;
        item.failure=safeReason(request.failure()?.errorText);
        item.finish_ns=now();
    });
    const started=now();
    const nav=await page.goto(origin+target,{waitUntil:'domcontentloaded',timeout:90000}); // measurement, not an app timeout
    result.nav={start_ns:started,finish_ns:now(),status:nav?.status(),path:new URL(page.url()).pathname};
    assert.equal(result.nav.status,200);
    assert.equal(result.nav.path,target,'Expected authenticated real admin page, not login.');
    await page.bringToFront();
    try {
        await page.waitForFunction(count=>{
            const pageRoot=document.querySelector('[data-unread-endpoint]');
            const state=pageRoot&&window.Alpine?.$data(pageRoot);
            return document.visibilityState==='visible' && state?.interval!=null
                && state.request===null && state.count===count;
        },expected,{timeout:90000,polling:50});
    } catch(error) {
        result.diagnostics.readiness=await readiness();
        throw error;
    }
    result.diagnostics.readiness=await readiness();
    result.nav.ready_ns=now();
    return {page,result,records,reads,activate:()=>{controlled=true;}};
}
async function waitForTrace(tags, phase, limitMs) {
    const until=Date.now()+limitMs;
    do {
        const trace=readTrace();
        if(tags.every(tag=>trace.some(t=>t.tag===tag&&t.phase===phase))) return true;
        await pause(250);
    } while(Date.now()<until);
    return false;
}
try {
    const active=await Promise.all(fixture.actors.slice(0,4).map(browserStaff));
    // Invoke the exact component method called by its real 30s interval.
    // No fake clock, stub response or timeout manipulation.
    for(const entry of active) {
        await entry.page.waitForFunction(()=>{
            const root=document.querySelector('[data-unread-endpoint]');
            const state=root&&window.Alpine?.$data(root);
            return document.visibilityState==='visible' && state?.interval!=null && state.request===null;
        },undefined,{timeout:90000,polling:50});
        entry.activate();
    }
    await Promise.all(active.map(async entry=>{
        const started=now();
        const state=await entry.page.evaluate(async()=>{
            const root=document.querySelector('[data-unread-endpoint]');
            const alpine=window.Alpine.$data(root);
            await alpine.refreshBadge();
            return {count:alpine.count, request:alpine.request!==null, visible:document.visibilityState, blocked:alpine.blocked};
        });
        entry.result.pollMethod={start_ns:started,finish_ns:now(),state};
        assert.equal(state.count,expected,'Badge must retain exact prior count on transport failure.');
        assert.equal(state.request,false);
        assert.equal(state.visible,'visible');
        assert.equal(state.blocked,null);
    }));
    for(const entry of active) {
        await Promise.all(entry.reads);
        assert(entry.records.some(row=>row.controlled),'Actual browser polling request absent.');
    }

    // Separate actual disconnect probe: the normal application method
    // starts a real HTTP fetch; close the browser tab while the PHP handler
    // is executing. This is not a fabricated timeout or a natural 8s abort.
    const controlledTags=active.flatMap(entry=>entry.records.map(row=>row.tag));
    await Promise.all(browserInstances.map(instance=>instance.close()));
    const drained=await waitForTrace(controlledTags,'shutdown',90000);
    if (!drained) {
        results.push({purpose:'concurrent-cleanup',shutdownBeforeProbe:false});
        throw new Error('Concurrent PHP workers did not finish within the observation bound; explicit close probe not isolated.');
    } else {
        const probe=await browserStaff(fixture.actors[0],4);
        probe.activate();
        await probe.page.evaluate(()=>{
            const root=document.querySelector('[data-unread-endpoint]');
            void window.Alpine.$data(root).refreshBadge();
        });
        const deadline=Date.now()+15000;
        while(!probe.records.some(row=>row.controlled)&&Date.now()<deadline) await pause(25);
        const item=probe.records.find(row=>row.controlled);
        assert(item,'Explicit disconnect probe did not dispatch an actual request.');
        assert(await waitForTrace([item.tag],'start',15000),'Server never began explicit disconnect probe.');
        const closeRequested=now();
        await probe.page.close();
        probe.result.explicitClose={tag:item.tag,requested_ns:closeRequested,completed_ns:now()};
    }
} catch(error) {
    failures.push({name:error.name,message:String(error.message).slice(0,250)});
} finally {
    await Promise.all(browserInstances.map(b=>b.close().catch(()=>{})));
}
// A cancelled browser fetch can leave PHP executing after the browser stops
// waiting. Correlate monotonic timestamps with the real PHP worker trace.
const wanted=results.flatMap(x=>x.polls??[]).map(x=>x.tag);
const until=Date.now()+90000;
let trace=[];
do {
    trace=readTrace();
    if(wanted.every(tag=>trace.some(t=>t.tag===tag&&t.phase==='shutdown')))break;
    await pause(500);
} while(Date.now()<until);
const report={scope:'actual Chromium authenticated Filament; four independent foreground browser processes, real refreshBadge method and unchanged production 8s timeout; separate explicit tab-close probe after PHP trace start',expected,results,failures,
    server:wanted.map(tag=>({tag,trace:trace.filter(t=>t.tag===tag)}))};
for(const one of report.server) {
    const client=results.flatMap(x=>x.polls??[]).find(x=>x.tag===one.tag);
    const closed=results.find(x=>x.explicitClose?.tag===one.tag)?.explicitClose;
    const handled=one.trace.find(x=>x.phase==='handled');
    one.handler_after_client_finish_ms=handled&&client.finish_ns?Math.max(0,(handled.handle_finish_ns-client.finish_ns)/1e6):null;
    one.explicit_close=closed??null;
    one.handler_after_explicit_close_ms=handled&&closed?Math.max(0,(handled.handle_finish_ns-closed.requested_ns)/1e6):null;
    one.shutdown_observed=one.trace.some(t=>t.phase==='shutdown');
}
writeFileSync(output,JSON.stringify(report,null,2)+'\n');
console.log(JSON.stringify(report));
assert.deepEqual(failures,[],'Browser harness or auth/ACL assertion failed.');
