/** Only the existing root PWA worker; never register a second worker or prompt automatically. */
export function pushSupported(): boolean {
  return typeof window !== 'undefined' && __MARKET_PWA_ENABLED__ && window.isSecureContext
    && 'Notification' in window && 'PushManager' in window && 'serviceWorker' in navigator;
}

export async function ownPushRegistration(): Promise<ServiceWorkerRegistration | null> {
  if (!pushSupported()) return null;
  const registration = await navigator.serviceWorker.getRegistration('/');
  const worker = registration?.active;
  if (!registration || registration.scope !== new URL('/', window.location.origin).href || worker?.scriptURL !== new URL('/market-sw.js', window.location.origin).href) return null;
  return registration;
}

export function decodeVapidKey(value: string): ArrayBuffer {
  if (!/^[A-Za-z0-9_-]{87}$/.test(value)) throw new Error('Invalid public push key');
  const bytes = Uint8Array.from(atob(value.replace(/-/g, '+').replace(/_/g, '/') + '='), c => c.charCodeAt(0));
  if (bytes.length !== 65 || bytes[0] !== 4) throw new Error('Invalid public push key');
  return bytes.buffer;
}

/** Best-effort browser cleanup after explicit auth boundary; server revokes independently. */
export async function clearOwnPushDevice(): Promise<void> {
  try {
    const registration = await ownPushRegistration();
    const subscription = await registration?.pushManager.getSubscription();
    if (subscription) await subscription.unsubscribe();
    for (const notification of await registration?.getNotifications() ?? []) {
      if (notification.data?.marketPushAction) notification.close();
    }
  } catch { /* No sensitive data in a pending notification; server remains authoritative. */ }
}
