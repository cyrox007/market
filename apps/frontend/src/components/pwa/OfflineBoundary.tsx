import { useEffect, useState, type ReactNode } from 'react';
import { WifiOff } from 'lucide-react';
import Button from '../ui/primitives/Button';
import { PWA_NETWORK_UNAVAILABLE } from '../../lib/pwa-client';

export function OfflineScreen({ online, onRetry }: { online: boolean; onRetry: () => void }) {
  return <main className="min-h-screen flex items-center justify-center bg-surface-grey p-6 text-ink" data-market-offline="true">
    <section aria-labelledby="offline-title" className="w-full max-w-[560px] rounded-[20px] border border-surface-border bg-surface p-8 text-center">
      <WifiOff aria-hidden="true" className="mx-auto mb-4 size-[52px] text-brand-green" />
      <strong className="text-18 text-brand-green">Светофор мебели</strong>
      <h1 id="offline-title" className="my-4 font-display text-32 max-vsm:text-24 font-bold leading-tight">{online?'Подключение восстановлено':'Нет подключения к интернету'}</h1>
      <p className="mb-6 text-16 leading-normal text-ink-secondary">Для каталога, личного кабинета и оформления заказа требуется сеть. Мы не показываем сохранённые цены, остатки или данные заказа.</p>
      <Button onClick={onRetry}>Повторить подключение</Button>
    </section>
  </main>;
}

/** Unmount the storefront on disconnect, including account/cart forms. Reconnect starts a fresh network document. */
export default function OfflineBoundary({ enabled, children }: { enabled: boolean; children: ReactNode }) {
  const [blocked,setBlocked]=useState(false);
  const [online,setOnline]=useState(true);
  useEffect(()=>{
    if (!enabled) return;
    const check=()=>{ const connected=navigator.onLine; setOnline(connected); if (!connected) setBlocked(true); };
    const networkFailed=()=>{setOnline(false);setBlocked(true);};
    const workerMessage=(event:MessageEvent)=>{
      const controller=navigator.serviceWorker?.controller; const source=event.source as ServiceWorker|null;
      if(controller && source?.scriptURL===controller.scriptURL && controller.scriptURL===new URL('/market-sw.js',window.location.origin).href && event.data?.type===PWA_NETWORK_UNAVAILABLE)networkFailed();
    };
    check(); window.addEventListener('offline',check); window.addEventListener('online',check); window.addEventListener('pageshow',check);
    window.addEventListener(PWA_NETWORK_UNAVAILABLE,networkFailed);navigator.serviceWorker?.addEventListener('message',workerMessage);
    return ()=>{window.removeEventListener('offline',check);window.removeEventListener('online',check);window.removeEventListener('pageshow',check);window.removeEventListener(PWA_NETWORK_UNAVAILABLE,networkFailed);navigator.serviceWorker?.removeEventListener('message',workerMessage);};
  },[enabled]);
  if (!enabled || !blocked) return <>{children}</>;
  return <OfflineScreen online={online} onRetry={()=>window.location.reload()} />;
}
