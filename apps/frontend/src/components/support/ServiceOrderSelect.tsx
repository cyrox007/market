import { useState } from 'react';
import { Link } from 'react-router-dom';
import useSWR from 'swr';
import { api } from '../../lib/api';
import { runSessionRead } from '../../lib/session-queue';
import Button from '../ui/primitives/Button';

export default function ServiceOrderSelect({ userId, selected, disabled, onSelect }: {
  userId: number;
  selected: string | null;
  disabled: boolean;
  onSelect: (number: string | null) => void;
}) {
  const [page, setPage] = useState(1);
  // Тот же авторизованный compact-список, что в «Моих заказах»; URL
  // обращения не задаёт ID заказа, а сервер ограничивает выборку владельцем.
  const orders = useSWR(['account', userId, 'compact-orders', 'all', page],
    () => runSessionRead(() => api.orders.listCompact({ page, per_page: 10 })),
    { keepPreviousData: false, shouldRetryOnError: false });
  const rows = orders.data?.data ?? [];
  const visible = rows.filter(row => typeof row.number === 'string' && row.number.length > 0 && row.number.length <= 120 && !/[\r\n]/.test(row.number));
  const selectedRow = visible.find(row => row.number === selected);

  return <fieldset className="min-w-0 space-y-2 rounded-btn bg-surface-grey p-3" disabled={disabled}>
    <legend className="text-14 font-semibold">Заказ (необязательно)</legend>
    {selected && <p className="break-words text-14">Выбран заказ №{selected} <button type="button" className="underline" onClick={() => onSelect(null)}>Сбросить</button></p>}
    {orders.error ? <p role="status" className="text-14">Не удалось загрузить заказы. <button onClick={() => void orders.mutate()} type="button" className="underline">Повторить</button></p> : !orders.data ? <p role="status" className="text-14">Загружаем заказы…</p> : visible.length ? <>
      <label className="block min-w-0 text-14" htmlFor="support-service-order">Выбрать из моих заказов</label>
      <select id="support-service-order" className="block w-full min-w-0 rounded-btn border border-surface-border bg-surface px-3 py-2 text-14" value={selectedRow ? String(selectedRow.id) : ''} onChange={(event) => {
        const row = visible.find(item => String(item.id) === event.target.value);
        if (row) onSelect(row.number);
        else if (!event.target.value) onSelect(null);
      }}>
        <option value="">Не выбирать</option>
        {visible.map(order => <option key={order.id} value={String(order.id)}>№{order.number}</option>)}
      </select>
    </> : <p className="text-14">На этой странице нет заказов.</p>}
    {orders.data && (page > 1 || page < orders.data.meta.last_page) && <div className="flex flex-wrap items-center gap-2 text-14">
      <Button size="xs" variant="outline" disabled={page === 1} onClick={() => setPage(current => current - 1)}>Назад</Button>
      <span>Страница {page}</span>
      <Button size="xs" variant="outline" disabled={page >= orders.data.meta.last_page} onClick={() => setPage(current => current + 1)}>Далее</Button>
    </div>}
    <p className="text-12 text-ink-secondary">Номер заказа будет добавлен к сообщению. Можно сообщить его вручную или продолжить без номера. <Link className="underline" to="/orders">Мои заказы</Link></p>
  </fieldset>;
}
