@if(auth('web')->check())
@php
$presenceResources=[];
foreach(\Filament\Facades\Filament::getPanel('admin_sv')->getResources() as $resource){
 // Product/order records may be reachable directly without viewAny. This is static
 // route metadata only; the server still authorizes each object in the heartbeat.
 $recordResource=in_array($resource,[\App\Filament\Resources\Products\ProductResource::class,\App\Filament\Resources\Orders\OrderResource::class],true);
 if(!array_key_exists('index',$resource::getPages()) || (!$recordResource && !$resource::canViewAny())) continue;
 $presenceResources[]=['slug'=>$resource::getSlug(),'url'=>$resource::getUrl('index'),'product'=>str_ends_with($resource,'\\Products\\ProductResource'),'actions'=>array_keys($resource::getPages())];
}
// Filament pages (sync, integration tools etc.) are whitelisted on the server too.
$presencePages=[];
foreach(\Filament\Facades\Filament::getPanel('admin_sv')->getPages() as $page){
 if(!$page::canAccess()) continue;
 try { $presencePages[]=['slug'=>$page::getSlug(),'url'=>$page::getUrl()]; }
 catch(\Throwable $error) { /* Pages requiring route parameters are not tracked. */ }
}
@endphp
<script>
(()=>{
 if(window.__editingPresence)return;window.__editingPresence=true;
 const resources=@js($presenceResources).sort((a,b)=>new URL(b.url).pathname.length-new URL(a.url).pathname.length), pages=@js($presencePages), actorId=@js((string) auth('web')->id());
 const windowId=typeof crypto.randomUUID==='function'?crypto.randomUUID():
  'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g,c=>{const v=crypto.getRandomValues(new Uint8Array(1))[0]&15;return (c==='x'?v:(v&3)|8).toString(16);});
 let busy=false, pending=false, reported=false, pageActive=true, online=true, lastInteractionAt=Date.now(), expiryTimer, lastSignature=null, inspectionTimer, hooked=false;
 const requestTimeout=8000;
 function clearPresence(){clearTimeout(expiryTimer); document.querySelectorAll('[data-editing-presence]').forEach(e=>e.remove());}
 function active(){return online&&pageActive&&!document.hidden&&document.visibilityState!=='hidden'&&Date.now()-lastInteractionAt<=120000;}
 async function request(options){
  const controller=new AbortController();const timeout=setTimeout(()=>controller.abort(),requestTimeout);
  try {const response=await fetch(endpoint,{...options,signal:controller.signal});return {ok:response.ok,result:response.ok?await response.json():null};}
  finally{clearTimeout(timeout);}
 }
 const endpoint=@js(url('/office/editing-presence'));
 function target(url,editOnly=false){try{const path=new URL(url,location.href).pathname;for(const r of resources){const base=new URL(r.url).pathname;const tail=path.slice(base.length).match(/^\/([^/]+)(?:\/(edit|view|operator-edit))?$/);if(path.startsWith(base+'/')&&tail&&(!editOnly||['edit','operator-edit'].includes(tail[2]))&&!['create','import','sort'].includes(tail[1]))return {resource:r.slug,record:decodeURIComponent(tail[1])};}}catch{}return null;}
 function currentPage(){
  const path=new URL(location.href).pathname.replace(/\/+$/,'')||'/';
  if(path==='/office') return {kind:'dashboard'};
  for(const r of resources){
   const base=new URL(r.url,location.href).pathname.replace(/\/+$/,'');
   if(path===base) return {kind:'resource',resource:r.slug,action:'index'};
   if(!path.startsWith(base+'/'))continue;
   const tail=path.slice(base.length+1).split('/').map(decodeURIComponent);
   if(tail.length===1&&tail[0]==='create'&&(!r.actions||r.actions.includes('create'))) return {kind:'resource',resource:r.slug,action:'create'};
   if(tail.length===1&&!['create','import','sort'].includes(tail[0])&&(!r.actions||r.actions.includes('view'))) return {kind:'resource',resource:r.slug,action:'view',record:tail[0]};
   if(tail.length===2&&['edit','view','operator-edit'].includes(tail[1]))
    return {kind:'resource',resource:r.slug,action:tail[1]==='operator-edit'?'edit':tail[1],record:tail[0]};
  }
  for(const p of pages){if(path===(new URL(p.url,location.href).pathname.replace(/\/+$/,'')||'/')) return {kind:'page',slug:p.slug};}
  return {kind:'other'};
 }
 function release(){
  return request({method:'DELETE',credentials:'same-origin',keepalive:true,headers:{'Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]')?.content||''},body:JSON.stringify({window_id:windowId,actor_id:actorId})}).catch(()=>{});
 }
 function snapshot(){
  const rows=new Map(),editing=[],editingPage=target(location.href,true);if(editingPage)editing.push(editingPage);
  document.querySelectorAll('.fi-ta a[href]').forEach(a=>{const t=target(a.href);if(t&&rows.size<30)rows.set(t.resource+':'+t.record,{target:t,element:a.closest('tr')||a.parentElement,link:a});});
  for(const c of Livewire.all()){const component=c.$wire?c:c.__instance;const wire=component?.$wire||c;const name=String(component?.name||'');if(name.includes('relation-managers')&&!name.includes('product-variants-relation-manager'))continue;let actions;try{actions=wire.$get('mountedActions');}catch{continue;}
   if(!Array.isArray(actions))continue;
   for(const action of actions){const page=currentPage();
    if(action.name==='edit_contacts'&&page.kind==='resource'&&page.resource==='orders'&&page.record){editing.push({resource:'orders',record:page.record});continue;}
    if((action.name!=='edit'&&!(action.name==='editKitComposition'&&name.includes('product-variants-relation-manager')))||!action.context?.recordKey)continue;
    const resource=name.includes('product-variants-relation-manager')?resources.find(r=>r.product):resources.find(r=>location.pathname.startsWith(new URL(r.url).pathname));
    if(resource)editing.push({resource:resource.slug,record:String(action.context.recordKey)});
   }
  }
  // An open edit modal takes precedence over the underlying list or parent editor.
  const current=editing.length ? {kind:'resource',resource:editing.at(-1).resource,action:'edit',record:editing.at(-1).record} : currentPage();
  return {rows,editing,current,signature:JSON.stringify([location.href,current,editing,[...rows.keys()]])};
 }
 async function tick(){if(!window.Livewire)return;if(busy){pending=true;return;}busy=true;
  try {
   if(!active()){
    clearPresence();
    if(reported){reported=false;await release();}
    return;
   }
   const {rows,editing,current,signature}=snapshot(), sentAt=Date.now();
   lastSignature=signature;
   const response=await request({method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]')?.content||''},body:JSON.stringify({window_id:windowId,actor_id:actorId,targets:[...rows.values()].map(x=>x.target),editing:editing.slice(0,5),page:current})});
   if(!response.ok){clearPresence();return;}reported=true;const result=response.result;
   if(!active()){clearPresence();reported=false;await release();return;}
   if(signature!==snapshot().signature){clearPresence();pending=true;return;}
   clearPresence();
   // Не отображаем имена дольше максимального TTL, даже если опрос приостановлен.
   const ttl=Math.min(90,Number(result.ttl)||90)*1000;
   const remaining=ttl-(Date.now()-sentAt);
   if(remaining<=0)return;
   expiryTimer=setTimeout(clearPresence,remaining);
   const describe=(key)=>{const entry=result.presence?.[key]||{view:[],edit:result.records?.[key]||[]};return ['view','edit'].filter(mode=>entry[mode]?.length).map(mode=>{const names=entry[mode];return (mode==='edit'?'Редактирует: ':'Просматривает: ')+names.slice(0,3).join(', ')+(names.length>3?' и ещё '+(names.length-3):'');}).join(' · ');};
   for(const [key,{element,link}] of rows){
    const description=describe(key);
    const cell=element?.querySelector('td.fi-ta-cell-name')||link.closest('td');
    if(!description||!cell)continue;
    const badge=document.createElement('small');
    badge.dataset.editingPresence='1';
    badge.textContent=description;
    badge.style.cssText='display:block;color:#d97706;padding:0 1rem .5rem;font-size:.75rem;font-weight:500;letter-spacing:normal;text-transform:none;overflow-wrap:anywhere;white-space:normal';
    cell.append(badge);
   }
   if(current.kind==='resource'&&['view','edit'].includes(current.action)){
    const key=current.resource+':'+current.record,description=describe(key);
    if(description){const banner=document.createElement('div');banner.dataset.editingPresence='1';banner.setAttribute('role','status');
     const conflict=current.action==='edit'&&(result.presence?.[key]?.edit||result.records?.[key]||[]).length;
     banner.textContent=description+(conflict?'. Согласуйте изменения перед сохранением.':'');
     banner.style.cssText='padding:12px;background:#fff7ed;color:#92400e;border:1px solid #f59e0b;margin:8px';
     (document.querySelector('[role="dialog"] form')||document.querySelector('main'))?.prepend(banner);
    }
   }
  }catch{clearPresence();}finally{busy=false;if(pending){pending=false;setTimeout(tick,0);}}
 }
 // Livewire подтверждает завершение открытия/закрытия действий независимо от URL.
 function inspectAfterRender(){
  clearTimeout(inspectionTimer);inspectionTimer=setTimeout(()=>{
   if(!active()||!window.Livewire)return;
   try{if(snapshot().signature!==lastSignature){clearPresence();tick();}}catch{clearPresence();}
  },100);
 }
 function installHook(){
  if(hooked||typeof window.Livewire?.hook!=='function')return;
  hooked=true;
  window.Livewire.hook('commit',({succeed})=>{succeed(inspectAfterRender);});
 }
 installHook();
 document.addEventListener('livewire:init',installHook);
 const markInteraction=()=>{lastInteractionAt=Date.now();};
 document.addEventListener('pointerdown',markInteraction,{passive:true});
 document.addEventListener('keydown',event=>{markInteraction();if(event?.key==='Escape')setTimeout(tick,500);});
 document.addEventListener('scroll',markInteraction,{passive:true});
 document.addEventListener('visibilitychange',()=>{if(document.visibilityState!=='hidden')markInteraction();tick();});
 setInterval(tick,25000);
 document.addEventListener('livewire:navigated',()=>{clearPresence();markInteraction();tick();});
 window.addEventListener('modal-closed',inspectAfterRender);
 window.addEventListener('offline',()=>{online=false;clearPresence();});
 window.addEventListener('online',()=>{online=true;return tick();});
 document.addEventListener('click',()=>setTimeout(tick,500));
 setTimeout(tick,1000);
 window.addEventListener('pagehide',()=>{pageActive=false;clearPresence();reported=false;release();});
 window.addEventListener('pageshow',()=>{pageActive=true;markInteraction();tick();});
})();
</script>

@endif
