import { act, cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter, useNavigate } from 'react-router-dom';
import { SWRConfig } from 'swr';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { api, type SupportMessages, type SupportMessage } from '../../lib/api';
import Support from './page';

const auth = vi.hoisted(() => ({ user: null as null | { id: number; name: string } }));
vi.mock('../../hooks/useAuth', () => ({ useAuth: () => ({ user: auth.user }) }));
vi.mock('../../hooks/usePageSeo', () => ({ usePageSeo: vi.fn() }));
vi.mock('../../lib/api', () => ({ api: { orders: { listCompact: vi.fn() }, support: { session: vi.fn(), list: vi.fn(), start: vi.fn(), send: vi.fn(), messages: vi.fn(), read: vi.fn(), poll: vi.fn() } } }));
const conversation = { id: '12', state: 'new' as const, unread: false, updated_at: '2026-12-24T11:00:00Z' };
const message = { id: '21', author: 'customer' as const, body: 'Где заказ?', created_at: '2026-12-24T11:00:00Z' };
beforeEach(() => {
  vi.resetAllMocks();
  auth.user = null;
  vi.mocked(api.support.session).mockResolvedValue({ csrf: 'synthetic', authenticated: false, challenge: { id: 'challenge', question: 'Сколько будет 2 + 3?' } });
  vi.mocked(api.support.list).mockResolvedValue({ data: [], next_before: null });
  vi.mocked(api.support.start).mockResolvedValue({ conversation });
  vi.mocked(api.support.messages).mockResolvedValue({ conversation, data: [message], next_before: null });
  vi.mocked(api.support.read).mockResolvedValue({ ok: true });
  vi.mocked(api.support.poll).mockResolvedValue({ conversation, data: [] });
});
afterEach(cleanup);
it('shows guest challenge, sends once, reads the saved conversation', async () => {
  render(<MemoryRouter><Support /></MemoryRouter>);
  fireEvent.change(await screen.findByLabelText('Сообщение'), { target: { value: 'Где заказ?' } });
  fireEvent.change(screen.getByLabelText('Имя'), { target: { value: 'Тестовый гость' } });
  fireEvent.change(screen.getByLabelText('Email'), { target: { value: 'guest-support@example.test' } });
  fireEvent.change(screen.getByLabelText('Сколько будет 2 + 3?'), { target: { value: '5' } });
  fireEvent.click(screen.getByRole('button', { name: 'Отправить' }));
  expect(await screen.findByText('Где заказ?')).toBeInTheDocument();
  expect(api.support.start).toHaveBeenCalledWith('synthetic', expect.objectContaining({ body: 'Где заказ?', answer: 5, challenge_id: 'challenge', guest_contact: expect.objectContaining({ first_name: 'Тестовый гость', email: 'guest-support@example.test' }), nonce: expect.any(String) }), expect.any(AbortSignal));
  expect(api.support.start).toHaveBeenCalledTimes(1);
  expect(screen.queryByLabelText('Сколько будет 2 + 3?')).not.toBeInTheDocument();
});
it('reuses the same nonce when response was not confirmed', async () => {
  vi.mocked(api.support.start).mockRejectedValueOnce(new Error('offline'));
  render(<MemoryRouter><Support /></MemoryRouter>);
  fireEvent.change(await screen.findByLabelText('Сообщение'), { target: { value: 'Где заказ?' } });
  fireEvent.change(screen.getByLabelText('Имя'), { target: { value: 'Тестовый гость' } });
  fireEvent.change(screen.getByLabelText('Email'), { target: { value: 'guest-support@example.test' } });
  fireEvent.change(screen.getByLabelText('Сколько будет 2 + 3?'), { target: { value: '5' } });
  fireEvent.click(screen.getByRole('button', { name: 'Отправить' }));
  expect(await screen.findByRole('alert')).toHaveTextContent('Сообщение не подтверждено');
  fireEvent.click(screen.getByRole('button', { name: 'Отправить' }));
  await waitFor(() => expect(api.support.start).toHaveBeenCalledTimes(2));
  expect(vi.mocked(api.support.start).mock.calls[0][1].nonce).toBe(vi.mocked(api.support.start).mock.calls[1][1].nonce);
});

const second = { ...conversation, id: '13', unread: true };
const third = { ...conversation, id: '99' };
const row = (body: string, id = '22'): SupportMessage => ({ ...message, id, body });
function deferred<T>() { let resolve!: (value: T) => void; const promise = new Promise<T>(done => { resolve = done; }); return { promise, resolve }; }
function RouteHost() {
  const navigate = useNavigate();
  return <><button onClick={() => navigate('/support?conversation=13')}>Внешняя ссылка 13</button><Support /></>;
}
function twoConversations() {
  vi.mocked(api.support.list).mockResolvedValue({ data: [conversation, second], next_before: '13' });
  vi.mocked(api.support.messages).mockImplementation(async id => ({ conversation: id === '12' ? conversation : second, data: [row(`Текст ${id}`)], next_before: id === '12' ? '22' : null }));
}

it('opens an exact deep link beyond the first page without any fallback', async () => {
  twoConversations();
  vi.mocked(api.support.messages).mockResolvedValue({ conversation: third, data: [row('Старое выбранное обращение')], next_before: null });
  render(<MemoryRouter initialEntries={['/support?conversation=99']}><Support /></MemoryRouter>);
  expect(await screen.findByText('Старое выбранное обращение')).toBeInTheDocument();
  expect(screen.getByRole('heading', { name: /Обращение №99/ })).toBeVisible();
  expect(vi.mocked(api.support.messages).mock.calls.map(call => call[0])).toEqual(['99']);
});

it('fails closed on unavailable deep link and does not send to the first conversation', async () => {
  twoConversations(); vi.mocked(api.support.messages).mockRejectedValueOnce(new Error('unavailable'));
  render(<MemoryRouter initialEntries={['/support?conversation=99']}><Support /></MemoryRouter>);
  expect(await screen.findByRole('alert')).toHaveTextContent('Не удалось открыть выбранное');
  expect(screen.queryByLabelText('Сообщение')).not.toBeInTheDocument();
  expect(api.support.send).not.toHaveBeenCalled(); expect(api.support.start).not.toHaveBeenCalled();
  fireEvent.click(screen.getByRole('button', { name: /Обращение №12/ }));
  expect(await screen.findByText('Текст 12')).toBeVisible();
});

it('discards delayed initial history after selecting another exact route', async () => {
  twoConversations();
  const old = deferred<SupportMessages>();
  vi.mocked(api.support.messages).mockImplementation((id) => id === '12' ? old.promise : Promise.resolve({ conversation: second, data: [row('Текст 13')], next_before: null }));
  render(<MemoryRouter initialEntries={['/support?conversation=12']}><RouteHost /></MemoryRouter>);
  await waitFor(() => expect(api.support.messages).toHaveBeenCalledTimes(1));
  expect(screen.queryByLabelText('Сообщение')).not.toBeInTheDocument();
  fireEvent.click(screen.getByRole('button', { name: 'Внешняя ссылка 13' }));
  expect(await screen.findByText('Текст 13')).toBeVisible();
  expect(vi.mocked(api.support.messages).mock.calls[0][2]?.aborted).toBe(true);
  await act(async () => old.resolve({ conversation, data: [row('Опоздавшая история 12')] }));
  expect(screen.queryByText('Опоздавшая история 12')).not.toBeInTheDocument();
});

it('does not append a previous-page response to the next conversation', async () => {
  twoConversations(); const old = deferred<SupportMessages>();
  vi.mocked(api.support.messages).mockImplementation((id, before) => before ? old.promise : Promise.resolve({ conversation: id === '12' ? conversation : second, data: [row(`Текст ${id}`)], next_before: id === '12' ? '22' : null }));
  render(<MemoryRouter initialEntries={['/support?conversation=12']}><Support /></MemoryRouter>);
  fireEvent.click(await screen.findByRole('button', { name: 'Предыдущие сообщения' }));
  await waitFor(() => expect(api.support.messages).toHaveBeenCalledTimes(2));
  fireEvent.click(screen.getByRole('button', { name: /Обращение №13/ }));
  expect(await screen.findByText('Текст 13')).toBeVisible();
  await act(async () => old.resolve({ conversation, data: [row('Старая страница 12')], next_before: '21' }));
  expect(screen.queryByText('Старая страница 12')).not.toBeInTheDocument();
  expect(screen.queryByRole('button', { name: 'Предыдущие сообщения' })).not.toBeInTheDocument();
});

it('does not mutate the new view when an old send completes after navigation', async () => {
  twoConversations(); const sending = deferred<{ message: SupportMessage }>();
  vi.mocked(api.support.send).mockReturnValue(sending.promise);
  render(<MemoryRouter initialEntries={['/support?conversation=12']}><RouteHost /></MemoryRouter>);
  fireEvent.change(await screen.findByLabelText('Сообщение'), { target: { value: 'Синтетическое отправляемое' } });
  fireEvent.click(screen.getByRole('button', { name: 'Отправить' }));
  await waitFor(() => expect(api.support.send).toHaveBeenCalledTimes(1));
  fireEvent.click(screen.getByRole('button', { name: 'Внешняя ссылка 13' }));
  expect(screen.queryByLabelText('Сообщение')).not.toBeInTheDocument();
  expect(vi.mocked(api.support.send).mock.calls[0][3]?.aborted).toBe(true);
  await act(async () => sending.resolve({ message: row('Старый ответ отправки') }));
  expect(await screen.findByText('Текст 13')).toBeVisible();
  expect(screen.queryByText('Старый ответ отправки')).not.toBeInTheDocument();
  expect(screen.getByLabelText('Сообщение')).toHaveValue('');
  expect(api.support.send).toHaveBeenCalledTimes(1);
});

it('cancels the preceding poll and ignores a late poll result in the new conversation', async () => {
  twoConversations(); const polling = deferred<SupportMessages>();
  vi.mocked(api.support.poll).mockReturnValueOnce(polling.promise).mockImplementation(async id => ({ conversation: id === '12' ? conversation : second, data: [], poll_after_ms: 5000 }));
  render(<MemoryRouter initialEntries={['/support?conversation=12']}><Support /></MemoryRouter>);
  await screen.findByText('Текст 12');
  await waitFor(() => expect(api.support.poll).toHaveBeenCalledTimes(1), { timeout: 3000 });
  fireEvent.click(screen.getByRole('button', { name: /Обращение №13/ }));
  expect(await screen.findByText('Текст 13')).toBeVisible();
  expect(vi.mocked(api.support.poll).mock.calls[0][3].aborted).toBe(true);
  await act(async () => polling.resolve({ conversation, data: [row('Опоздавший poll 12')] }));
  expect(screen.queryByText('Опоздавший poll 12')).not.toBeInTheDocument();
});

it('does not apply the late read acknowledgement to the new dialogue', async () => {
  twoConversations(); const read = deferred<{ ok: boolean }>(); const newRead = deferred<{ ok: boolean }>();
  vi.mocked(api.support.list).mockResolvedValue({ data: [{ ...conversation, unread: true }, second], next_before: null });
  vi.mocked(api.support.messages).mockImplementation(async id => ({ conversation: id === '12' ? { ...conversation, unread: true } : second, data: [row(`Текст ${id}`)] }));
  vi.mocked(api.support.read).mockReturnValueOnce(read.promise).mockReturnValueOnce(newRead.promise);
  render(<MemoryRouter initialEntries={['/support?conversation=12']}><RouteHost /></MemoryRouter>);
  await screen.findByText('Текст 12'); await waitFor(() => expect(api.support.read).toHaveBeenCalledTimes(1));
  fireEvent.click(screen.getByRole('button', { name: 'Внешняя ссылка 13' }));
  await act(async () => read.resolve({ ok: true }));
  expect(await screen.findByText('Текст 13')).toBeVisible();
  expect(screen.getByRole('button', { name: /Обращение №13.*Новый ответ/ })).toBeVisible();
  expect(vi.mocked(api.support.read).mock.calls[0][3]?.aborted).toBe(true);
  await act(async () => newRead.resolve({ ok: true }));
  await waitFor(() => expect(screen.queryByRole('button', { name: /Обращение №13.*Новый ответ/ })).not.toBeInTheDocument());
});

it('discards a late conversation list page after a new load', async () => {
  twoConversations(); const page = deferred<{ data: typeof conversation[]; next_before: string | null }>();
  vi.mocked(api.support.list).mockResolvedValueOnce({ data: [conversation], next_before: '12' }).mockReturnValueOnce(page.promise).mockResolvedValueOnce({ data: [second], next_before: null });
  vi.mocked(api.support.poll).mockRejectedValueOnce(new Error('network'));
  render(<MemoryRouter><Support /></MemoryRouter>);
  await screen.findByText('Текст 12'); fireEvent.click(screen.getByRole('button', { name: 'Предыдущие обращения' }));
  await waitFor(() => expect(api.support.list).toHaveBeenCalledTimes(2));
  fireEvent.click(await screen.findByRole('button', { name: 'Обновить' }, { timeout: 3000 }));
  expect(vi.mocked(api.support.list).mock.calls[1][1]?.aborted).toBe(true);
  await act(async () => page.resolve({ data: [third], next_before: null }));
  expect(await screen.findByText('Текст 13')).toBeVisible();
  expect(screen.queryByRole('button', { name: /Обращение №99/ })).not.toBeInTheDocument();
});

it('drains delayed pages after closure, resumes a cancelled page on visibility change, and stops only at the end', async () => {
  twoConversations();
  const closed = { ...conversation, state: 'closed' as const };
  const page2 = deferred<SupportMessages>(); const resumed = deferred<SupportMessages>();
  vi.mocked(api.support.poll).mockResolvedValueOnce({ conversation: closed, data: [row('Первая страница закрытия', '23')], has_more: true })
    .mockReturnValueOnce(page2.promise).mockReturnValueOnce(resumed.promise)
    .mockResolvedValueOnce({ conversation: closed, data: [row('Последняя страница закрытия', '25')], has_more: false });
  render(<MemoryRouter initialEntries={['/support?conversation=12']}><Support /></MemoryRouter>);
  expect(await screen.findByText('Первая страница закрытия', {}, { timeout: 3000 })).toBeVisible();
  await waitFor(() => expect(api.support.poll).toHaveBeenCalledTimes(2));
  expect(vi.mocked(api.support.poll).mock.calls[1].slice(0, 3)).toEqual(['12','23','closed']);
  const hidden = vi.spyOn(document, 'hidden', 'get').mockReturnValue(true);
  try {
    await act(async () => document.dispatchEvent(new Event('visibilitychange')));
    expect(vi.mocked(api.support.poll).mock.calls[1][3].aborted).toBe(true);
    await act(async () => page2.resolve({ conversation: closed, data: [row('Устаревший ответ', '24')], has_more: true }));
    expect(screen.queryByText('Устаревший ответ')).not.toBeInTheDocument();
    hidden.mockReturnValue(false);
    await act(async () => document.dispatchEvent(new Event('visibilitychange')));
    await waitFor(() => expect(api.support.poll).toHaveBeenCalledTimes(3), { timeout: 3000 });
    expect(vi.mocked(api.support.poll).mock.calls[2].slice(0, 3)).toEqual(['12','23','closed']);
    await act(async () => resumed.resolve({ conversation: closed, data: [row('Вторая страница закрытия', '24')], has_more: true }));
    expect(await screen.findByText('Последняя страница закрытия')).toBeVisible();
    expect(screen.getByText('Вторая страница закрытия')).toBeVisible();
    expect(vi.mocked(api.support.poll).mock.calls[3].slice(0, 3)).toEqual(['12','24','closed']);
    expect(screen.queryByLabelText('Сообщение')).not.toBeInTheDocument();
    await act(async () => { await new Promise(resolve => setTimeout(resolve, 1100)); });
    expect(api.support.poll).toHaveBeenCalledTimes(4);
  } finally { hidden.mockRestore(); }
});

it('starts a new topic instead of selecting the latest conversation or trusting an order from URL', async () => {
  twoConversations();
  render(<MemoryRouter initialEntries={['/support?topic=quality-return&order=999']}><Support /></MemoryRouter>);
  expect(await screen.findByText('Возврат товара надлежащего качества')).toBeVisible();
  expect(screen.getByLabelText('Сообщение')).toHaveValue('');
  expect(api.support.messages).not.toHaveBeenCalled();
  expect(api.orders.listCompact).not.toHaveBeenCalled();
  expect(screen.queryByLabelText('Выбрать из моих заказов')).not.toBeInTheDocument();
  expect(api.support.start).not.toHaveBeenCalled();
  fireEvent.change(screen.getByLabelText('Сообщение'), { target: { value: 'Синтетическое обращение' } });
  fireEvent.change(screen.getByLabelText('Имя'), { target: { value: 'Гость' } });
  fireEvent.change(screen.getByLabelText('Email'), { target: { value: 'guest@example.test' } });
  fireEvent.change(screen.getByLabelText('Сколько будет 2 + 3?'), { target: { value: '5' } });
  fireEvent.click(screen.getByRole('button', { name: 'Отправить' }));
  await waitFor(() => expect(api.support.start).toHaveBeenCalledTimes(1));
  expect(vi.mocked(api.support.start).mock.calls[0][1].body).toBe('Тема: Возврат товара надлежащего качества\n\nСинтетическое обращение');
  expect(api.support.send).not.toHaveBeenCalled();
});

it('explicit conversation takes precedence over a service topic, unknown topic has no effect', async () => {
  twoConversations();
  const view = render(<MemoryRouter initialEntries={['/support?conversation=12&topic=warranty']}><Support /></MemoryRouter>);
  expect(await screen.findByText('Текст 12')).toBeVisible();
  expect(screen.queryByLabelText('Тема обращения')).not.toBeInTheDocument();
  view.unmount();
  render(<MemoryRouter initialEntries={['/support?topic=arbitrary&order=999']}><Support /></MemoryRouter>);
  expect(await screen.findByText('Текст 12')).toBeVisible();
  expect(screen.queryByLabelText('Тема обращения')).not.toBeInTheDocument();
  expect(api.orders.listCompact).not.toHaveBeenCalled();
});

it('offers only the authenticated compact order list and adds the chosen number to a normal message', async () => {
  auth.user = { id: 7, name: 'Тестовый покупатель' };
  vi.mocked(api.support.session).mockResolvedValue({ csrf: 'synthetic', authenticated: true, challenge: null });
  vi.mocked(api.orders.listCompact).mockResolvedValue({ data: [
    { id: 71, number: 'OWN-71' }, { id: 72, number: 'OWN-72' },
  ] as Awaited<ReturnType<typeof api.orders.listCompact>>['data'], meta: { current_page: 1, last_page: 1, per_page: 10, total: 2 }, links: { first: '', last: '', prev: null, next: null } });
  render(<SWRConfig value={{ provider: () => new Map() }}><MemoryRouter initialEntries={['/support?topic=warranty&order=999']}><Support /></MemoryRouter></SWRConfig>);
  const select = await screen.findByLabelText('Выбрать из моих заказов');
  expect(select).toHaveValue('');
  expect(screen.getByRole('option', { name: '№OWN-71' })).toBeVisible();
  expect(screen.queryByRole('option', { name: /999/ })).not.toBeInTheDocument();
  expect(api.orders.listCompact).toHaveBeenCalledWith({ page: 1, per_page: 10 });
  fireEvent.change(select, { target: { value: '71' } });
  expect(screen.getByText('Выбран заказ №OWN-71', { exact: false })).toBeVisible();
  fireEvent.change(screen.getByLabelText('Сообщение'), { target: { value: 'Синтетический вопрос' } });
  expect(api.support.start).not.toHaveBeenCalled();
  fireEvent.click(screen.getByRole('button', { name: 'Отправить' }));
  await waitFor(() => expect(api.support.start).toHaveBeenCalledTimes(1));
  expect(vi.mocked(api.support.start).mock.calls[0][1]).toEqual(expect.objectContaining({ body: 'Тема: Гарантийное обращение\nЗаказ №OWN-71\n\nСинтетический вопрос' }));
  expect(api.support.send).not.toHaveBeenCalled();
});

it('does not require an order selection when the authenticated order list is unavailable', async () => {
  auth.user = { id: 8, name: 'Покупатель' };
  vi.mocked(api.support.session).mockResolvedValue({ csrf: 'synthetic', authenticated: true, challenge: null });
  vi.mocked(api.orders.listCompact).mockRejectedValue(new Error('offline'));
  render(<SWRConfig value={{ provider: () => new Map() }}><MemoryRouter initialEntries={['/support?topic=damaged-item']}><Support /></MemoryRouter></SWRConfig>);
  expect(await screen.findByText('Не удалось загрузить заказы.', { exact: false })).toBeVisible();
  fireEvent.change(screen.getByLabelText('Сообщение'), { target: { value: 'Синтетическое описание' } });
  fireEvent.click(screen.getByRole('button', { name: 'Отправить' }));
  await waitFor(() => expect(api.support.start).toHaveBeenCalledTimes(1));
  expect(vi.mocked(api.support.start).mock.calls[0][1].body).toBe('Тема: Получен повреждённый товар\n\nСинтетическое описание');
});

it('changes a service topic on the same route without sending or retaining the previous request text', async () => {
  function TopicHost() {
    const navigate = useNavigate();
    return <><button onClick={() => navigate('/support?topic=missing-parts')}>Другая тема</button><Support /></>;
  }
  twoConversations();
  render(<MemoryRouter initialEntries={['/support?topic=warranty']}><TopicHost /></MemoryRouter>);
  expect(await screen.findByText('Гарантийное обращение')).toBeVisible();
  fireEvent.change(screen.getByLabelText('Сообщение'), { target: { value: 'Старый синтетический текст' } });
  fireEvent.click(screen.getByRole('button', { name: 'Другая тема' }));
  expect(await screen.findByText('Недокомплект заказа')).toBeVisible();
  expect(screen.getByLabelText('Сообщение')).toHaveValue('');
  expect(api.support.start).not.toHaveBeenCalled();
  expect(api.support.send).not.toHaveBeenCalled();
  expect(api.support.messages).not.toHaveBeenCalled();
});
