import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { SWRConfig } from 'swr';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { api, type CustomerNotification } from '../../lib/api';
import AccountNotificationInbox from './AccountNotificationInbox';

vi.mock('../../lib/api', () => ({ api: { customerNotifications: { list: vi.fn(), read: vi.fn() } } }));
const row: CustomerNotification = { id: '90', type: 'order.created', schema_version: 1, title: 'Заказ оформлен', body: 'Номер заказа: ORD20261224000002.', occurred_at: '2026-12-24T11:00:00Z', created_at: '2026-12-24T11:00:00Z', read_at: null, target: { type: 'order', id: '21', web_path: '/orders/21' } };
const page = (data: CustomerNotification[], next_cursor: string | null = null) => ({ data, meta: { next_cursor, has_more: next_cursor !== null } });
function open() {
  const onReadCount = vi.fn();
  render(<SWRConfig value={{ provider: () => new Map(), shouldRetryOnError: false }}><MemoryRouter><AccountNotificationInbox ownerId={1} onReadCount={onReadCount} /></MemoryRouter></SWRConfig>);
  return onReadCount;
}
afterEach(cleanup);
beforeEach(() => vi.resetAllMocks());
it('shows a real target, keeps read confirmation, and loads a cursor page', async () => {
  let current = row;
  vi.mocked(api.customerNotifications.list).mockImplementation(async (_unread, cursor) => cursor ? page([{ ...row, id: '89', title: 'Второе уведомление', target: { ...row.target!, web_path: 'https://other.invalid' } }]) : page([current], 'opaque'));
  vi.mocked(api.customerNotifications.read).mockImplementation(async (id, read) => {
    current = { ...row, read_at: read ? '2026-12-24T11:01:00Z' : null };
    return { id, read_at: current.read_at, unread_count: read ? 0 : 1 };
  });
  const onReadCount = open();
  expect(await screen.findByRole('link', { name: 'Открыть заказ' })).toHaveAttribute('href', '/orders/21');
  fireEvent.click(screen.getByRole('button', { name: 'Показать ещё' }));
  expect(await screen.findByRole('heading', { name: 'Второе уведомление' })).toBeInTheDocument();
  expect(screen.getAllByRole('link', { name: 'Открыть заказ' })).toHaveLength(1);
  fireEvent.click(screen.getAllByRole('button', { name: 'Отметить прочитанным' })[0]);
  await waitFor(() => expect(onReadCount).toHaveBeenCalledWith(0));
  expect(await screen.findByRole('button', { name: 'Отметить непрочитанным' })).toBeInTheDocument();
});
it('shows a recoverable error without pretending that a message was read', async () => {
  vi.mocked(api.customerNotifications.list).mockResolvedValue(page([row]));
  vi.mocked(api.customerNotifications.read).mockRejectedValue(new Error('offline'));
  const onReadCount = open();
  fireEvent.click(await screen.findByRole('button', { name: 'Отметить прочитанным' }));
  expect(await screen.findByRole('alert')).toHaveTextContent('Не удалось обновить отметку');
  expect(screen.getByRole('button', { name: 'Отметить прочитанным' })).toBeInTheDocument();
  expect(onReadCount).not.toHaveBeenCalled();
});

it('groups dated rows and refreshes the other filter after the server confirms the mark', async () => {
  let current = row;
  const yesterday = { ...row, id: '89', title: 'Вчерашнее уведомление', occurred_at: '2026-12-23T12:00:00Z', read_at: '2026-12-23T12:01:00Z' };
  vi.mocked(api.customerNotifications.list).mockImplementation(async (filter) => page(filter ? (current.read_at ? [] : [current]) : [current, yesterday]));
  vi.mocked(api.customerNotifications.read).mockImplementation(async (id, read) => {
    current = { ...current, read_at: read ? '2026-12-24T11:01:00Z' : null };
    return { id, read_at: current.read_at, unread_count: read ? 0 : 1 };
  });
  open();
  expect(await screen.findByText('Вчерашнее уведомление')).toBeInTheDocument();
  expect(screen.getAllByRole('heading', { level: 2 })).toHaveLength(2);
  fireEvent.click(screen.getByRole('button', { name: 'Непрочитанные' }));
  await waitFor(() => expect(screen.queryByText('Вчерашнее уведомление')).not.toBeInTheDocument());
  fireEvent.click(screen.getByRole('button', { name: 'Отметить прочитанным' }));
  expect(await screen.findByText('Нет непрочитанных уведомлений.')).toBeInTheDocument();
  fireEvent.click(screen.getByRole('button', { name: 'Все' }));
  const readButtons = await screen.findAllByRole('button', { name: 'Отметить непрочитанным' });
  expect(readButtons).toHaveLength(2);
  fireEvent.click(readButtons[0]);
  await screen.findByRole('button', { name: 'Отметить прочитанным' });
  fireEvent.click(screen.getByRole('button', { name: 'Непрочитанные' }));
  await screen.findByRole('heading', { name: 'Заказ оформлен' });
});

it('renders distinct payment, delivery, cancellation review and refund facts on the actual order link', async () => {
  const facts = [
    ['order.paid', 'Оплата заказа подтверждена'], ['order.shipped', 'Заказ передан в доставку'],
    ['order.cancellation_requested', 'Заявка на отмену заказа принята'],
    ['order.cancellation_reviewed', 'Заявка на отмену заказа рассмотрена'],
    ['order.cancelled', 'Заказ отменён'], ['order.refund_confirmed', 'Возврат по заказу подтверждён'],
  ];
  vi.mocked(api.customerNotifications.list).mockResolvedValue(page(facts.map(([type, title], index) => ({ ...row, type, title, id: String(100 + index) }))));
  open();
  for (const [, title] of facts) expect(await screen.findByRole('heading', { name: title })).toBeVisible();
  expect(screen.getAllByRole('link', { name: 'Открыть заказ' })).toHaveLength(facts.length);
  expect(screen.getAllByRole('link', { name: 'Открыть заказ' }).every(link => link.getAttribute('href') === '/orders/21')).toBe(true);
});
