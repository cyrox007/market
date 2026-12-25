import { useLayoutEffect, useRef, useSyncExternalStore } from 'react';
import { useMediaMatch } from '../../hooks/useMediaQuery';
import { MessageCircle, Phone, X } from 'lucide-react';
import useSWR from 'swr';
import { api } from '../../lib/api';
import Tooltip from '../ui/primitives/Tooltip';
import { useAuth } from '../../hooks/useAuth';
import Sheet from '../ui/primitives/Sheet';
import { Chat, type SupportChatDraft } from '../../pages/support/page';

// The contact settings can contain more than one phone. Use the first
// dialable value in the configured order, never a hard-coded fallback.
function phoneHref(phone: unknown): string | undefined {
  if (typeof phone !== 'string') return undefined;
  const value = phone.trim();
  if (!/^\+?[0-9\s().-]+$/.test(value)) return undefined;
  const number = value.replace(/[^+\d]/g, '');
  return /^\+?\d{5,15}$/.test(number) ? `tel:${number}` : undefined;
}

function Popup({ open, onClose, loading }: { open: boolean; onClose: () => void; loading?: boolean }) {
  // Только память текущего компонента; черновик не сохраняется вне браузерного сеанса.
  const mobile = useMediaMatch('(max-width: 767px)');
  const { data: contact, error: contactError } = useSWR(open ? '/contact' : null, () => api.contact.get(), {
    revalidateOnFocus: false,
    shouldRetryOnError: false,
    dedupingInterval: 300_000,
  });
  const phones = contact?.contact?.phones;
  const call = !contactError && Array.isArray(phones) ? phones.map((entry) => phoneHref(entry?.phone)).find(Boolean) : undefined;
  // Штатные и ранние глобальные диалоги (география, корзина, вход) имеют приоритет.
  const blocked = useSyncExternalStore((notify) => {
    if (!open) return () => {};
    const observer = new MutationObserver(notify);
    observer.observe(document.body, { childList: true, subtree: true, attributes: true, attributeFilter: ['aria-modal'] });
    return () => observer.disconnect();
  }, () => open && !!document.querySelector('[role="dialog"][aria-modal="true"]:not([data-variant="chat"])'), () => false);
  const visible = open && !blocked;
  const opener = useRef<HTMLElement | null>(null);
  useLayoutEffect(() => { if (open) opener.current = document.activeElement as HTMLElement | null; }, [open]);
  const close = () => { if (opener.current?.isConnected) opener.current.focus({ preventScroll: true }); onClose(); };
  const draft = useRef<SupportChatDraft>({ text: '', nonce: null, conversation: undefined });
  return <Sheet open={visible} onClose={close} side="chat" nonModal={mobile === false} title={<span className="flex items-center gap-2"><MessageCircle aria-hidden="true" className="size-6 shrink-0 text-brand-green" /> Чат с менеджером</span>}
    headerAction={<div className="flex shrink-0 items-center gap-1">
      {call && <Tooltip text="Позвонить менеджеру">
        <a href={call} aria-label="Позвонить менеджеру" className="inline-flex size-10 max-md:size-11 shrink-0 items-center justify-center rounded-pill text-brand-green outline-none transition-colors hover:bg-surface-border focus-visible:ring-2 focus-visible:ring-brand-green motion-reduce:transition-none">
          <Phone aria-hidden="true" className="size-5" />
        </a>
      </Tooltip>}
      <button type="button" aria-label="Свернуть чат" title="Свернуть чат" onClick={close} className="rounded-pill p-2 outline-none focus-visible:ring-2 focus-visible:ring-brand-green"><X aria-hidden="true" className="size-5" /></button>
    </div>}>
    {visible && (loading ? <p role="status">Проверяем сеанс…</p> : <Chat popup draft={draft} />)}
  </Sheet>;
}
export default function SupportChatPopup(props: { open: boolean; onClose: () => void }) {
  const { user, isLoading } = useAuth();
  return <Popup key={user?.id ?? 'guest'} {...props} loading={isLoading} />;
}
