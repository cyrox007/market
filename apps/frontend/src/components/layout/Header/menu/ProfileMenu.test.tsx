import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter, useLocation } from 'react-router-dom';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import useSWR, { SWRConfig } from 'swr';
import { runSessionTask } from '../../../../lib/session-queue';
import ProfileMenu from './ProfileMenu';

const state = vi.hoisted(() => ({ logout: vi.fn(), request: vi.fn(), summary: vi.fn(), list: vi.fn(), read: vi.fn() }));

vi.mock('../../../../hooks/useAuth', () => ({
  useAuth: () => ({ user: { id: 73, name: 'Покупатель' }, isLoading: false, logout: state.logout }),
}));
vi.mock('../../../../hooks/usePublicAuthSettings', () => ({
  usePublicAuthSettings: () => ({ loginEnabled: true, registrationEnabled: true }),
}));

vi.mock('../../../../hooks/useOrderSummary', () => ({ useOrderSummary: () => ({}) }));
vi.mock('../../../../lib/api', () => ({ api: { customerNotifications: { summary: state.summary, list: state.list, read: state.read } } }));
beforeEach(() => { state.summary.mockResolvedValue({ unread_count: 3 }); });
afterEach(() => { cleanup(); vi.clearAllMocks(); vi.unstubAllGlobals(); });

it('hands logout to the auth context without queuing a second session write around it', async () => {
  vi.stubGlobal('matchMedia', () => ({ matches: false, addEventListener: vi.fn(), removeEventListener: vi.fn() }));
  // AuthContext is the sole owner of the queue for its logout request.
  state.logout.mockImplementation(() => runSessionTask(async () => { state.request(); }));
  render(<MemoryRouter><ProfileMenu onAuth={vi.fn()} /></MemoryRouter>);

  fireEvent.click(screen.getByRole('button', { name: 'Кабинет' }));
  fireEvent.click(await screen.findByRole('button', { name: 'Выйти' }));

  await waitFor(() => expect(state.request).toHaveBeenCalledTimes(1));
  await waitFor(() => expect(screen.queryByRole('button', { name: 'Выходим…' })).not.toBeInTheDocument());
});

it('opens compact notifications as the second profile-menu level on the same route, returns focus, and closes on an exact target', async () => {
  vi.stubGlobal('matchMedia', () => ({ matches: false, addEventListener: vi.fn(), removeEventListener: vi.fn() }));
  state.list.mockResolvedValue({ data: [{ id: '90', type: 'order.created', schema_version: 1, title: 'Заказ оформлен', body: 'Номер заказа: ORD00001.', occurred_at: '2026-12-24T11:00:00Z', created_at: '2026-12-24T11:00:00Z', read_at: null, target: { type: 'order', id: '21', web_path: '/orders/21' } }], meta: { next_cursor: null, has_more: false } });
  state.read.mockResolvedValue({ id: '90', read_at: '2026-12-24T11:01:00Z', unread_count: 2 });
  function Location() { return <span data-testid="location">{useLocation().pathname}</span>; }
  render(<SWRConfig value={{ provider: () => new Map(), shouldRetryOnError: false }}><MemoryRouter initialEntries={['/catalog']}><ProfileMenu onAuth={vi.fn()} unreadCount={3} /><Location /></MemoryRouter></SWRConfig>);
  expect(screen.getByRole('button', { name: 'Кабинет' })).toHaveTextContent('3');
  expect(screen.getByRole('button', { name: 'Кабинет' })).toHaveAttribute('aria-description', 'Непрочитанных уведомлений: 3');
  fireEvent.click(screen.getByRole('button', { name: 'Кабинет' }));
  const open = await screen.findByRole('button', { name: /Уведомления/ });
  await waitFor(() => expect(open).toHaveTextContent('3'));
  expect(state.list).not.toHaveBeenCalled();
  fireEvent.click(open);
  expect(await screen.findByRole('heading', { name: 'Заказ оформлен' })).toBeVisible();
  expect(screen.getByTestId('location')).toHaveTextContent('/catalog');
  const back = screen.getByRole('button', { name: 'Назад в кабинет' });
  expect(back).toHaveFocus();
  fireEvent.click(screen.getByRole('button', { name: 'Отметить прочитанным' }));
  await waitFor(() => expect(state.read).toHaveBeenCalledWith('90', true));
  fireEvent.click(back);
  expect(await screen.findByRole('button', { name: /Уведомления/ })).toHaveFocus();
  expect(screen.getByRole('button', { name: /Уведомления/ })).toHaveTextContent('2');
  fireEvent.click(screen.getByRole('button', { name: /Уведомления/ }));
  fireEvent.click(await screen.findByRole('link', { name: 'Открыть заказ' }));
  await waitFor(() => expect(screen.getByTestId('location')).toHaveTextContent('/orders/21'));
  expect(screen.getByRole('button', { name: 'Кабинет' })).toHaveAttribute('aria-expanded', 'false');
});

it('refreshes the shared header count and list when a new message arrives before an explicit refresh', async () => {
  vi.stubGlobal('matchMedia', () => ({ matches: false, addEventListener: vi.fn(), removeEventListener: vi.fn() }));
  const event = { id: '90', type: 'order.created', schema_version: 1, title: 'Заказ оформлен', body: 'Синтетическое уведомление', occurred_at: '2026-12-24T11:00:00Z', created_at: '2026-12-24T11:00:00Z', read_at: null, target: null };
  state.list.mockResolvedValue({ data: [event], meta: { next_cursor: null, has_more: false } });
  function Header() {
    const { data } = useSWR(['customer-notifications-summary', 73], () => state.summary());
    return <ProfileMenu onAuth={vi.fn()} unreadCount={data?.unread_count} />;
  }
  render(<SWRConfig value={{ provider: () => new Map(), shouldRetryOnError: false }}><MemoryRouter><Header /></MemoryRouter></SWRConfig>);
  const icon = await screen.findByRole('button', { name: 'Кабинет' });
  await waitFor(() => expect(icon).toHaveAttribute('aria-description', 'Непрочитанных уведомлений: 3'));
  fireEvent.click(icon);
  fireEvent.click(await screen.findByRole('button', { name: /Уведомления/ }));
  expect(await screen.findByRole('heading', { name: 'Заказ оформлен' })).toBeVisible();
  state.summary.mockResolvedValue({ unread_count: 7 });
  state.list.mockResolvedValue({ data: [{ ...event, id: '91', type: 'support.reply', title: 'Менеджер ответил' }, event], meta: { next_cursor: null, has_more: false } });
  fireEvent.click(screen.getByRole('button', { name: 'Обновить' }));
  expect(await screen.findByRole('heading', { name: 'Менеджер ответил' })).toBeVisible();
  await waitFor(() => expect(icon).toHaveAttribute('aria-description', 'Непрочитанных уведомлений: 7'));
  expect(screen.getByRole('button', { name: /Непрочитанные/ })).toHaveTextContent('7');
  fireEvent.click(screen.getByRole('button', { name: 'Назад в кабинет' }));
  expect(screen.getByRole('button', { name: /Уведомления/ })).toHaveTextContent('7');
});
