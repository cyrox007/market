import { runInNewContext } from 'node:vm';
import { describe, expect, it, vi } from 'vitest';
import { MARKET_PWA_CACHE_PREFIX, manifest, offlineHtml, workerSource } from '../build/market-pwa';

function fixture(enabled=true) {
  const handlers: Record<string,(e:any)=>void> = {};
  const entries = new Map<string,Map<string,Response>>();
  entries.set('unrelated-application',new Map());
  entries.set(MARKET_PWA_CACHE_PREFIX+'old',new Map());
  const put=vi.fn(async (key:string,response:Response)=>{entries.get(MARKET_PWA_CACHE_PREFIX+'new')!.set(key,response);});
  const cache={put,match:async (key:string)=>entries.get(MARKET_PWA_CACHE_PREFIX+'new')?.get(key)?.clone()};
  const caches={open:vi.fn(async (name:string)=>{if(!entries.has(name))entries.set(name,new Map());return cache;}),keys:async()=>[...entries.keys()],delete:vi.fn(async(name:string)=>entries.delete(name))};
  const network=vi.fn(async(_req:unknown,_options:unknown)=>new Response('synthetic private data'));
  const postMessage=vi.fn();
  const self={location:{origin:'https://store.example.test'},addEventListener:(name:string,handler:(e:any)=>void)=>{handlers[name]=handler;},clients:{claim:vi.fn(async()=>{}),get:vi.fn(async()=>({postMessage})),openWindow:vi.fn(async()=>null)},registration:{unregister:vi.fn(async()=>true),showNotification:vi.fn(async()=>{})}};
  runInNewContext(workerSource(enabled,'new',['/assets/main-AbCdEf12.js']),{self,caches,fetch:network,URL,Response});
  const lifecycle=async (name:string)=>{let promise:Promise<unknown>|undefined;handlers[name]?.({waitUntil:(value:Promise<unknown>)=>{promise=value;}});await promise;};
  const request=(path:string,mode='navigate',method='GET')=>{let response:Promise<Response>|undefined;const req={url:new URL(path,self.location.origin).href,method,mode,destination:mode==='cors'?'':'document'};handlers.fetch?.({request:req,clientId:'synthetic-page',respondWith:(value:Promise<Response>)=>{response=value;}});return response;};
  return {entries,put,caches,network,self,lifecycle,request,handlers,postMessage};
}

describe('Market PWA worker: only a static offline document',()=>{
  it('uses the root manifest without customer or offer context',()=>{
    expect(manifest).toMatchObject({id:'/',start_url:'/',scope:'/',display:'standalone'});
    expect(manifest.icons.map(icon=>icon.sizes)).toEqual(['192x192','512x512','512x512']);
    expect(offlineHtml).not.toContain('localStorage');
  });
  it('never stores navigation/API/private data, and preserves unrelated caches',async()=>{
    const f=fixture(); await f.lifecycle('install'); await f.lifecycle('activate');
    expect(f.put).toHaveBeenCalledTimes(1); expect([...f.entries.keys()]).toEqual(['unrelated-application',MARKET_PWA_CACHE_PREFIX+'new']);
    for (const path of ['/account','/checkout','/cart','/search?q=synthetic-secret','/offer/synthetic-token','/product/test?offer=777','/api/v1/auth/user','/office/orders/77']) {
      const response=await f.request(path,path.startsWith('/api')?'cors':'navigate'); expect(await response?.text()).toBe('synthetic private data');
    }
    expect(f.network).toHaveBeenCalledTimes(8); for(const call of f.network.mock.calls)expect(call[1]).toEqual({cache:'no-store'});
    const keys=[...f.entries.get(MARKET_PWA_CACHE_PREFIX+'new')!.keys()]; expect(keys).toEqual(['https://store.example.test/__market_pwa_offline__/new.html']);
    expect(f.put).toHaveBeenCalledTimes(1);
    expect(f.request('/assets/main-AbCdEf12.js','cors')).toBeUndefined(); // ordinary browser cache only
    expect(f.request('/api/v1/orders','cors','POST')).toBeUndefined();
    expect(f.request('https://other.example.test/api','cors')).toBeUndefined();
  });
  it('uses the identical generic page only for failed storefront navigation, never API or admin',async()=>{
    const f=fixture(); await f.lifecycle('install'); f.network.mockRejectedValue(new Error('offline'));
    for (const path of ['/','/pickup','/pickup/','/payment','/guarantee','/suppliers','/requisites','/account','/orders/123','/checkout','/offer/synthetic-token','/product/test?offer=777']) {
      const response=await f.request(path); expect(response?.status).toBe(503); expect(await response?.text()).toBe(offlineHtml);
      expect(response?.headers.get('Cache-Control')).toBe('no-store');
    }
    await expect(f.request('/api/v1/orders','cors')).rejects.toThrow('offline');
    expect(f.postMessage).toHaveBeenCalledExactlyOnceWith({type:'MARKET_PWA_NETWORK_UNAVAILABLE'});
    await expect(f.request('/office/orders/123')).rejects.toThrow('offline');
    await expect(f.request('/pickup-other')).rejects.toThrow('offline');
    await expect(f.request('/pickup/unknown')).rejects.toThrow('offline');
    await expect(f.request('/unknown-public-route')).rejects.toThrow('offline');
    expect(f.put).toHaveBeenCalledTimes(1);
  });
  it('shows only neutral notification data and opens a same-origin opaque action, never a payload URL', async()=>{
    const f=fixture();
    const fire=async(name:string,event:Record<string,unknown>)=>{let response:Promise<unknown>|undefined;f.handlers[name]({...event,waitUntil:(value:Promise<unknown>)=>{response=value;}});await response;};
    await fire('push',{data:{json:()=>({v:1,action:'opaque123=',body:'PRIVATE ORDER',url:'https://evil.example.test'})}});
    expect(f.self.registration.showNotification).toHaveBeenCalledExactlyOnceWith('Светофор мебели',{body:'Есть новое уведомление о заказе. Откройте личный кабинет.',icon:'/pwa-icon-192.png',data:{marketPushAction:'opaque123='}});
    await fire('push',{data:{json:()=>({v:1,action:'https://evil.example.test'})}});
    expect(f.self.registration.showNotification).toHaveBeenCalledTimes(1);
    const close=vi.fn(); await fire('notificationclick',{notification:{data:{marketPushAction:'opaque123='},close}});
    expect(close).toHaveBeenCalledOnce();expect(f.self.clients.openWindow).toHaveBeenCalledExactlyOnceWith('https://store.example.test/account#market-push=opaque123%3D');
    expect(f.put).not.toHaveBeenCalled();expect(f.network).not.toHaveBeenCalled();
  });
  it('does not force update activation, and disabled build removes only its own cache',async()=>{
    expect(workerSource(true,'new',[])).not.toContain('skipWaiting');
    const f=fixture(false); await f.lifecycle('activate');
    expect(f.self.registration.unregister).toHaveBeenCalledTimes(1);expect([...f.entries.keys()]).toEqual(['unrelated-application']);
    expect(f.handlers.fetch).toBeUndefined();
  });
});
