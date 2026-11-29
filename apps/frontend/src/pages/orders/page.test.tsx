import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import { MemoryRouter, useLocation } from 'react-router-dom';
import { SWRConfig } from 'swr';
import { renderToString } from 'react-dom/server';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { api, type Order } from '../../lib/api';
import Orders from './page';

vi.mock('../../lib/api', () => ({ api: { orders: { summary: vi.fn(), listCompact: vi.fn() } } }));
vi.mock('../../hooks/useAuth', () => ({ useAuth: () => ({ user: { id: 1 } }) }));
vi.mock('../../hooks/usePageSeo', () => ({ usePageSeo: vi.fn() }));

const orders = [
  { id: 1, number: 'NEW', status: 'new', created_at: '2026-11-22', total: 100, presentation: { group: 'active', status: { code: 'new', label: 'Ожидает передачи' } } },
  { id: 2, number: 'DONE', status: 'delivered', created_at: '2026-11-21', total: 200 },
  { id: 3, number: 'CANCEL', status: 'cancelled', created_at: '2026-11-20', total: 300 },
] as Order[];
function Location() { return <output aria-label="Адрес">{useLocation().search}</output>; }
function open(url = '/orders') {
  return render(<SWRConfig value={{ provider: () => new Map(), dedupingInterval: 0, shouldRetryOnError: false }}><MemoryRouter initialEntries={[url]}><Location /><Orders /></MemoryRouter></SWRConfig>);
}
const response = (data: Order[], lastPage = 1) => ({
  data, meta: { current_page: 1, last_page: lastPage, total: data.length, per_page: 10 }, links: {}
} as unknown as Awaited<ReturnType<typeof api.orders.listCompact>>);
beforeEach(() => {
  vi.resetAllMocks();
  vi.mocked(api.orders.summary).mockResolvedValue({ total: 3, active: 1, completed: 1, cancelled: 1, last_order: null });
  vi.mocked(api.orders.listCompact).mockImplementation(async ({ group } = {}) =>
    response(group === 'active' ? [orders[0]] : group === 'completed' ? [orders[1]] : orders));
});
afterEach(cleanup);

it('filters by server groups, counts future statuses as active and keeps cancelled out of completed', async () => {
  open('/orders?from=profile');
  expect(await screen.findByRole('link', { name: 'Открыть заказ № NEW' })).toHaveAttribute('href', '/orders/1');
  expect(screen.getByText('Ожидает передачи')).toBeInTheDocument();
  fireEvent.click(screen.getByRole('button', { name: 'Активные 1' }));
  expect(screen.getByLabelText('Адрес')).toHaveTextContent('from=profile&group=active');
  expect(screen.queryByRole('link', { name: 'Открыть заказ № DONE' })).not.toBeInTheDocument();
  fireEvent.click(await screen.findByRole('button', { name: 'Завершённые 1' }));
  expect(await screen.findByRole('link', { name: 'Открыть заказ № DONE' })).toBeInTheDocument();
  expect(screen.queryByRole('link', { name: 'Открыть заказ № CANCEL' })).not.toBeInTheDocument();
  fireEvent.click(screen.getByRole('button', { name: 'Все 3' }));
  expect(await screen.findByRole('link', { name: 'Открыть заказ № CANCEL' })).toBeInTheDocument();
});

it('opens a filter directly and shows an empty filter without claiming history is empty', async () => {
  vi.mocked(api.orders.listCompact).mockResolvedValue(response([]));
  open('/orders?group=completed');
  expect(await screen.findByText('Завершённых заказов пока нет')).toBeInTheDocument();
  expect(screen.queryByText('У вас пока нет заказов')).not.toBeInTheDocument();
  expect(screen.getByRole('button', { name: 'Все 3' })).toBeInTheDocument();
});

it('distinguishes loading, failure, retry and confirmed empty history', async () => {
  let reject!: (reason: Error) => void;
  vi.mocked(api.orders.listCompact).mockImplementationOnce(() => new Promise((_, fail) => { reject = fail; }));
  open();
  expect(screen.getByRole('status', { name: 'Загрузка заказов' })).toBeInTheDocument();
  expect(screen.queryByText('У вас пока нет заказов')).not.toBeInTheDocument();
  await vi.waitFor(() => expect(reject).toBeTypeOf('function'));
  reject(new Error('offline'));
  expect(await screen.findByRole('alert')).toHaveTextContent('Не удалось загрузить заказы');
  vi.mocked(api.orders.listCompact).mockResolvedValue(response([]));
  fireEvent.click(within(screen.getByRole('alert')).getByRole('button', { name: 'Повторить' }));
  expect(await screen.findByText('У вас пока нет заказов')).toBeInTheDocument();
  expect(screen.getByRole('link', { name: 'Перейти в каталог' })).toHaveAttribute('href', '/catalog');
});

it('renders a loading state during SSR without issuing a session request', () => {
  const markup = renderToString(<SWRConfig value={{ provider: () => new Map() }}><MemoryRouter><Orders /></MemoryRouter></SWRConfig>);
  expect(markup).toContain('Загрузка заказов');
  expect(api.orders.listCompact).not.toHaveBeenCalled();
});

it('requests the page from the URL and resets it when changing groups', async () => {
  vi.mocked(api.orders.listCompact).mockResolvedValue(response(orders, 3));
  open('/orders?page=2');
  fireEvent.click(await screen.findByRole('button', { name: 'Далее' }));
  await vi.waitFor(() => expect(api.orders.listCompact).toHaveBeenCalledWith(expect.objectContaining({ page: 3 })));
  fireEvent.click(await screen.findByRole('button', { name: 'Активные 1' }));
  await vi.waitFor(() => expect(api.orders.listCompact).toHaveBeenCalledWith({ page: 1, per_page: 10, group: 'active' }));
});
