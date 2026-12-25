import { useEffect, useRef, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { api, type SupportConversation, type SupportGuestContact, type SupportMessage, type SupportMessages, type SupportSession } from '../../lib/api';
import { runSessionRead, runSessionTask } from '../../lib/session-queue';
import { useAuth } from '../../hooks/useAuth';
import { usePageSeo } from '../../hooks/usePageSeo';
import Button from '../../components/ui/primitives/Button';
import { PAGE_CONTAINER } from '../../lib/layout';
import { ChevronRight, MessageCircle } from 'lucide-react';
import ServiceOrderSelect from '../../components/support/ServiceOrderSelect';
import { parseServiceTopic, SERVICE_TOPICS, supportMessagePrefix, type ServiceTopic } from '../../components/support/service-topics';

const labels = { new: 'Новое', in_progress: 'В работе', closed: 'Закрыто' };
const merge = (a: SupportMessage[], b: SupportMessage[]) => [...new Map([...a, ...b].map(row => [row.id, row])).values()].sort((x, y) => x.id.length - y.id.length || x.id.localeCompare(y.id));
const emptyGuestContact = (): SupportGuestContact => ({ first_name: '', email: '', last_name: '', patronymic: '' });
export interface SupportChatDraft { text: string; nonce: string | null; conversation: string | null | undefined; guestContact?: SupportGuestContact; orderNumber?: string | null; }
export function Chat({ popup = false, draft, popupTopic }: { popup?: boolean; draft?: React.MutableRefObject<SupportChatDraft>; popupTopic?: ServiceTopic }) {
  const [params, setParams] = useSearchParams();
  const { user } = useAuth();
  const [guestContact, setGuestContact] = useState<SupportGuestContact>(() => draft?.current.guestContact ?? emptyGuestContact());
  const [session, setSession] = useState<SupportSession>();
  const [conversations, setConversations] = useState<SupportConversation[]>([]);
  const [listBefore, setListBefore] = useState<string | null>(null);
  const [selected, setSelected] = useState<SupportConversation>();
  const [orderNumber, setOrderNumber] = useState<string | null>(draft?.current.orderNumber ?? null);
  const [messages, setMessages] = useState<SupportMessage[]>([]);
  const [before, setBefore] = useState<string | null>(null);
  const [ready, setReady] = useState<string | null>(null);
  const [text, setText] = useState(draft?.current.text ?? '');
  const textRef = useRef(text);
  const selectionReady = useRef(false);
  const [answer, setAnswer] = useState('');
  const [error, setError] = useState('');
  const [pollError, setPollError] = useState(false);
  const [pending, setPending] = useState(false);
  const [opening, setOpening] = useState(true);
  const [unavailable, setUnavailable] = useState(false);
  const [historyBusy, setHistoryBusy] = useState(false);
  const [listBusy, setListBusy] = useState(false);
  const nonce = useRef<string | null>(draft?.current.nonce ?? null);
  const cursor = useRef('0');
  const state = useRef('new');
  const catchUpPending = useRef(false);
  const generation = useRef(0);
  const selection = useRef(0);
  const activeId = useRef<string | null | undefined>(undefined);
  const listAbort = useRef<AbortController | null>(null);
  const selectionAbort = useRef<AbortController | null>(null);
  const pendingRef = useRef(false);
  const historyRef = useRef(false);
  const listRef = useRef(false);
  const [visible, setVisible] = useState(typeof document === 'undefined' || !document.hidden);
  const active = selected?.id;
  const requested = popup ? draft?.current.conversation : params.get('conversation');
  const topic = popup ? popupTopic ?? null : !params.has('conversation') ? parseServiceTopic(params.get('topic')) : null;
  const lastRoute = useRef({ requested, topic });
  const prefix = supportMessagePrefix(!active ? topic : null, session?.authenticated && user ? orderNumber : null);
  const messageLimit = 2000 - prefix.length;
  const scope = (g: number, version: number, id: string | null) => generation.current === g && selection.current === version && activeId.current === id;
  const cancelled = () => new DOMException('Запрос больше не актуален', 'AbortError');
  const validId = (id: string) => /^[1-9][0-9]{0,18}$/.test(id) && (id.length < 19 || id <= '9223372036854775807');
  const updateList = (row: SupportConversation) => setConversations(rows => rows.some(item => item.id === row.id) ? rows.map(item => item.id === row.id ? row : item) : [row, ...rows]);
  const clearText = (id: string | null) => {
    textRef.current = ''; setText(''); setAnswer(''); setGuestContact(emptyGuestContact()); setOrderNumber(null); nonce.current = null;
    if (draft) draft.current = { text: '', nonce: null, conversation: id };
  };
  const changeGuestContact = (field: keyof SupportGuestContact, value: string) => {
    const next = { ...guestContact, [field]: value };
    setGuestContact(next); nonce.current = null;
    if (draft) { draft.current.guestContact = next; draft.current.nonce = null; }
  };
  function invalidateSelection(id: string | null) {
    selection.current++;
    selectionAbort.current?.abort();
    const controller = new AbortController(); selectionAbort.current = controller;
    activeId.current = id; selectionReady.current = false; cursor.current = '0'; state.current = 'new'; catchUpPending.current = false;
    pendingRef.current = historyRef.current = false;
    setPending(false); setHistoryBusy(false); setReady(null); setMessages([]); setBefore(null);
    setError(''); setPollError(false); setUnavailable(false);
    return { g: generation.current, version: selection.current, controller };
  }
  useEffect(() => {
    const update = () => setVisible(!document.hidden);
    document.addEventListener('visibilitychange', update);
    return () => document.removeEventListener('visibilitychange', update);
  }, []);
  const markRead = (id: string, csrf: string, acknowledged: string, g: number, version: number, signal: AbortSignal) => {
    if (acknowledged === '0') return;
    void runSessionTask(() => {
      if (!scope(g, version, id) || signal.aborted) throw cancelled();
      return api.support.read(id, csrf, acknowledged, signal);
    }).then(() => {
      if (!scope(g, version, id) || cursor.current !== acknowledged) return;
      setConversations(rows => rows.map(row => row.id === id ? { ...row, unread: false } : row));
      setSelected(row => row?.id === id ? { ...row, unread: false } : row);
    }).catch(() => undefined);
  };
  function applyHistory(result: SupportMessages, id: string, s: SupportSession, g: number, version: number, signal: AbortSignal) {
    if (!scope(g, version, id)) return;
    if (result.conversation?.id !== id) { setUnavailable(true); setOpening(false); setSelected(undefined); setError('Обращение недоступно.'); return; }
    updateList(result.conversation); setSelected(result.conversation); state.current = result.conversation.state; catchUpPending.current = false;
    selectionReady.current = true; setMessages(result.data); cursor.current = result.data.at(-1)?.id ?? '0'; setBefore(result.next_before ?? null); setReady(id); setOpening(false);
    markRead(id, s.csrf, cursor.current, g, version, signal);
  }
  function openConversation(id: string | null, row: SupportConversation | undefined, s: SupportSession, preserve = false) {
    const { g, version, controller } = invalidateSelection(id);
    if (!preserve) clearText(id);
    if (draft) draft.current.conversation = id;
    setSelected(row); setOpening(id !== null);
    if (id === null) { selectionReady.current = true; return; }
    if (!validId(id)) { setUnavailable(true); setOpening(false); setError('Обращение недоступно.'); return; }
    void runSessionRead(() => {
      if (!scope(g, version, id) || controller.signal.aborted) throw cancelled();
      return api.support.messages(id, null, controller.signal);
    }).then(result => applyHistory(result, id, s, g, version, controller.signal)).catch(() => {
      if (scope(g, version, id)) { setSelected(undefined); setOpening(false); setUnavailable(true); setError('Не удалось открыть выбранное обращение.'); }
    });
  }
  async function load() {
    const desired = requested;
    const priorId = activeId.current;
    const current = ++generation.current;
    listAbort.current?.abort(); const controller = new AbortController(); listAbort.current = controller;
    invalidateSelection(null); setOpening(true); setSession(undefined); setSelected(undefined); setListBusy(false); listRef.current = false;
    try {
      const s = await runSessionTask(() => {
        if (current !== generation.current || controller.signal.aborted) throw cancelled();
        return api.support.session(controller.signal);
      });
      const list = await runSessionRead(() => {
        if (current !== generation.current || controller.signal.aborted) throw cancelled();
        return api.support.list(null, controller.signal);
      });
      if (current !== generation.current) return;
      setSession(s); setConversations(list.data); setListBefore(list.next_before);
      // Explicit links never fall back to another conversation, including beyond the first page.
      const id = typeof desired === 'string' ? desired : (topic !== null || (popup && desired === null)) ? null : list.data[0]?.id ?? null;
      const preserve = draft ? draft.current.conversation === id : priorId === id;
      openConversation(id, list.data.find(row => row.id === id), s, preserve);
    } catch { if (current === generation.current) { setOpening(false); setError('Не удалось открыть чат. Повторите попытку.'); } }
  }
  useEffect(() => { void load(); return () => { generation.current++; selection.current++; listAbort.current?.abort(); selectionAbort.current?.abort(); }; /* lifetime */ }, []);
  useEffect(() => {
    if (popup || (lastRoute.current.requested === requested && lastRoute.current.topic === topic)) return;
    const topicChanged = lastRoute.current.topic !== topic;
    lastRoute.current = { requested, topic };
    if ((activeId.current === requested && (requested !== null || !topicChanged)) || generation.current === 0) return;
    // Новая сервисная ссылка открывает новое обращение, не переключает
    // историю на произвольный номер и не отправляет сообщение автоматически.
    if (session) openConversation(typeof requested === 'string' ? requested : null, conversations.find(row => row.id === requested), session);
    else void load();
    // Route changes are a separate selection; local choose has already set activeId.
  }, [popup, requested, topic]);
  const choose = (row?: SupportConversation) => {
    if (!session || pendingRef.current || ((row?.id ?? null) === activeId.current && !unavailable && !(!row && topic))) return;
    openConversation(row?.id ?? null, row, session);
    if (!popup) setParams(row ? { conversation: row.id } : {}, { replace: true });
  };
  async function moreMessages() {
    const id = activeId.current; const controller = selectionAbort.current; const version = selection.current; const g = generation.current;
    if (!id || !before || !controller || historyRef.current || ready !== id) return;
    historyRef.current = true; setHistoryBusy(true);
    try {
      const result = await runSessionRead(() => {
        if (!scope(g, version, id) || controller.signal.aborted) throw cancelled();
        return api.support.messages(id, before, controller.signal);
      });
      if (scope(g, version, id) && result.conversation?.id === id) { setMessages(rows => merge(result.data, rows)); setBefore(result.next_before ?? null); }
    } catch { if (scope(g, version, id)) setError('Не удалось загрузить историю.'); }
    finally { if (scope(g, version, id)) { historyRef.current = false; setHistoryBusy(false); } }
  }
  async function moreConversations() {
    const g = generation.current; const controller = listAbort.current;
    if (!listBefore || !controller || listRef.current) return;
    listRef.current = true; setListBusy(true);
    try {
      const result = await runSessionRead(() => {
        if (generation.current !== g || controller.signal.aborted) throw cancelled();
        return api.support.list(listBefore, controller.signal);
      });
      if (generation.current === g) { setConversations(rows => [...rows, ...result.data.filter(row => !rows.some(prior => prior.id === row.id))]); setListBefore(result.next_before); }
    } catch { if (generation.current === g) setError('Не удалось загрузить список.'); }
    finally { if (generation.current === g) { listRef.current = false; setListBusy(false); } }
  }
  useEffect(() => {
    if (!active || !session || !visible || ready !== active || (state.current === 'closed' && !catchUpPending.current)) return;
    const g = generation.current, version = selection.current, selectionSignal = selectionAbort.current!.signal;
    let stopped = false;
    let timer: ReturnType<typeof setTimeout>;
    let controller: AbortController;
    let delay = 1000;
    const current = () => !stopped && scope(g, version, active);
    const next = async () => {
      if (!current()) return;
      controller = new AbortController();
      const abort = () => controller.abort();
      selectionSignal.addEventListener('abort', abort, { once: true });
      const timeout = setTimeout(abort, 19000);
      try {
        const result = await api.support.poll(active, cursor.current, state.current, controller.signal);
        if (!current()) return;
        if (result.retry) throw new Error('retry');
        if (result.conversation?.id !== active) { selectionReady.current = false; setUnavailable(true); setSelected(undefined); setError('Обращение недоступно.'); return; }
        state.current = result.conversation.state; catchUpPending.current = Boolean(result.has_more); setSelected(result.conversation); updateList(result.conversation);
        if (result.data.length) {
          setMessages(rows => merge(rows, result.data)); cursor.current = result.data.at(-1)!.id;
          markRead(active, session.csrf, cursor.current, g, version, selectionSignal);
        }
        delay = Math.min(30000, Math.max(1000, result.poll_after_ms ?? 1000)); setPollError(false);
        // Закрытие запрещает новые сообщения, но не отменяет доставку оставшихся страниц.
        // Флаг сохраняется при смене видимости, а точный курсор — под scope активной переписки.
        if (catchUpPending.current || result.conversation.state !== 'closed') timer = setTimeout(next, catchUpPending.current && result.data.length ? 0 : delay);
      } catch {
        if (current()) { setPollError(true); delay = Math.min(30000, delay * 2); timer = setTimeout(next, delay); }
      } finally { clearTimeout(timeout); selectionSignal.removeEventListener('abort', abort); }
    };
    timer = setTimeout(next, 1000);
    return () => { stopped = true; clearTimeout(timer); controller?.abort(); };
  }, [active, session, visible, ready]);
  async function submit(event: React.FormEvent) {
    event.preventDefault();
    const id = activeId.current; const g = generation.current; const version = selection.current; const controller = selectionAbort.current;
    if (!session || id === undefined || !controller || !selectionReady.current || opening || unavailable || (id !== null && ready !== id) || !textRef.current.trim() || textRef.current.trim().length > messageLimit || pendingRef.current) return;
    if (id === null && !session.authenticated && (!guestContact.first_name.trim() || !guestContact.email.trim())) return;
    pendingRef.current = true; setPending(true); setError('');
    const key = nonce.current ?? crypto.randomUUID(); const body = prefix + textRef.current.trim(); nonce.current = key; if (draft) draft.current.nonce = key;
    const current = () => scope(g, version, id) && !controller.signal.aborted;
    try {
      if (id !== null) {
        const result = await runSessionTask(() => {
          if (!current()) throw cancelled();
          return api.support.send(id, session.csrf, { body, nonce: key }, controller.signal);
        });
        if (!current()) return;
        setMessages(rows => merge(rows, [result.message])); clearText(id);
      } else {
        const result = await runSessionTask(() => {
          if (!current()) throw cancelled();
          return api.support.start(session.csrf, { body, nonce: key, ...(!session.authenticated ? { guest_contact: guestContact } : {}), ...(session.challenge ? { challenge_id: session.challenge.id, answer: Number(answer) } : {}) }, controller.signal);
        });
        if (!current()) return;
        const nextSession = { ...session, challenge: null }; setSession(nextSession); updateList(result.conversation);
        openConversation(result.conversation.id, result.conversation, nextSession);
        if (!popup) setParams({ conversation: result.conversation.id }, { replace: true });
      }
    } catch { if (current()) setError('Сообщение не подтверждено. Повторите отправку; при ограничении частоты подождите.'); }
    finally { if (current()) { pendingRef.current = false; setPending(false); } }
  }
  return <div className={popup ? "min-w-0 flex min-h-full flex-col gap-3" : `${PAGE_CONTAINER} py-6 pb-16 space-y-5`}>
    {!popup && <><nav aria-label="Хлебные крошки" className="flex items-center gap-2 text-14"><Link to="/">Главная</Link><ChevronRight aria-hidden="true" className="size-4" /><span className="text-ink-secondary">Чат с менеджером</span></nav>
    <h1 className="font-display text-36 font-bold text-ink max-vsm:text-28 flex items-center gap-3"><MessageCircle aria-hidden="true" className="size-7 text-brand-green" />Чат с менеджером</h1></>}
    <p className="text-14 text-ink-secondary">Задайте вопрос о товаре или заказе. Не передавайте пароли и банковские коды.</p>
    {error && <div role="alert" className="text-brand-red">{error} <button type="button" className="underline" disabled={pending} onClick={() => void load()}>Обновить чат</button></div>}
    {pollError && <p role="status">Связь прервана, повторяем проверку. <button disabled={pending} onClick={() => void load()} className="underline">Обновить</button></p>}
    {session && <p className="text-12 text-ink-secondary" data-testid="support-client-type">{session.authenticated ? `Покупатель${user?.name ? ' · ' + user.name : ''}. Обращение связано с вашим аккаунтом.` : 'Гость. Переписка доступна в этой сессии и сохранится при входе в аккаунт.'}</p>}
    {!session ? <p role="status">Открываем чат…</p> : <div className={popup ? "min-w-0 flex flex-col gap-3" : "grid grid-cols-[260px_minmax(0,1fr)] max-md:grid-cols-1 gap-4"}>
      <aside className="space-y-3 min-w-0"><Button size={popup ? "xs" : "sm"} fullWidth onClick={() => choose()} disabled={pending}>Новое обращение</Button>
        {popup ? <details className="rounded-btn border border-surface-border p-2"><summary className="cursor-pointer text-14">Мои обращения ({conversations.length})</summary><div className="space-y-2 pt-2">{conversations.map(row => <button key={row.id} type="button" aria-pressed={active === row.id} disabled={pending} className={`w-full text-left rounded-popover border p-4 [overflow-wrap:anywhere] text-14 ${active === row.id ? 'border-brand-green bg-surface-grey' : 'border-surface-border bg-surface'}`} onClick={() => choose(row)}>Обращение №{row.id} · {labels[row.state]}{row.unread ? ' · Новый ответ' : ''}</button>)}
        </div></details> : <>{conversations.map(row => <button key={row.id} type="button" aria-pressed={active === row.id} disabled={pending} className={`w-full text-left rounded-popover border p-4 [overflow-wrap:anywhere] text-14 ${active === row.id ? 'border-brand-green bg-surface-grey' : 'border-surface-border bg-surface'}`} onClick={() => choose(row)}>Обращение №{row.id} · {labels[row.state]}{row.unread ? ' · Новый ответ' : ''}</button>)}</>}
        {listBefore && <Button size="xs" variant="outline" disabled={listBusy} onClick={() => void moreConversations()}>Предыдущие обращения</Button>}
      </aside>
      <section className={popup ? "min-w-0 space-y-3 rounded-popover border border-surface-border bg-surface p-3" : "min-w-0 space-y-4 rounded-popover border border-surface-border bg-surface p-6 max-vsm:p-4"} aria-label="Переписка">
        <h2 className="font-semibold">{selected ? `Обращение №${selected.id} · ${labels[selected.state]}` : unavailable ? 'Обращение недоступно' : opening ? 'Открываем обращение…' : 'Новое обращение'}</h2>
        {before && active && <Button size="xs" variant="outline" disabled={historyBusy} onClick={() => void moreMessages()}>Предыдущие сообщения</Button>}
        <ul className={popup ? "space-y-2 max-h-[30dvh] overflow-y-auto overscroll-contain" : "space-y-3 max-h-[50vh] overflow-y-auto"} aria-live="polite">{messages.map(row => <li key={row.id} className={`rounded-btn p-3 min-w-0 ${row.author === 'manager' ? 'bg-surface-grey' : 'border'}`}><p className="font-semibold text-14">{row.author === 'manager' ? 'Менеджер' : 'Вы'}</p><p className="whitespace-pre-wrap [overflow-wrap:anywhere]">{row.body}</p><time className="text-12 text-ink-secondary" dateTime={row.created_at}>{new Date(row.created_at).toLocaleString('ru-RU')}</time></li>)}</ul>
        {opening ? <p role="status">Загружаем переписку…</p> : unavailable ? <p>Выберите другое обращение или начните новое.</p> : selected?.state === 'closed' ? <p>Обращение закрыто. При необходимости начните новое.</p> : <form onSubmit={submit} className="space-y-3">
          {!selected && topic && <div className="rounded-btn bg-surface-grey p-3 space-y-2" aria-label="Тема обращения">
            <p className="text-14"><strong>Тема:</strong> {SERVICE_TOPICS[topic]}</p>
            <p className="text-12 text-ink-secondary">Менеджер получит сообщение с выбранной темой. Отправка не отменяет заказ и не запускает возврат денег. Не передавайте банковские коды, пароли и реквизиты карты.</p>
            {!popup && <p className="text-12"><Link to={topic === 'warranty' ? '/guarantee' : '/returns'} className="underline">Условия и другие способы обращения</Link></p>}
          </div>}
          {!selected && topic && session.authenticated && user && <ServiceOrderSelect key={user.id + ':' + topic} userId={user.id} selected={orderNumber} disabled={pending} onSelect={number => { setOrderNumber(number); nonce.current = null; if (draft) { draft.current.orderNumber = number; draft.current.nonce = null; } }} />}
          {!selected && topic && !session.authenticated && <p className="text-12 text-ink-secondary">Если номер заказа известен, напишите его в сообщении. Вход в аккаунт не обязателен.</p>}
          {!selected && !session.authenticated && <fieldset className="space-y-2 rounded-btn bg-surface-grey p-3">
            <legend className="text-14 font-semibold">Контакты гостя</legend>
            <div className="grid gap-2 sm:grid-cols-2 max-vsm:grid-cols-1">
              <label className="block min-w-0 text-14">Имя <span aria-hidden="true">*</span><input aria-label="Имя" autoComplete="given-name" required maxLength={80} disabled={pending} value={guestContact.first_name} onChange={e => changeGuestContact('first_name', e.target.value)} className="mt-1 w-full min-w-0 rounded-btn border border-surface-border bg-surface px-3 py-2 outline-none focus:border-brand-green" /></label>
              <label className="block min-w-0 text-14">Фамилия<input aria-label="Фамилия" autoComplete="family-name" maxLength={80} disabled={pending} value={guestContact.last_name ?? ''} onChange={e => changeGuestContact('last_name', e.target.value)} className="mt-1 w-full min-w-0 rounded-btn border border-surface-border bg-surface px-3 py-2 outline-none focus:border-brand-green" /></label>
              <label className="block min-w-0 text-14">Отчество<input aria-label="Отчество" autoComplete="additional-name" maxLength={80} disabled={pending} value={guestContact.patronymic ?? ''} onChange={e => changeGuestContact('patronymic', e.target.value)} className="mt-1 w-full min-w-0 rounded-btn border border-surface-border bg-surface px-3 py-2 outline-none focus:border-brand-green" /></label>
              <label className="block min-w-0 text-14">Email <span aria-hidden="true">*</span><input aria-label="Email" type="email" autoComplete="email" required maxLength={254} disabled={pending} value={guestContact.email} onChange={e => changeGuestContact('email', e.target.value)} className="mt-1 w-full min-w-0 rounded-btn border border-surface-border bg-surface px-3 py-2 outline-none focus:border-brand-green" /></label>
            </div>
            <p className="text-12 text-ink-secondary">* Обязательные поля. Email передаётся менеджеру как непроверенный контакт и не оформляет подписку на рассылку.</p>
          </fieldset>}
          <label className="block" htmlFor="support-message">Сообщение</label><textarea id="support-message" className="block w-full resize-y scroll-mb-28 rounded-btn border border-surface-border bg-surface px-5 py-3.5 text-14 outline-none focus:border-brand-green" maxLength={messageLimit} rows={popup ? 3 : 4} value={text} onChange={e => { textRef.current = e.target.value; setText(e.target.value); nonce.current = null; if (draft) { draft.current.text = e.target.value; draft.current.nonce = null; } }} disabled={pending} required />
          {!selected && session.challenge && <label className="block">{session.challenge.question}<input className="block w-full max-w-[180px] rounded-btn border border-surface-border bg-surface px-4 py-2 text-14" type="text" inputMode="numeric" pattern="[0-9]{1,2}" required value={answer} onChange={e => setAnswer(e.target.value)} /></label>}
          {text.trim().length > messageLimit && <p role="status" className="text-14 text-brand-red">Сократите сообщение: часть длины занимает тема или номер заказа.</p>}
          <Button type="submit" size="sm" className="scroll-mb-28" disabled={pending || !text.trim() || text.trim().length > messageLimit || (!selected && !session.authenticated && (!guestContact.first_name.trim() || !guestContact.email.trim()))} isLoading={pending}>Отправить</Button></form>}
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
