import { useEffect, useRef, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { api, type SupportConversation, type SupportMessage, type SupportSession } from '../../lib/api';
import { runSessionRead, runSessionTask } from '../../lib/session-queue';
import { useAuth } from '../../hooks/useAuth';
import { usePageSeo } from '../../hooks/usePageSeo';
import Button from '../../components/ui/primitives/Button';
import { PAGE_CONTAINER } from '../../lib/layout';
import { ChevronRight, MessageCircle } from 'lucide-react';

const labels = { new: 'Новое', in_progress: 'В работе', closed: 'Закрыто' };
const merge = (a: SupportMessage[], b: SupportMessage[]) => [...new Map([...a, ...b].map(row => [row.id, row])).values()].sort((x, y) => x.id.length - y.id.length || x.id.localeCompare(y.id));
export interface SupportChatDraft { text: string; nonce: string | null; conversation: string | null | undefined; }
export function Chat({ popup = false, draft }: { popup?: boolean; draft?: React.MutableRefObject<SupportChatDraft> }) {
  const [params, setParams] = useSearchParams();
  const [session, setSession] = useState<SupportSession>();
  const [conversations, setConversations] = useState<SupportConversation[]>([]);
  const [listBefore, setListBefore] = useState<string | null>(null);
  const [selected, setSelected] = useState<SupportConversation>();
  const [messages, setMessages] = useState<SupportMessage[]>([]);
  const [before, setBefore] = useState<string | null>(null);
  const [ready, setReady] = useState<string | null>(null);
  const [text, setText] = useState(draft?.current.text ?? '');
  const [answer, setAnswer] = useState('');
  const [error, setError] = useState('');
  const [pollError, setPollError] = useState(false);
  const [pending, setPending] = useState(false);
  const nonce = useRef<string | null>(draft?.current.nonce ?? null);
  const cursor = useRef('0');
  const state = useRef('new');
  const generation = useRef(0);
  const [visible, setVisible] = useState(typeof document === 'undefined' || !document.hidden);
  const active = selected?.id;
  useEffect(() => {
    const update = () => setVisible(!document.hidden);
    document.addEventListener('visibilitychange', update);
    return () => document.removeEventListener('visibilitychange', update);
  }, []);
  async function load() {
    const current = ++generation.current;
    setError('');
    try {
      const s = await runSessionTask(() => api.support.session());
      const list = await runSessionRead(() => api.support.list());
      if (current !== generation.current) return;
      setSession(s); setConversations(list.data); setListBefore(list.next_before);
      const requested = popup ? draft?.current.conversation : params.get('conversation');
      const target = popup && requested === null ? undefined : list.data.find(row => row.id === requested) ?? list.data[0];
      if (draft) draft.current.conversation = target?.id ?? null;
      setSelected(target);
    } catch { if (current === generation.current) setError('Не удалось открыть чат. Повторите попытку.'); }
  }
  useEffect(() => { void load(); return () => { generation.current++; }; /* owner remount */ }, []);
  const markRead = (id: string, csrf: string, acknowledged: string) => {
    if (acknowledged === '0') return;
    void runSessionTask(() => api.support.read(id, csrf, acknowledged)).then(() => {
      if (cursor.current !== acknowledged) return;
      setConversations(rows => rows.map(row => row.id === id ? { ...row, unread: false } : row));
      setSelected(row => row?.id === id ? { ...row, unread: false } : row);
    }).catch(() => undefined);
  };
  const choose = (row?: SupportConversation) => {
    if (row && row.id === active) return;
    setReady(null);
    setSelected(row); setMessages([]); setBefore(null); cursor.current = '0'; setText(''); nonce.current = null;
    if (popup) { if (draft) draft.current = { text: '', nonce: null, conversation: row?.id ?? null }; }
    else setParams(row ? { conversation: row.id } : {}, { replace: true });
  };
  useEffect(() => {
    if (!active || !session) return;
    let alive = true;
    setReady(null); setMessages([]); cursor.current = '0'; setBefore(null);
    runSessionRead(() => api.support.messages(active)).then(result => {
      if (!alive || !result.conversation) return;
      setSelected(result.conversation); state.current = result.conversation.state;
      setMessages(result.data); cursor.current = result.data.at(-1)?.id ?? '0'; setBefore(result.next_before ?? null); setReady(active);
      markRead(active, session.csrf, cursor.current);
    }).catch(() => { if (alive) setError('Не удалось загрузить переписку.'); });
    return () => { alive = false; };
  }, [active, session]);
  useEffect(() => {
    if (!active || !session || !visible || ready !== active || state.current === 'closed') return;
    let stopped = false;
    let timer: ReturnType<typeof setTimeout>;
    let controller: AbortController;
    let delay = 1000;
    const next = async () => {
      if (stopped) return;
      controller = new AbortController();
      const timeout = setTimeout(() => controller.abort(), 19000);
      try {
        const result = await api.support.poll(active, cursor.current, state.current, controller.signal);
        if (stopped) return;
        if (result.retry) throw new Error('retry');
        if (!result.conversation) { setPollError(true); return; }
        state.current = result.conversation.state; setSelected(result.conversation);
        setConversations(rows => rows.map(row => row.id === active ? result.conversation! : row));
        if (result.data.length) {
          setMessages(rows => merge(rows, result.data)); cursor.current = result.data.at(-1)!.id;
          markRead(active, session.csrf, cursor.current);
        }
        delay = 1000; setPollError(false);
        if (result.conversation.state !== 'closed') timer = setTimeout(next, result.has_more ? 0 : delay);
      } catch {
        if (!stopped) { setPollError(true); delay = Math.min(30000, delay * 2); timer = setTimeout(next, delay); }
      } finally { clearTimeout(timeout); }
    };
    timer = setTimeout(next, 1000);
    return () => { stopped = true; clearTimeout(timer); controller?.abort(); };
  }, [active, session, visible, ready]);
  async function submit(event: React.FormEvent) {
    event.preventDefault(); if (!session || !text.trim() || pending) return;
    setPending(true); setError('');
    const key = nonce.current ?? crypto.randomUUID(); nonce.current = key; if (draft) draft.current.nonce = key;
    try {
      if (selected) {
        const result = await runSessionTask(() => api.support.send(selected.id, session.csrf, { body: text.trim(), nonce: key }));
        setMessages(rows => merge(rows, [result.message]));
      } else {
        const result = await runSessionTask(() => api.support.start(session.csrf, { body: text.trim(), nonce: key, ...(session.challenge ? { challenge_id: session.challenge.id, answer: Number(answer) } : {}) }));
        setSession({ ...session, challenge: null }); setConversations(rows => [result.conversation, ...rows.filter(row => row.id !== result.conversation.id)]); choose(result.conversation);
      }
      setText(''); nonce.current = null; if (draft) { draft.current.text = ''; draft.current.nonce = null; }
    } catch { setError('Сообщение не подтверждено. Повторите отправку; при ограничении частоты подождите.'); }
    finally { setPending(false); }
  }
  return <div className={popup ? "min-w-0 flex min-h-full flex-col gap-3" : `${PAGE_CONTAINER} py-6 pb-16 space-y-5`}>
    {!popup && <><nav aria-label="Хлебные крошки" className="flex items-center gap-2 text-14"><Link to="/">Главная</Link><ChevronRight aria-hidden="true" className="size-4" /><span className="text-ink-secondary">Чат с менеджером</span></nav>
    <h1 className="font-display text-36 font-bold text-ink max-vsm:text-28 flex items-center gap-3"><MessageCircle aria-hidden="true" className="size-7 text-brand-green" />Чат с менеджером</h1></>}
    <p className="text-14 text-ink-secondary">Задайте вопрос о товаре или заказе. Не передавайте пароли и банковские коды.</p>
    {error && <div role="alert" className="text-brand-red">{error} <button type="button" className="underline" onClick={() => void load()}>Обновить чат</button></div>}
    {pollError && <p role="status">Связь прервана, повторяем проверку. <button onClick={() => void load()} className="underline">Обновить</button></p>}
    {!session ? <p role="status">Открываем чат…</p> : <div className={popup ? "min-w-0 flex flex-col gap-3" : "grid grid-cols-[260px_minmax(0,1fr)] max-md:grid-cols-1 gap-4"}>
      <aside className="space-y-3 min-w-0"><Button size={popup ? "xs" : "sm"} fullWidth onClick={() => choose()} disabled={pending}>Новое обращение</Button>
        {popup ? <details className="rounded-btn border border-surface-border p-2"><summary className="cursor-pointer text-14">Мои обращения ({conversations.length})</summary><div className="space-y-2 pt-2">{conversations.map(row => <button key={row.id} type="button" aria-pressed={active === row.id} disabled={pending} className={`w-full text-left rounded-popover border p-4 [overflow-wrap:anywhere] text-14 ${active === row.id ? 'border-brand-green bg-surface-grey' : 'border-surface-border bg-surface'}`} onClick={() => choose(row)}>Обращение №{row.id} · {labels[row.state]}{row.unread ? ' · Новый ответ' : ''}</button>)}
        </div></details> : <>{conversations.map(row => <button key={row.id} type="button" aria-pressed={active === row.id} disabled={pending} className={`w-full text-left rounded-popover border p-4 [overflow-wrap:anywhere] text-14 ${active === row.id ? 'border-brand-green bg-surface-grey' : 'border-surface-border bg-surface'}`} onClick={() => choose(row)}>Обращение №{row.id} · {labels[row.state]}{row.unread ? ' · Новый ответ' : ''}</button>)}</>}
        {listBefore && <Button size="xs" variant="outline" onClick={() => void runSessionRead(() => api.support.list(listBefore)).then(page => { setConversations(rows => [...rows, ...page.data]); setListBefore(page.next_before); }).catch(() => setError('Не удалось загрузить список.'))}>Предыдущие обращения</Button>}
      </aside>
      <section className={popup ? "min-w-0 space-y-3 rounded-popover border border-surface-border bg-surface p-3" : "min-w-0 space-y-4 rounded-popover border border-surface-border bg-surface p-6 max-vsm:p-4"} aria-label="Переписка">
        <h2 className="font-semibold">{selected ? `Обращение №${selected.id} · ${labels[selected.state]}` : 'Новое обращение'}</h2>
        {before && active && <Button size="xs" variant="outline" onClick={() => void runSessionRead(() => api.support.messages(active, before)).then(result => {setMessages(rows => merge(result.data, rows));setBefore(result.next_before ?? null);}).catch(() => setError('Не удалось загрузить историю.'))}>Предыдущие сообщения</Button>}
        <ul className={popup ? "space-y-2 max-h-[30dvh] overflow-y-auto overscroll-contain" : "space-y-3 max-h-[50vh] overflow-y-auto"} aria-live="polite">{messages.map(row => <li key={row.id} className={`rounded-btn p-3 min-w-0 ${row.author === 'manager' ? 'bg-surface-grey' : 'border'}`}><p className="font-semibold text-14">{row.author === 'manager' ? 'Менеджер' : 'Вы'}</p><p className="whitespace-pre-wrap [overflow-wrap:anywhere]">{row.body}</p><time className="text-12 text-ink-secondary" dateTime={row.created_at}>{new Date(row.created_at).toLocaleString('ru-RU')}</time></li>)}</ul>
        {selected?.state === 'closed' ? <p>Обращение закрыто. При необходимости начните новое.</p> : <form onSubmit={submit} className="space-y-3"><label className="block" htmlFor="support-message">Сообщение</label><textarea id="support-message" className="block w-full resize-y scroll-mb-28 rounded-btn border border-surface-border bg-surface px-5 py-3.5 text-14 outline-none focus:border-brand-green" maxLength={2000} rows={popup ? 3 : 4} value={text} onChange={e => { setText(e.target.value); nonce.current = null; if (draft) { draft.current.text = e.target.value; draft.current.nonce = null; } }} disabled={pending} required />
          {!selected && session.challenge && <label className="block">{session.challenge.question}<input className="block w-full max-w-[180px] rounded-btn border border-surface-border bg-surface px-4 py-2 text-14" type="text" inputMode="numeric" pattern="[0-9]{1,2}" required value={answer} onChange={e => setAnswer(e.target.value)} /></label>}
          <Button type="submit" size="sm" className="scroll-mb-28" disabled={pending || !text.trim()} isLoading={pending}>Отправить</Button></form>}
      </section>
    </div>}
    {!popup && <Link to="/contacts" className="underline">Другие способы связи</Link>}
  </div>;
}
export default function Support() {
  const { user, isLoading } = useAuth();
  usePageSeo({ title: 'Чат с менеджером', description: 'Обращения покупателей', robots: 'noindex, nofollow', image: null, open_graph_title: 'Чат с менеджером', locale: 'ru_RU' });
  return isLoading ? <p role="status" className={PAGE_CONTAINER}>Проверяем сеанс…</p> : <Chat key={user?.id ?? 'guest'} />;
}
