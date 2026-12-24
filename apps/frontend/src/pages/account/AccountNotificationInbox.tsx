import { useId, useState } from 'react';
import useSWRInfinite from 'swr/infinite';
import { Link } from 'react-router-dom';
import { Bell, Check, ChevronRight, CreditCard, Mail, MessageCircle, Package, RefreshCw, Tag, Truck, Undo2, XCircle } from 'lucide-react';
import { api, type CustomerNotification, type CustomerNotificationPage } from '../../lib/api';
import { runSessionRead, runSessionTask } from '../../lib/session-queue';
import Button from '../../components/ui/primitives/Button';
import IconButton from '../../components/ui/primitives/IconButton';
import Icon from '../../components/ui/icons/Icon';
import { AccountDataError } from './AccountDataError';

function presentation(type: string) {
  if (type.startsWith('support.')) return { icon: MessageCircle };
  if (type.startsWith('promotion.')) return { icon: Tag };
  if (type === 'order.refund_confirmed') return { icon: Undo2 };
  if (['order.awaiting_payment', 'order.paid'].includes(type)) return { icon: CreditCard };
  if (['order.shipped', 'order.in_transit', 'order.delivered'].includes(type)) return { icon: Truck };
  if (type === 'order.cancelled' || type.startsWith('order.cancellation_')) return { icon: XCircle };
  if (type.startsWith('order.')) return { icon: Package };
  return { icon: Bell };
}

function groupDate(value: string) {
  const date = new Date(value);
  const today = new Date();
  const yesterday = new Date(today);
  yesterday.setDate(yesterday.getDate() - 1);
  const label = date.toLocaleDateString('ru-RU', { day: 'numeric', month: 'long', ...(date.getFullYear() === today.getFullYear() ? {} : { year: 'numeric' }) });
  if (date.toDateString() === today.toDateString()) return `Сегодня, ${label}`;
  if (date.toDateString() === yesterday.toDateString()) return `Вчера, ${label}`;
  return label;
}

export default function AccountNotificationInbox({ ownerId, onReadCount, unreadCount, compact = false, onNavigate, onRefreshCount }: { ownerId: number; onReadCount: (count: number) => void; unreadCount?: number; compact?: boolean; onNavigate?: () => void; onRefreshCount?: () => Promise<unknown> }) {
  const [unread, setUnread] = useState(false);
  const instance = useId();
  const [revisions, setRevisions] = useState({ all: 0, unread: 0 });
  const [pending, setPending] = useState<string | null>(null);
  const [failed, setFailed] = useState(false);
  const [refreshing, setRefreshing] = useState(false);
  const [refreshCountFailed, setRefreshCountFailed] = useState(false);
  const getKey = (index: number, previous: CustomerNotificationPage | null) => {
    if (index && !previous?.meta.next_cursor) return null;
    return ['customer-notifications', ownerId, unread, previous?.meta.next_cursor ?? null, instance, revisions[unread ? 'unread' : 'all']] as const;
  };
  const { data, error, isLoading, isValidating, size, setSize, mutate } = useSWRInfinite(
    getKey,
    ([, , filter, cursor]) => runSessionRead(() => api.customerNotifications.list(filter, cursor)),
    { keepPreviousData: false, shouldRetryOnError: false, focusThrottleInterval: 10000, dedupingInterval: 10000 },
  );
  const items = [...new Map(data?.flatMap(page => page.data).map(row => [row.id, row]) ?? []).values()];
  const groups = new Map<string, CustomerNotification[]>();
  for (const item of items) {
    const day = groupDate(item.occurred_at);
    if (!groups.has(day)) groups.set(day, []);
    groups.get(day)!.push(item);
  }
  async function refresh() {
    if (refreshing) return;
    setRefreshing(true);
    setRefreshCountFailed(false);
    try {
      // Список и неизменный общий summary владельца обновляются одной командой, без дополнительного polling.
      const [, summary] = await Promise.allSettled([mutate(), onRefreshCount?.()]);
      setRefreshCountFailed(summary.status === 'rejected');
    } finally { setRefreshing(false); }
  }
  async function mark(id: string, read: boolean) {
    if (pending) return;
    setPending(id);
    setFailed(false);
    try {
      const result = await runSessionTask(() => api.customerNotifications.read(id, read));
      onReadCount(result.unread_count);
      // После подтверждения сервером противоположный фильтр получает новый снимок, а не сохранённую до изменения страницу.
      setRevisions(previous => unread ? { ...previous, all: previous.all + 1 } : { ...previous, unread: previous.unread + 1 });
      await mutate(pages => pages?.map(page => ({ ...page,
        data: page.data.map(row => row.id === id ? { ...row, read_at: result.read_at } : row)
          .filter(row => !unread || row.read_at === null),
      })), { revalidate: true });
    } catch { setFailed(true); }
    finally { setPending(null); }
  }
  return <section aria-label="История уведомлений" className={compact ? "space-y-3" : "space-y-5"}>
    <div className="flex flex-wrap items-center justify-between gap-3">
      <div role="group" aria-label="Фильтр уведомлений" className="flex flex-wrap gap-2">
        {[{ value: false, label: 'Все' }, { value: true, label: 'Непрочитанные' }].map(filter => <Button
          key={String(filter.value)} type="button" size="sm" variant={unread === filter.value ? 'primary' : 'outline'} aria-pressed={unread === filter.value} disabled={pending !== null}
          onClick={() => setUnread(filter.value)}
          className={compact ? "px-3 text-12 h-9" : "px-4"}>
          {filter.label}{filter.value && unreadCount !== undefined && <span className="rounded-full bg-surface-grey px-2 text-12 font-semibold tabular-nums text-ink">{unreadCount}</span>}
        </Button>)}
      </div>
      {!compact && <Button size="sm" variant="outline" aria-label="Обновить" title="Обновить" onClick={() => void refresh()} disabled={isValidating || refreshing || pending !== null} leftIcon={<Icon name={RefreshCw} className={`size-4 ${(isValidating || refreshing) ? 'animate-spin motion-reduce:animate-none' : ''}`} />} className="max-vsm:hidden">Обновить</Button>}
      <IconButton label="Обновить" title="Обновить" size="md" variant="white" className={compact ? "border border-surface-border size-9" : "border border-surface-border vsm:hidden"} onClick={() => void refresh()} disabled={isValidating || refreshing || pending !== null}><Icon name={RefreshCw} className={`size-4 ${(isValidating || refreshing) ? 'animate-spin motion-reduce:animate-none' : ''}`} /></IconButton>
    </div>
    {error && <AccountDataError label="Не удалось загрузить уведомления" onRetry={refresh} />}
    {refreshCountFailed && <AccountDataError label="Не удалось обновить количество уведомлений" onRetry={refresh} />}
    {failed && <p role="alert" className="text-brand-red">Не удалось обновить отметку. Повторите действие.</p>}
    {isLoading && <div role="status" aria-label="Загрузка уведомлений" className="space-y-3">
      {Array.from({ length: 3 }, (_, i) => <div key={i} aria-hidden="true" className="flex items-center gap-3 py-4">
        <span className="size-12 shrink-0 animate-pulse rounded-full bg-surface-grey motion-reduce:animate-none" />
        <span className="min-w-0 flex-1 space-y-2"><span className="block h-4 w-44 max-w-full animate-pulse rounded bg-surface-grey motion-reduce:animate-none" /><span className="block h-4 w-80 max-w-full animate-pulse rounded bg-surface-grey motion-reduce:animate-none" /></span>
      </div>)}
    </div>}
    {!isLoading && !error && !items.length && <section className="flex flex-col items-center gap-3 rounded-popover bg-surface-grey px-6 py-10 text-center">
      <span className="flex size-14 items-center justify-center rounded-full bg-surface"><Icon name={Bell} className="size-6" /></span>
      <h2 className="text-20 font-semibold">{unread ? 'Нет непрочитанных уведомлений.' : 'Уведомлений пока нет.'}</h2>
      <p className="text-14 text-ink-secondary">{unread ? 'Все новые сообщения уже просмотрены.' : 'Здесь появятся обновления по заказам, обращениям и предложениям.'}</p>
      {unread && <Button variant="outline" size="xs" onClick={() => setUnread(false)}>Показать все</Button>}
    </section>}
    {[...groups].map(([day, rows]) => <section key={day} aria-label={day} className="space-y-2">
      <h2 className={compact ? "text-12 text-ink-secondary" : "text-14 text-ink-secondary"}>{day}</h2>
      <ul className="divide-y divide-surface-border border-b border-surface-border">
        {rows.map(item => {
          const target = item.target;
          const path = target && /^[1-9][0-9]*$/.test(target.id) && ((target.type === 'order' && target.web_path === `/orders/${target.id}`) || (target.type === 'support_conversation' && target.web_path === `/support?conversation=${target.id}`)) ? target.web_path : null;
          const view = presentation(item.type);
          const action = item.read_at ? 'Отметить непрочитанным' : 'Отметить прочитанным';
          return <li key={item.id} className={`grid min-w-0 ${compact ? 'grid-cols-[auto_minmax(0,1fr)_auto] items-start gap-2 px-2 py-3' : 'grid-cols-[auto_minmax(0,1fr)_auto_auto] items-center gap-4 px-4 py-4 max-vsm:grid-cols-[auto_minmax(0,1fr)_auto] max-vsm:items-start max-vsm:gap-2.5 max-vsm:px-2'} ${item.read_at ? 'bg-surface' : 'bg-surface-grey'}`}>
            <span className={`flex shrink-0 items-center justify-center rounded-full ${compact ? 'size-9' : 'size-11 max-vsm:size-9'} ${item.read_at ? 'bg-surface-grey text-ink-secondary' : 'bg-brand-yellow text-ink'}`}>
              <Icon name={view.icon} className="size-5" />
            </span>
            <div className="min-w-0 space-y-1">
              <h3 className={`font-semibold leading-snug [overflow-wrap:anywhere] ${compact ? 'text-14' : 'text-16 max-vsm:text-14'}`}>{item.read_at ? item.title : <>{item.title.slice(0, item.title.lastIndexOf(' ') + 1)}<span className="inline-flex max-w-full items-center gap-1.5">{item.title.slice(item.title.lastIndexOf(' ') + 1)}<span aria-hidden="true" className="size-2 shrink-0 rounded-full bg-brand-green" /></span></>}</h3>{!item.read_at && <span className="sr-only">Непрочитанное уведомление</span>}
              <p className={`leading-normal text-ink-secondary [overflow-wrap:anywhere] ${compact ? 'text-12' : 'text-14'}`}>{item.body}</p>
            </div>
            {path ? <Link className={`inline-flex items-center gap-1 text-brand-green outline-none hover:underline focus-visible:ring-2 focus-visible:ring-brand-green ${compact ? 'col-start-2 row-start-2 text-12' : 'whitespace-nowrap text-14 max-vsm:col-start-2 max-vsm:row-start-2 max-vsm:whitespace-normal'}`} to={path} onClick={onNavigate}>{target?.type === 'support_conversation' ? 'Открыть обращение' : 'Открыть заказ'}<Icon name={ChevronRight} className="size-4 shrink-0" /></Link> : <span aria-hidden="true" className={compact ? "hidden" : "max-vsm:hidden"} />}
            <div className={`flex justify-end ${compact ? 'col-start-3 row-span-2 row-start-1 flex-col items-end gap-1' : 'items-center gap-3 max-vsm:col-start-3 max-vsm:row-span-2 max-vsm:row-start-1 max-vsm:flex-col max-vsm:items-end max-vsm:gap-1'}`}>
              <time className="whitespace-nowrap text-12 tabular-nums text-ink-secondary" dateTime={item.occurred_at}>{new Date(item.occurred_at).toLocaleTimeString('ru-RU', { hour: '2-digit', minute: '2-digit' })}</time>
              <IconButton label={action} title={action} size="md" variant={item.read_at ? 'grey' : 'white'} disabled={pending !== null} onClick={() => void mark(item.id, item.read_at === null)}><Icon name={item.read_at ? Mail : Check} className="size-4" /></IconButton>
            </div>
          </li>;
        })}
      </ul>
    </section>)}
    {data?.at(-1)?.meta.has_more && <div className="flex justify-center pt-2"><Button type="button" size="sm" variant="outline" disabled={isValidating} onClick={() => void setSize(size + 1)}>Показать ещё</Button></div>}
  </section>;
}
