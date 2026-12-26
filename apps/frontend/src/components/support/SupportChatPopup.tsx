import { useLayoutEffect, useMemo, useRef, useSyncExternalStore } from 'react';
import { useMediaMatch } from '../../hooks/useMediaQuery';
import { MessageCircle, Phone, X } from 'lucide-react';
import { useAuth } from '../../hooks/useAuth';
import { usePublicContact } from '../../hooks/usePublicContact';
import { resolveConfiguredPhoneHref } from '../../lib/public-contact';
import Tooltip from '../ui/primitives/Tooltip';
import Sheet from '../ui/primitives/Sheet';
import { Chat, type SupportChatDraft } from '../../pages/support/page';
import type { ServiceTopic } from './service-topics';

type TopicRequest = { topic: ServiceTopic; key: number };
type PopupProps = { open: boolean; onClose: () => void; topicRequest?: TopicRequest | null };

function Popup({ open, onClose, loading, topicRequest }: PopupProps & { loading?: boolean }) {
  // Только память текущего компонента; черновик не сохраняется вне браузерного сеанса.
  const mobile = useMediaMatch('(max-width: 767px)');
  const { contact, error: contactError } = usePublicContact(open);
  const call = contactError ? null : resolveConfiguredPhoneHref(contact);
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
  // Topic launches explicitly start a new conversation and never reuse the normal
  // draft/history. Temporary blocking by another dialog preserves this request.
  const topicDraft = useMemo((): React.MutableRefObject<SupportChatDraft> => ({
    current: { text: '', nonce: null, conversation: null },
  }), [topicRequest]);
  return <Sheet open={visible} onClose={close} side="chat" nonModal={mobile === false} title={<span className="flex items-center gap-2"><MessageCircle aria-hidden="true" className="size-6 shrink-0 text-brand-green" /> Чат с менеджером</span>}
    headerAction={<div className="flex shrink-0 items-center gap-1">
      {call && <Tooltip text="Позвонить менеджеру">
        <a href={call} aria-label="Позвонить менеджеру" className="inline-flex size-10 max-md:size-11 shrink-0 items-center justify-center rounded-pill text-brand-green outline-none transition-colors hover:bg-surface-border focus-visible:ring-2 focus-visible:ring-brand-green motion-reduce:transition-none">
          <Phone aria-hidden="true" className="size-5" />
        </a>
      </Tooltip>}
      <button type="button" aria-label="Свернуть чат" title="Свернуть чат" onClick={close} className="inline-flex size-10 max-md:size-11 shrink-0 items-center justify-center rounded-pill outline-none focus-visible:ring-2 focus-visible:ring-brand-green"><X aria-hidden="true" className="size-5" /></button>
    </div>}>
    {visible && (loading ? <p role="status">Проверяем сеанс…</p> : <Chat key={topicRequest ? `topic:${topicRequest.key}` : 'normal'} popup draft={topicRequest ? topicDraft : draft} popupTopic={topicRequest?.topic} />)}
  </Sheet>;
}
export default function SupportChatPopup(props: PopupProps) {
  const { user, isLoading } = useAuth();
  return <Popup key={user?.id ?? 'guest'} {...props} loading={isLoading} />;
}
