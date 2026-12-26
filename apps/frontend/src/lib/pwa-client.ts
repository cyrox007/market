/** Single storefront controller, no third-party service, no persistence of URL/session or PII. */
const CACHE_PREFIX = 'market-pwa-offline-v1-';
const WORKER = '/market-sw.js';
export const PWA_NETWORK_UNAVAILABLE = 'MARKET_PWA_NETWORK_UNAVAILABLE';

type InstallPrompt = Event & { prompt(): Promise<void>; userChoice: Promise<{ outcome: 'accepted' | 'dismissed' }> };
export type PwaState = { available: boolean; canInstall: boolean; iosInstructions: boolean; standalone: boolean; waiting: boolean; checking: boolean; failed: boolean };
export const initialPwaState: PwaState = { available:false, canInstall:false, iosInstructions:false, standalone:false, waiting:false, checking:false, failed:false };

export function createPwaController() {
  let state = initialPwaState;
  let prompt: InstallPrompt | null = null;
  let registration: ServiceWorkerRegistration | null = null;
  let started = false;
  const listeners = new Set<() => void>();
  const change = (patch: Partial<PwaState>) => {
    const next = { ...state, ...patch };
    if (Object.keys(next).every(key => next[key as keyof PwaState] === state[key as keyof PwaState])) return;
    state = next; listeners.forEach(listener => listener());
  };
  const standalone = () => window.matchMedia('(display-mode: standalone)').matches || (navigator as Navigator & { standalone?: boolean }).standalone === true;
  const ownRegistration = (item: ServiceWorkerRegistration) => {
    const workers = [item.active, item.waiting, item.installing].filter(Boolean) as ServiceWorker[];
    return item.scope === new URL('/', window.location.origin).href && workers.length > 0 && workers.every(worker => worker.scriptURL === new URL(WORKER, window.location.origin).href);
  };
  const refresh = () => change({ waiting:!!registration?.waiting, standalone:standalone() });
  const watch = (worker: ServiceWorker | null) => { if (worker) worker.addEventListener('statechange', refresh); };
  async function init(enabled: boolean, rootScope: boolean): Promise<void> {
    if (started || !rootScope || typeof window === 'undefined' || !window.isSecureContext || !('serviceWorker' in navigator)) return;
    started = true;
    if (enabled) {
      window.addEventListener('beforeinstallprompt', event => { event.preventDefault(); prompt=event as InstallPrompt; change({canInstall:true}); });
      window.addEventListener('appinstalled', () => { prompt=null; change({canInstall:false,iosInstructions:false,standalone:standalone()}); });
      window.matchMedia('(display-mode: standalone)').addEventListener?.('change', refresh);
    }
    try {
      const existing = await navigator.serviceWorker.getRegistration('/');
      if (existing && !ownRegistration(existing)) return; // do not replace another app's root worker
      if (!enabled) {
        if (existing) await existing.unregister();
        for (const key of await caches.keys()) if (key.startsWith(CACHE_PREFIX)) await caches.delete(key);
        return;
      }
      registration = await navigator.serviceWorker.register(WORKER, {scope:'/',updateViaCache:'none'});
      if (!ownRegistration(registration)) return;
      registration.addEventListener('updatefound', () => { watch(registration?.installing??null); refresh(); });
      watch(registration.installing);
      navigator.serviceWorker.addEventListener('controllerchange', refresh);
      const ios = /iPhone|iPad|iPod/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
      change({available:true,iosInstructions:ios && !standalone(),standalone:standalone(),waiting:!!registration.waiting});
    } catch { change({failed:true}); }
  }
  return {
    init,
    getSnapshot: () => state,
    subscribe: (listener:()=>void) => { listeners.add(listener); return () => {listeners.delete(listener);}; },
    async install() {
      if (!prompt || !state.available || state.standalone) return;
      const current=prompt; prompt=null; change({canInstall:false});
      try { await current.prompt(); const choice=await current.userChoice; if (choice.outcome==='accepted') change({iosInstructions:false}); }
      catch { /* No automatic prompt or false success. Browser may offer its own installation action. */ }
    },
    async checkUpdate() {
      if (!registration || state.checking) return;
      change({checking:true,failed:false});
      try { await registration.update(); refresh(); }
      catch { change({failed:true}); }
      finally { change({checking:false}); }
    },
  };
}

export const pwaController = createPwaController();
export const getServerPwaSnapshot = () => initialPwaState;
export function initStorefrontPwa(): void {
  if (!import.meta.env.PROD) return;
  void pwaController.init(__MARKET_PWA_ENABLED__, __BASE_PATH__ === '/' && !__IS_PREVIEW__);
}
