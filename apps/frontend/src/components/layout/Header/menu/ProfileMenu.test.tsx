import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, expect, it, vi } from 'vitest';
import { runSessionTask } from '../../../../lib/session-queue';
import ProfileMenu from './ProfileMenu';

const state = vi.hoisted(() => ({ logout: vi.fn(), request: vi.fn() }));

vi.mock('../../../../hooks/useAuth', () => ({
  useAuth: () => ({ user: { id: 73, name: 'Покупатель' }, isLoading: false, logout: state.logout }),
}));
vi.mock('../../../../hooks/usePublicAuthSettings', () => ({
  usePublicAuthSettings: () => ({ loginEnabled: true, registrationEnabled: true }),
}));

vi.mock('../../../../hooks/useOrderSummary', () => ({ useOrderSummary: () => ({}) }));
afterEach(() => vi.unstubAllGlobals());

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
