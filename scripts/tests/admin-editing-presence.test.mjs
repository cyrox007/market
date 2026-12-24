import test from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';
import { readFileSync } from 'node:fs';
import { randomUUID, randomFillSync } from 'node:crypto';
const source = readFileSync(new URL('../../services/backend/resources/views/filament/editing-presence.blade.php', import.meta.url),'utf8')
 .split('<script>')[1].split('</script>')[0]
 .replace('@js($presenceResources)',JSON.stringify([{slug:'products',url:'https://example.test/office/products',product:true},{slug:'orders',url:'https://example.test/office/orders',actions:['index','view','edit']}]))
 .replace('@js($presencePages)',JSON.stringify([{slug:'dashboard',url:'https://example.test/office'}]))
 .replace("@js((string) auth('web')->id())",'"17"')
 .replace("@js(url('/office/editing-presence'))",'"https://example.test/office/editing-presence"');
function setup(all,{randomUUIDAvailable=true,transport,remove=()=>{},timers=new Map(),tableRows=()=>[],append=()=>{}}={}) {
 let tick,time=Date.now();const requests=[];const events={},documentEvents={};
 const document={hidden:false,visibilityState:'visible',querySelectorAll:selector=>selector==='[data-editing-presence]'?[{remove}]:selector==='.fi-ta a[href]'?tableRows():[],querySelector:()=>null,createElement:()=>({dataset:{},style:{}}),addEventListener(name,fn){documentEvents[name]=fn;}};
 const context={URL,Map,Array,String,JSON,AbortController,Date:{now:()=>time},crypto:{ ...(randomUUIDAvailable ? {randomUUID} : {}), getRandomValues:randomFillSync },location:{href:'https://example.test/office/products/1/edit',pathname:'/office/products/1/edit'},
 document,
 setInterval(fn){tick=fn;},setTimeout(fn,delay){const id=Symbol();timers.set(id,{fn,delay});return id;},clearTimeout(id){timers.delete(id);},
 fetch:async(url,options)=>{requests.push({...JSON.parse(options.body),_method:options.method});return transport?transport(options):{ok:true,json:async()=>({records:{}})};},
 Livewire:{all},window:{Livewire:true,addEventListener(name,fn){events[name]=fn;}}};
 vm.runInNewContext(source,context);return {tick:()=>tick(),requests,events,documentEvents,document,location:context.location,advance:ms=>{time+=ms;},timers};
}
test('Livewire proxy exposes __instance object and nested offer edit uses $wire.$get',async()=>{
 const wire={$get(name){assert.equal(name,'mountedActions');return [{name:'edit',context:{recordKey:'25'}}];}};
 const t=setup(()=>[{__instance:{name:'app.filament.resources.products.relation-managers.product-variants-relation-manager',$wire:wire}}]);
 await t.tick();assert.equal(t.requests.length,1);assert.equal(t.requests[0].actor_id,'17');
 assert(t.requests[0].editing.some(x=>x.record==='25'&&x.resource==='products'));
 assert.equal(t.requests[0].page.record,'25');
 assert.equal(t.requests[0].page.action,'edit');
 t.events.pagehide();assert.equal(t.requests[1].actor_id,'17');
});
test('direct Livewire instance works and unexpected inspection errors cannot latch busy',async()=>{
 let fail=true;const t=setup(()=>{if(fail){fail=false;throw new Error('temporary component teardown');}return [{name:'products',$wire:{$get:()=>[]}}];});
 await t.tick();await t.tick();await t.tick();assert.equal(t.requests.length,2);
});

test('window heartbeat uses a valid UUID when randomUUID is unavailable on HTTP origins',async()=>{
 const t=setup(()=>[],{randomUUIDAvailable:false});
 await t.tick();
 assert.equal(t.requests.length,1);
 assert.match(t.requests[0].window_id,/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/);
});

test('heartbeat identifies the opened Filament resource and record without form contents',async()=>{
 const t=setup(()=>[]);
 await t.tick();
 assert.deepEqual(JSON.parse(JSON.stringify(t.requests[0].page)),{kind:'resource',resource:'products',action:'edit',record:'1'});
 assert.equal(t.requests[0]._method,'POST');
 assert(!('fields' in t.requests[0]));
});
test('hidden tab immediately releases presence and a visible tab resumes reporting',async()=>{
 const t=setup(()=>[]);
 await t.tick();assert.equal(t.requests.length,1);
 t.document.visibilityState='hidden';t.document.hidden=true;
 await t.tick();assert.equal(t.requests.length,2);assert.equal(t.requests[1]._method,'DELETE');
 await t.tick();assert.equal(t.requests.length,2);
 t.document.visibilityState='visible';t.document.hidden=false;
 t.documentEvents.visibilitychange();
 await t.tick();assert.equal(t.requests.at(-1)._method,'POST');
});
test('idle tab expires locally after two minutes, while interactions resume reporting',async()=>{
 const t=setup(()=>[]);
 await t.tick();
 t.advance(121000);
 await t.tick();assert.equal(t.requests.at(-1)._method,'DELETE');
 t.documentEvents.pointerdown();
 await t.tick();
 assert.equal(t.requests.at(-1)._method,'POST');
});
test('canonical view URL without /view suffix names the actual record; list stays index',async()=>{
 const t=setup(()=>[]);
 t.location.href='https://example.test/office/products/42';t.location.pathname='/office/products/42';
 await t.tick();
 assert.deepEqual(JSON.parse(JSON.stringify(t.requests[0].page)),{kind:'resource',resource:'products',action:'view',record:'42'});
 assert.equal(t.requests[0].editing.length,0);
 t.location.href='https://example.test/office/products';t.location.pathname='/office/products';
 await t.tick();assert.equal(t.requests[1].page.action,'index');assert.equal(t.requests[1].editing.length,0);
});

test('N03 target query selects ViewOrder, explicit edit remains edit',async()=>{
 const t=setup(()=>[]);
 t.location.href='https://example.test/office/orders/713?staff_notification=1';t.location.pathname='/office/orders/713';
 await t.tick();
 assert.deepEqual(JSON.parse(JSON.stringify(t.requests[0].page)),{kind:'resource',resource:'orders',action:'view',record:'713'});
 assert.deepEqual(JSON.parse(JSON.stringify(t.requests[0].editing)),[]);
 t.location.href='https://example.test/office/orders/713/edit';t.location.pathname='/office/orders/713/edit';
 await t.tick();
 assert.deepEqual(JSON.parse(JSON.stringify(t.requests[1].page)),{kind:'resource',resource:'orders',action:'edit',record:'713'});
 assert.deepEqual(JSON.parse(JSON.stringify(t.requests[1].editing)),[{resource:'orders',record:'713'}]);
});

test('contact action on the notification view reports editing until modal closes',async()=>{
 let actions=[];
 const t=setup(()=>[{name:'orders',$wire:{$get:()=>actions}}]);
 t.location.href='https://example.test/office/orders/713?staff_notification=1';t.location.pathname='/office/orders/713';
 actions=[{name:'edit_contacts'}];await t.tick();
 assert.equal(t.requests[0].page.action,'edit');assert.equal(t.requests[0].page.record,'713');
 actions=[];await t.tick();
 assert.equal(t.requests[1].page.action,'view');assert.equal(t.requests[1].editing.length,0);
});
test('timeout aborts stalled request, clears obsolete names, and next heartbeat works',async()=>{
 let attempts=0,removed=0;
 const t=setup(()=>[],{remove:()=>removed++,transport:({signal})=>{
  attempts++;if(attempts===1)return new Promise((resolve,reject)=>signal.addEventListener('abort',()=>reject(new Error('abort'))));
  return {ok:true,json:async()=>({records:{},ttl:90})};
 }});
 const first=t.tick();await t.tick();assert.equal(attempts,1);
 [...t.timers.values()].find(x=>x.delay===8000).fn();await first;
 assert(removed>0);await t.tick();assert.equal(attempts,2);
});
test('late response after closing a modal cannot restore the old state',async()=>{
 let actions=[{name:'edit_contacts'}],finish,removed=0;
 const t=setup(()=>[{name:'orders',$wire:{$get:()=>actions}}],{remove:()=>removed++,transport:()=>new Promise(resolve=>{finish=resolve;})});
 t.location.href='https://example.test/office/orders/713';t.location.pathname='/office/orders/713';
 const first=t.tick();actions=[];finish({ok:true,json:async()=>({records:{},ttl:90})});await first;
 assert(removed>0);assert([...t.timers.values()].some(x=>x.delay===0));
 const second=t.tick();finish({ok:true,json:async()=>({records:{},ttl:90})});await second;
 assert.equal(t.requests[1].page.action,'view');
});

test('network loss and authorization failure clear presentation and resume without overlap',async()=>{
 let mode='ok',removed=0;
 const t=setup(()=>[],{remove:()=>removed++,transport:()=>{
  if(mode==='network')throw new Error('offline');
  return {ok:mode==='ok',json:async()=>({records:{},ttl:90})};
 }});
 await t.tick();
 const ttl=[...t.timers.values()].find(x=>x.delay===90000);assert(ttl);
 const before=removed;ttl.fn();assert(removed>before);
 mode='network';await t.tick();const afterError=removed;assert(afterError>before);
 t.events.offline();await t.tick();assert.equal(t.requests.filter(x=>x._method==='POST').length,2);
 mode='unauthorized';await t.events.online();
 assert(removed>afterError);
 mode='ok';await t.tick();assert.equal(t.requests.filter(x=>x._method==='POST').length,4);
});

test('late response for a previous list cannot put names on reused table cells',async()=>{
 let id='1',finish,painted=0;
 const cell={append(){painted++;}},row={querySelector(){return cell;}};
 const t=setup(()=>[],{tableRows:()=>[{href:'https://example.test/office/products/'+id,closest:()=>row}],transport:()=>new Promise(resolve=>{finish=resolve;})});
 t.location.href='https://example.test/office/products';t.location.pathname='/office/products';
 const first=t.tick();id='2';finish({ok:true,json:async()=>({presence:{'products:1':{view:['Коллега'],edit:[]}},ttl:90})});await first;
 assert.equal(painted,0);
});

test('kit composition is edit only on the product variant relation manager and closes to parent',async()=>{
 let actions=[{name:'editKitComposition',context:{recordKey:'77'}}];
 const t=setup(()=>[{name:'app.filament.resources.products.relation-managers.product-variants-relation-manager',$wire:{$get:()=>actions}}]);
 await t.tick();
 assert.equal(t.requests[0].page.record,'77');assert.equal(t.requests[0].page.action,'edit');
 actions=[];await t.tick();assert.equal(t.requests[1].page.record,'1');
 const other=setup(()=>[{name:'unrelated-component',$wire:{$get:()=>[{name:'editKitComposition',context:{recordKey:'88'}}]}}]);
 await other.tick();assert.equal(other.requests[0].page.record,'1');
 assert(!other.requests[0].editing.some(x=>x.record==='88'));
});
