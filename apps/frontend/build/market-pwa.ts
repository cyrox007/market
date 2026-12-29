import { createHash } from 'node:crypto';
import type { Plugin, ResolvedConfig } from 'vite';

export const MARKET_PWA_CACHE_PREFIX = 'market-pwa-offline-v1-';
export const MARKET_PWA_WORKER = '/market-sw.js';
const offlineStyle = `*{box-sizing:border-box}html{font-family:system-ui,-apple-system,Segoe UI,Arial,sans-serif;color:#141414;background:#F5F3F1}body{margin:0;min-height:100vh;display:grid;place-items:center;padding:24px}main{background:white;border:1px solid #E8E5E1;border-radius:20px;max-width:560px;width:100%;padding:32px;text-align:center}h1{font-size:clamp(24px,5vw,36px);line-height:1.15;margin:16px 0}p{line-height:1.5;color:#6B6B6B}strong{color:#0A6044;font-size:18px}button{border:0;border-radius:999px;background:#FFD000;color:#141414;padding:14px 28px;font-size:16px;font-weight:600;min-height:44px;cursor:pointer}button:focus-visible{outline:2px solid #0A6044;outline-offset:3px}svg{display:block;width:52px;height:52px;color:#0A6044;margin:0 auto 16px}`;
const offlineScript = `document.getElementById('market-retry').addEventListener('click',()=>location.reload());`;
const hash = (value: string) => createHash('sha256').update(value).digest('base64');
const offlineCsp = `default-src 'none'; script-src 'sha256-${hash(offlineScript)}'; style-src 'sha256-${hash(offlineStyle)}'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'`;
export const offlineHtml = `<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover"><meta name="robots" content="noindex,nofollow"><meta name="referrer" content="no-referrer"><title>Нет соединения — Светофор мебели</title><style>${offlineStyle}</style></head><body><main><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="m3 3 18 18M10.5 10.5a5 5 0 0 0-3.5 1.8M16 8a9 9 0 0 1 4 2.5M4 10.5A11 11 0 0 1 8 8m2 8a3 3 0 0 1 4 0M12 20h.01"/></svg><strong>Светофор мебели</strong><h1>Нет подключения к интернету</h1><p>Для каталога, личного кабинета и оформления заказа требуется сеть. Мы не показываем сохранённые цены, остатки или данные заказа.</p><button id="market-retry" type="button">Повторить подключение</button></main><script>${offlineScript}</script></body></html>`;

export const manifest = {
  id: '/', name: 'Светофор мебели', short_name: 'Светофор', lang: 'ru', start_url: '/', scope: '/',
  display: 'standalone', background_color: '#FFFFFF', theme_color: '#0A6044',
  icons: [
    { src: '/pwa-icon-192.png', sizes: '192x192', type: 'image/png', purpose: 'any' },
    { src: '/pwa-icon-512.png', sizes: '512x512', type: 'image/png', purpose: 'any' },
    { src: '/pwa-icon-maskable-512.png', sizes: '512x512', type: 'image/png', purpose: 'maskable' },
  ],
};

export function workerSource(enabled: boolean, version: string, publicAssets: string[]): string {
  const prefix = JSON.stringify(MARKET_PWA_CACHE_PREFIX);
  if (!enabled) return `/* Market PWA disabled: retire only its own cache and registration. */\nconst PREFIX=${prefix};self.addEventListener('activate',event=>event.waitUntil((async()=>{for(const key of await caches.keys())if(key.startsWith(PREFIX))await caches.delete(key);await self.registration.unregister();})()));`;
  return `/* Market PWA ${version}: never cache a storefront document or API response. */\nconst PREFIX=${prefix};\nconst CACHE=PREFIX+${JSON.stringify(version)};\nconst OFFLINE=new URL('/__market_pwa_offline__/${version}.html',self.location.origin).href;\nconst HTML=${JSON.stringify(offlineHtml)};\nconst HEADERS=${JSON.stringify({'Content-Type':'text/html; charset=utf-8','Cache-Control':'no-store','Content-Security-Policy':offlineCsp,'Referrer-Policy':'no-referrer','X-Robots-Tag':'noindex, nofollow'})};\nconst STATIC=new Set(${JSON.stringify(publicAssets)});\nconst STOREFRONT=/^\\/(?:$|(?:pickup|payment|guarantee|suppliers|requisites)\\/?$|(?:catalog|rooms|collections|product|sets|set|stores|delivery|returns|rental|careers|documents|privacy|oferta|cookies|about|contacts|support|cart|checkout|login|register|forgot-password|reset-password|verify-email|account|favorites|compare|orders|search|offer)(?:\\/|$))/;\nfunction offline(){return new Response(HTML,{status:503,headers:HEADERS});}\nself.addEventListener('install',event=>event.waitUntil((async()=>{const cache=await caches.open(CACHE);await cache.put(OFFLINE,offline());})()));\nself.addEventListener('activate',event=>event.waitUntil((async()=>{for(const key of await caches.keys())if(key.startsWith(PREFIX)&&key!==CACHE)await caches.delete(key);await self.clients.claim();})()));\n// Push payload is strictly opaque, never a provider-supplied title/body/URL. No cache or private API writes.
const PUSH_ACTION=/^[A-Za-z0-9+/=]{1,2048}$/;
self.addEventListener('push',event=>event.waitUntil((async()=>{let data;try{data=event.data?.json();}catch{return;}if(!data||data.v!==1||typeof data.action!=='string'||!PUSH_ACTION.test(data.action))return;await self.registration.showNotification('Светофор мебели',{body:'Есть новое уведомление о заказе. Откройте личный кабинет.',icon:'/pwa-icon-192.png',data:{marketPushAction:data.action}});})()));
self.addEventListener('notificationclick',event=>{const action=event.notification.data?.marketPushAction;if(typeof action!=='string'||!PUSH_ACTION.test(action))return;event.notification.close();event.waitUntil(self.clients.openWindow(new URL('/account#market-push='+encodeURIComponent(action),self.location.origin).href));});
self.addEventListener('pushsubscriptionchange',event=>event.waitUntil((async()=>{if(event.newSubscription)await event.newSubscription.unsubscribe();})()));
self.addEventListener('fetch',event=>{const req=event.request;const url=new URL(req.url);if(req.method!=='GET'||url.origin!==self.location.origin)return;\nif(req.mode==='navigate'){event.respondWith((async()=>{try{return await fetch(req,{cache:'no-store'});}catch(error){if(!STOREFRONT.test(url.pathname))throw error;try{return await (await caches.open(CACHE)).match(OFFLINE)||offline();}catch{return offline();}}})());return;}\nif(!url.search&&!url.hash&&STATIC.has(url.pathname))return;\n// Dynamic GET: network only; never put request or response into CacheStorage.\nevent.respondWith((async()=>{try{return await fetch(req,{cache:'no-store'});}catch(error){if(event.clientId&&req.destination===''&&/^\\/api(?:\\/|$)/.test(url.pathname)){try{const client=await self.clients.get(event.clientId);client?.postMessage({type:'MARKET_PWA_NETWORK_UNAVAILABLE'});}catch{}}throw error;}})());});`;
}

/** All output emitted by the same client build; never emit from SSR, dev, preview or a subpath. */
export function marketPwaPlugin(enabled: boolean, rootBuild: boolean): Plugin {
  let config: ResolvedConfig;
  return {
    name: 'market-pwa', apply: 'build',
    configResolved(value) { config = value; },
    transformIndexHtml() {
      if (!enabled || config.build.ssr) return [];
      return [
        { tag: 'link', attrs: { rel: 'manifest', href: '/market.webmanifest' }, injectTo: 'head' },
        { tag: 'meta', attrs: { name: 'theme-color', content: '#0A6044' }, injectTo: 'head' },
        { tag: 'link', attrs: { rel: 'apple-touch-icon', href: '/pwa-icon-192.png' }, injectTo: 'head' },
      ];
    },
    generateBundle(_options, bundle) {
      if (!rootBuild || config.build.ssr) return;
      // Vite-issued hashed files only. Ordinary browser HTTP caching remains; no CacheStorage writes.
      const files = Object.keys(bundle).filter(file => /^assets\/[A-Za-z0-9._-]+-[A-Za-z0-9_-]{8,}\.(?:js|css|woff2?|png|jpg|jpeg|webp|svg|avif|gif|ttf|otf)$/.test(file)).sort();
      const digest = createHash('sha256').update(JSON.stringify(files)).update(offlineHtml).update(workerSource(enabled, 'version', files)).digest('hex').slice(0,20);
      this.emitFile({ type:'asset', fileName:'market-sw.js', source:workerSource(enabled,digest,files.map(file=>'/'+file)) });
      if (enabled) this.emitFile({ type:'asset', fileName:'market.webmanifest', source:JSON.stringify(manifest,null,2) });
    },
  };
}
