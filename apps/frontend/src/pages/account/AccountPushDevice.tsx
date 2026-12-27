import { useEffect, useRef, useState } from 'react';
import { api, type PushDeviceStatus } from '../../lib/api';
import { decodeVapidKey, ownPushRegistration, pushSupported } from '../../lib/customer-push';
import { runSessionRead, runSessionTask } from '../../lib/session-queue';
import { useAuth } from '../../hooks/useAuth';
import Button from '../../components/ui/primitives/Button';

export default function AccountPushDevice(props: { onDisableAll: () => Promise<unknown> }) {
  const { user, sessionRevision } = useAuth();
  return <Device key={`${user?.id ?? ''}:${sessionRevision}`} {...props} />;
}

function Device({ onDisableAll }: { onDisableAll: () => Promise<unknown> }) {
  const { user, sessionRevision } = useAuth();
  const identity = user ? `${user.id}:${sessionRevision}` : '';
  const current = useRef(identity);
  current.current = identity;
  const [status, setStatus] = useState<PushDeviceStatus | null>(null);
  const [ready, setReady] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const pending = useRef(false);
  const supported = pushSupported();
  useEffect(() => { current.current = identity; return () => { current.current = ''; }; }, [identity]);

  useEffect(() => {
    setStatus(null); setReady(false); setError('');
    if (!supported || !user) return;
    let bound = true;
    async function refresh() {
      if (!bound || pending.current || !user) return;
      try {
        const [settings, registration] = await Promise.all([
          runSessionRead(() => api.customerPush.status()), ownPushRegistration(),
        ]);
        if (!bound || current.current !== identity) return;
        let subscribed = settings.subscribed;
        let scope = settings.scope;
        if (settings.subscribed && (Notification.permission !== 'granted' || (registration && !await registration.pushManager.getSubscription()))) {
          // Browser permission or subscription expired; never restore without a new click.
          const revoked = await runSessionTask(() => current.current === identity ? api.customerPush.revoke(user.id, settings.scope) : Promise.resolve({ subscribed: false, scope: settings.scope }));
          scope = revoked.scope;
          subscribed = false;
        }
        if (bound && current.current === identity) { setStatus({ ...settings, subscribed, scope }); setReady(!!registration); }
      } catch { if (bound) setError('Не удалось проверить уведомления на устройстве.'); }
    }
    void refresh();
    window.addEventListener('focus', refresh);
    document.addEventListener('visibilitychange', refresh);
    navigator.serviceWorker.addEventListener('controllerchange', refresh);
    return () => { bound = false; window.removeEventListener('focus', refresh); document.removeEventListener('visibilitychange', refresh); navigator.serviceWorker.removeEventListener('controllerchange', refresh); };
  }, [identity, supported, user?.id]);

  async function enable() {
    if (!user || !status?.enabled || !status.public_key || !ready || pending.current) return;
    pending.current = true; setBusy(true); setError('');
    let created: PushSubscription | null = null;
    try {
      // Direct, explicit user gesture; no prompt at mount or sign-in.
      const permission = Notification.permission === 'granted' ? 'granted' : await Notification.requestPermission();
      if (permission !== 'granted') { setError('Разрешите уведомления в настройках браузера.'); return; }
      if (current.current !== identity) return;
      const registration = await ownPushRegistration();
      if (!registration || current.current !== identity) return;
      // Re-create any unbound subscription; never silently transfer another account's endpoint.
      const old = await registration.pushManager.getSubscription();
      if (old) await old.unsubscribe();
      if (current.current !== identity) return;
      created = await registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: decodeVapidKey(status.public_key) });
      if (current.current !== identity) { await created.unsubscribe(); return; }
      const subscription = created;
      const result = await runSessionTask(() => current.current === identity ? api.customerPush.subscribe(user.id, status.scope, subscription.toJSON()) : Promise.reject(new Error('Account changed')));
      if (!result.subscribed) throw new Error('Subscription not saved');
      created = null;
      if (current.current === identity) setStatus({ ...status, subscribed: true, account_enabled: true });
    } catch {
      try { await created?.unsubscribe(); } catch { /* no false success */ }
      if (current.current === identity) setError('Не удалось включить уведомления на этом устройстве.');
    } finally { pending.current = false; if (current.current === identity) setBusy(false); }
  }

  async function disable(all = false) {
    if (!user || !status || pending.current) return;
    pending.current = true; setBusy(true); setError('');
    try {
      let scope: string;
      if (all) { await onDisableAll(); scope = (await runSessionRead(() => api.customerPush.status())).scope; }
      else scope = (await runSessionTask(() => api.customerPush.revoke(user.id, status.scope))).scope;
      if (current.current !== identity) return;
      setStatus({ ...status, scope, subscribed: false, account_enabled: all ? false : status.account_enabled });
      const registration = await ownPushRegistration();
      const subscription = await registration?.pushManager.getSubscription();
      if (subscription) await subscription.unsubscribe();
    } catch { if (current.current === identity) setError('Не удалось полностью отключить уведомления. Повторите попытку.'); }
    finally { pending.current = false; if (current.current === identity) setBusy(false); }
  }

  if (!supported || !status?.enabled) return null;
  return <div className="space-y-2 border-t border-surface-border pt-4" aria-label="Уведомления браузера">
    <h3 className="font-semibold">Уведомления о заказах в браузере</h3>
    <p className="text-12 text-ink-secondary">Только на этом устройстве. История заказов и настройки email не меняются.</p>
    {!ready && <p role="status" className="text-12 text-ink-secondary">Дождитесь загрузки приложения или обновите страницу.</p>}
    <Button type="button" size="xs" variant="outline" disabled={busy || (!ready && !status.subscribed)} onClick={() => void (status.subscribed ? disable() : enable())}>
      {status.subscribed ? 'Отключить на этом устройстве' : 'Включить на этом устройстве'}
    </Button>
    {status.account_enabled && <Button type="button" size="xs" variant="outline" disabled={busy} onClick={() => void disable(true)}>Отключить на всех устройствах</Button>}
    {error && <p role="alert" className="text-12 text-brand-red">{error}</p>}
  </div>;
}
