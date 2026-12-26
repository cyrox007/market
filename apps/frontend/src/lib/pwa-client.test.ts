import { afterEach, describe, expect, it, vi } from 'vitest';
import { createPwaController } from './pwa-client';

function fixture(own=true) {
  const worker=Object.assign(new EventTarget(),{scriptURL:new URL(own?'/market-sw.js':'/foreign-sw.js',window.location.origin).href});
  const registration=Object.assign(new EventTarget(),{scope:new URL('/',window.location.origin).href,active:worker,waiting:null,installing:null,unregister:vi.fn(async()=>true),update:vi.fn(async()=>{})});
  const serviceWorker=Object.assign(new EventTarget(),{getRegistration:vi.fn(async()=>registration),register:vi.fn(async()=>registration)});
  Object.defineProperty(navigator,'serviceWorker',{value:serviceWorker,configurable:true});
  Object.defineProperty(window,'isSecureContext',{value:true,configurable:true});
  const caches={keys:vi.fn(async()=>['market-pwa-offline-v1-old','other-app']),delete:vi.fn(async()=>true)};
  vi.stubGlobal('caches',caches);
  vi.stubGlobal('matchMedia',()=>({matches:false,addEventListener:vi.fn()}));
  return {registration,serviceWorker,caches};
}

describe('PWA controller',()=>{
  afterEach(()=>{vi.unstubAllGlobals(); delete (navigator as any).serviceWorker;});
  it('does not replace a foreign registration or clear its caches',async()=>{
    const f=fixture(false), c=createPwaController();await c.init(true,true);
    expect(f.serviceWorker.register).not.toHaveBeenCalled();expect(c.getSnapshot().available).toBe(false);expect(f.caches.delete).not.toHaveBeenCalled();
  });
  it('unregisters only its own previously enabled worker when disabled',async()=>{
    const f=fixture(), c=createPwaController();await c.init(false,true);
    expect(f.registration.unregister).toHaveBeenCalledTimes(1);expect(f.caches.delete).toHaveBeenCalledExactlyOnceWith('market-pwa-offline-v1-old');expect(f.serviceWorker.register).not.toHaveBeenCalled();
  });
  it('cleans orphan Market static caches with no own registration, and recognizes standalone mode',async()=>{
    const f=fixture(), disabled=createPwaController(); f.serviceWorker.getRegistration.mockResolvedValue(undefined as any);
    await disabled.init(false,true); expect(f.caches.delete).toHaveBeenCalledExactlyOnceWith('market-pwa-offline-v1-old');
    const second=fixture(); vi.stubGlobal('matchMedia',()=>({matches:true,addEventListener:vi.fn()}));
    const installed=createPwaController();await installed.init(true,true);expect(installed.getSnapshot().standalone).toBe(true);
    await installed.install();expect(second.serviceWorker.register).toHaveBeenCalledTimes(1);
  });
  it('prompts only on explicit action and does not activate a waiting update',async()=>{
    const f=fixture(), c=createPwaController();await c.init(true,true);
    expect(f.serviceWorker.register).toHaveBeenCalledWith('/market-sw.js',{scope:'/',updateViaCache:'none'});
    const event=Object.assign(new Event('beforeinstallprompt',{cancelable:true}),{prompt:vi.fn(async()=>{}),userChoice:Promise.resolve({outcome:'accepted'})});
    window.dispatchEvent(event);expect(event.prompt).not.toHaveBeenCalled();expect(c.getSnapshot().canInstall).toBe(true);
    await c.install();expect(event.prompt).toHaveBeenCalledTimes(1);expect(c.getSnapshot().canInstall).toBe(false);
    Object.assign(f.registration,{waiting:f.registration.active});await c.checkUpdate();expect(c.getSnapshot().waiting).toBe(true);expect(f.registration.update).toHaveBeenCalledTimes(1);
  });
});
