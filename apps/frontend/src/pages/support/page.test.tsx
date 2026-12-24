import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { api } from '../../lib/api';
import Support from './page';

vi.mock('../../hooks/useAuth', () => ({ useAuth: () => ({ user: null }) }));
vi.mock('../../hooks/usePageSeo', () => ({ usePageSeo: vi.fn() }));
vi.mock('../../lib/api', () => ({ api: { support: { session: vi.fn(), list: vi.fn(), start: vi.fn(), send: vi.fn(), messages: vi.fn(), read: vi.fn(), poll: vi.fn() } } }));
const conversation = { id: '12', state: 'new' as const, unread: false, updated_at: '2026-12-24T11:00:00Z' };
const message = { id: '21', author: 'customer' as const, body: 'Где заказ?', created_at: '2026-12-24T11:00:00Z' };
beforeEach(() => {
  vi.resetAllMocks();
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
  fireEvent.change(screen.getByLabelText('Сколько будет 2 + 3?'), { target: { value: '5' } });
  fireEvent.click(screen.getByRole('button', { name: 'Отправить' }));
  expect(await screen.findByText('Где заказ?')).toBeInTheDocument();
  expect(api.support.start).toHaveBeenCalledWith('synthetic', expect.objectContaining({ body: 'Где заказ?', answer: 5, challenge_id: 'challenge', nonce: expect.any(String) }));
  expect(api.support.start).toHaveBeenCalledTimes(1);
  expect(screen.queryByLabelText('Сколько будет 2 + 3?')).not.toBeInTheDocument();
});
it('reuses the same nonce when response was not confirmed', async () => {
  vi.mocked(api.support.start).mockRejectedValueOnce(new Error('offline'));
  render(<MemoryRouter><Support /></MemoryRouter>);
  fireEvent.change(await screen.findByLabelText('Сообщение'), { target: { value: 'Где заказ?' } });
  fireEvent.change(screen.getByLabelText('Сколько будет 2 + 3?'), { target: { value: '5' } });
  fireEvent.click(screen.getByRole('button', { name: 'Отправить' }));
  expect(await screen.findByRole('alert')).toHaveTextContent('Сообщение не подтверждено');
  fireEvent.click(screen.getByRole('button', { name: 'Отправить' }));
  await waitFor(() => expect(api.support.start).toHaveBeenCalledTimes(2));
  expect(vi.mocked(api.support.start).mock.calls[0][1].nonce).toBe(vi.mocked(api.support.start).mock.calls[1][1].nonce);
});
