import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { useState } from 'react';
import { api } from '../../lib/api';
import SupportChatPopup from './SupportChatPopup';
import { SupportLauncher, SupportLauncherContext } from './SupportLauncher';
vi.mock('../../hooks/useMediaQuery', () => ({ useMediaMatch: () => false }));
vi.mock('../../hooks/useAuth', () => ({ useAuth: () => ({ user: null, isLoading: false }) }));
vi.mock('../../lib/api', () => ({ api: { support: { session: vi.fn(), list: vi.fn() } } }));
function Host() {
  const [open, setOpen] = useState(false);
  const [city, setCity] = useState(false);
  return <SupportLauncherContext.Provider value={() => setOpen(true)}><SupportLauncher>Написать менеджеру</SupportLauncher><p>Карточка товара</p><button onClick={() => setCity(true)}>Выберите город</button>{city && <div role="dialog" aria-modal="true" aria-label="Город"><button onClick={() => setCity(false)}>Закрыть город</button></div>}<SupportChatPopup open={open} onClose={() => setOpen(false)} /></SupportLauncherContext.Provider>;
}
afterEach(cleanup);
beforeEach(() => { vi.resetAllMocks(); vi.mocked(api.support.session).mockResolvedValue({ csrf: 'synthetic', authenticated: false, challenge: null }); vi.mocked(api.support.list).mockResolvedValue({ data: [], next_before: null }); });
it('opens only on demand, keeps the storefront and draft, Escape closes and returns focus', async () => {
  render(<MemoryRouter><Host /></MemoryRouter>);
  const launcher = screen.getByRole('button', { name: 'Написать менеджеру' }); launcher.focus();
  expect(api.support.session).not.toHaveBeenCalled(); fireEvent.click(launcher);
  expect(await screen.findByRole('dialog', { name: 'Чат с менеджером' })).toBeInTheDocument();
  fireEvent.change(await screen.findByLabelText('Сообщение'), { target: { value: 'Синтетический черновик' } });
  expect(screen.getByText('Карточка товара')).toBeInTheDocument();
  expect(screen.getByRole('dialog', { name: 'Чат с менеджером' })).not.toHaveAttribute('aria-modal');
  expect(document.documentElement.style.overflow).not.toBe('hidden');
  screen.getByLabelText('Сообщение').focus(); fireEvent.keyDown(document, { key: 'Escape' });
  await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
  expect(launcher).toHaveFocus();
  fireEvent.click(launcher); expect(await screen.findByLabelText('Сообщение')).toHaveValue('Синтетический черновик');
});

it('defers chat while the city dialog has priority and resumes the same draft', async () => {
  render(<MemoryRouter><Host /></MemoryRouter>);
  screen.getByRole('button', { name: 'Написать менеджеру' }).focus();
  fireEvent.click(screen.getByRole('button', { name: 'Написать менеджеру' }));
  fireEvent.change(await screen.findByLabelText('Сообщение'), { target: { value: 'Сохраняемый черновик' } });
  fireEvent.click(screen.getByRole('button', { name: 'Выберите город' }));
  expect(screen.getByRole('dialog', { name: 'Город' })).toBeInTheDocument();
  await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Чат с менеджером' })).not.toBeInTheDocument());
  fireEvent.click(screen.getByRole('button', { name: 'Закрыть город' }));
  expect(await screen.findByLabelText('Сообщение')).toHaveValue('Сохраняемый черновик');
  screen.getByLabelText('Сообщение').focus(); fireEvent.keyDown(document, { key: 'Escape' });
  await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
  expect(screen.getByRole('button', { name: 'Написать менеджеру' })).toHaveFocus();
});
