import { useState } from 'react';
import useSWRInfinite from 'swr/infinite';
import { Link } from 'react-router-dom';
import { api, type CustomerNotificationPage } from '../../lib/api';
import { runSessionRead, runSessionTask } from '../../lib/session-queue';
import Button from '../../components/ui/primitives/Button';
import { AccountDataError } from './AccountDataError';

export default function AccountNotificationInbox({ ownerId, onReadCount }: { ownerId: number; onReadCount: (count: number) => void }) {
  const [unread, setUnread] = useState(false);
  const [pending, setPending] = useState<string | null>(null);
  const [failed, setFailed] = useState(false);
  const getKey = (index: number, previous: CustomerNotificationPage | null) => {
    if (index && !previous?.meta.next_cursor) return null;
    return ['customer-notifications', ownerId, unread, previous?.meta.next_cursor ?? null] as const;
  };
  const { data, error, isLoading, isValidating, size, setSize, mutate } = useSWRInfinite(
    getKey,
    ([, , filter, cursor]) => runSessionRead(() => api.customerNotifications.list(filter, cursor)),
    { keepPreviousData: false, shouldRetryOnError: false, focusThrottleInterval: 10000, dedupingInterval: 10000 },
  );
  const items = [...new Map(data?.flatMap(page => page.data).map(row => [row.id, row]) ?? []).values()];
  async function mark(id: string, read: boolean) {
    if (pending) return;
    setPending(id);
    setFailed(false);
    try {
      const result = await runSessionTask(() => api.customerNotifications.read(id, read));
      onReadCount(result.unread_count);
      await mutate(pages => pages?.map(page => ({ ...page,
        data: page.data.map(row => row.id === id ? { ...row, read_at: result.read_at } : row)
          .filter(row => !unread || row.read_at === null),
      })), { revalidate: true });
    } catch { setFailed(true); }
    finally { setPending(null); }
  }
  return <section aria-label="История уведомлений" className="space-y-4 rounded-popover border border-surface-border p-6 max-vsm:p-4">
    <div className="flex flex-wrap gap-2">
      <Button type="button" size="xs" variant={unread ? 'outline' : 'primary'} onClick={() => setUnread(false)} aria-pressed={!unread} disabled={pending !== null}>Все</Button>
      <Button type="button" size="xs" variant={unread ? 'primary' : 'outline'} onClick={() => setUnread(true)} aria-pressed={unread} disabled={pending !== null}>Непрочитанные</Button>
      <Button type="button" size="xs" variant="outline" onClick={() => void mutate()} disabled={isValidating}>Обновить</Button>
    </div>
    {error && <AccountDataError label="Не удалось загрузить уведомления" onRetry={() => mutate()} />}
    {failed && <p role="alert" className="text-brand-red">Не удалось обновить отметку. Повторите действие.</p>}
    {isLoading && <p role="status">Загрузка уведомлений…</p>}
    {!isLoading && !error && !items.length && <p className="text-ink-secondary">{unread ? 'Нет непрочитанных уведомлений.' : 'Уведомлений пока нет.'}</p>}
    <ul className="space-y-3">
      {items.map(item => {
        const target = item.target;
        const path = target && /^[1-9][0-9]*$/.test(target.id) && ((target.type === 'order' && target.web_path === `/orders/${target.id}`) || (target.type === 'support_conversation' && target.web_path === `/support?conversation=${target.id}`)) ? target.web_path : null;
        return <li key={item.id} className={`min-w-0 space-y-3 rounded-btn border p-4 ${item.read_at ? 'border-surface-border' : 'border-brand-green bg-surface-grey'}`}>
          <div className="flex flex-wrap items-start justify-between gap-2"><h2 className="font-semibold [overflow-wrap:anywhere]">{item.title}</h2><time className="text-12 text-ink-secondary" dateTime={item.occurred_at}>{new Date(item.occurred_at).toLocaleString('ru-RU')}</time></div>
          <p className="text-12 text-ink-secondary">{item.type.startsWith('promotion.') ? 'Акции и предложения' : item.type.startsWith('support.') ? 'Обращения покупателей' : 'Заказы'}</p><p className="text-14 [overflow-wrap:anywhere]">{item.body}</p>
          <div className="flex flex-wrap items-center gap-3">
            {path && <Link className="text-brand-green underline" to={path}>{target?.type === 'support_conversation' ? 'Открыть обращение' : 'Открыть заказ'}</Link>}
            <Button type="button" size="xs" variant="outline" disabled={pending !== null} onClick={() => void mark(item.id, item.read_at === null)}>{item.read_at ? 'Отметить непрочитанным' : 'Отметить прочитанным'}</Button>
          </div>
        </li>;
      })}
    </ul>
    {data?.at(-1)?.meta.has_more && <Button type="button" size="xs" variant="outline" disabled={isValidating} onClick={() => void setSize(size + 1)}>Показать ещё</Button>}
  </section>;
}
