import { useLayoutEffect, useRef, useSyncExternalStore } from 'react';
import { useMediaMatch } from '../../hooks/useMediaQuery';
import { MessageCircle, X } from 'lucide-react';
import { useAuth } from '../../hooks/useAuth';
import Sheet from '../ui/primitives/Sheet';
import { Chat, type SupportChatDraft } from '../../pages/support/page';

function Popup({ open, onClose, loading }: { open: boolean; onClose: () => void; loading?: boolean }) {
  // Только память текущего компонента; черновик не сохраняется вне браузерного сеанса.
  const mobile = useMediaMatch('(max-width: 767px)');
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
  return <Sheet open={visible} onClose={close} side="chat" nonModal={mobile === false} title={<span className="flex items-center gap-2"><MessageCircle aria-hidden="true" className="size-6 text-brand-green" /> Чат с менеджером</span>}
    headerAction={<button type="button" aria-label="Свернуть чат" title="Свернуть чат" onClick={close} className="rounded-pill p-2 outline-none focus-visible:ring-2 focus-visible:ring-brand-green"><X aria-hidden="true" className="size-5" /></button>}>
    {visible && (loading ? <p role="status">Проверяем сеанс…</p> : <Chat popup draft={draft} />)}
  </Sheet>;
}
export default function SupportChatPopup(props: { open: boolean; onClose: () => void }) {
  const { user, isLoading } = useAuth();
  return <Popup key={user?.id ?? 'guest'} {...props} loading={isLoading} />;
}
