import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { SWRConfig } from 'swr';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { useState } from 'react';
import { useMediaMatch } from '../../hooks/useMediaQuery';
import { api } from '../../lib/api';
import SupportChatPopup from './SupportChatPopup';
import { SupportLauncher, SupportLauncherContext } from './SupportLauncher';
vi.mock('../../hooks/useMediaQuery', () => ({ useMediaMatch: vi.fn(() => false) }));
vi.mock('../../hooks/useAuth', () => ({ useAuth: () => ({ user: null, isLoading: false }) }));
vi.mock('../../lib/api', () => ({ api: { support: { session: vi.fn(), list: vi.fn() }, contact: { get: vi.fn() } } }));
function Host() {
  const [open, setOpen] = useState(false);
  const [city, setCity] = useState(false);
  return <SupportLauncherContext.Provider value={() => setOpen(true)}><SupportLauncher>Написать менеджеру</SupportLauncher><p>Карточка товара</p><button onClick={() => setCity(true)}>Выберите город</button>{city && <div role="dialog" aria-modal="true" aria-label="Город"><button onClick={() => setCity(false)}>Закрыть город</button></div>}<SupportChatPopup open={open} onClose={() => setOpen(false)} /></SupportLauncherContext.Provider>;
}
function renderHost() {
  return render(<SWRConfig value={{ provider: () => new Map(), shouldRetryOnError: false, dedupingInterval: 0 }}><MemoryRouter><Host /></MemoryRouter></SWRConfig>);
}
const contact = (phones: { phone?: string | null }[]) => ({ contact: { phones, company_name: null, address: null, emails: [], social_networks: [], working_hours: [], map_embed: null } });
afterEach(cleanup);
beforeEach(() => { vi.resetAllMocks(); vi.mocked(useMediaMatch).mockReturnValue(false); vi.mocked(api.contact.get).mockResolvedValue(contact([])); vi.mocked(api.support.session).mockResolvedValue({ csrf: 'synthetic', authenticated: false, challenge: null }); vi.mocked(api.support.list).mockResolvedValue({ data: [], next_before: null }); });
it('opens only on demand, keeps the storefront and draft, Escape closes and returns focus', async () => {
  renderHost();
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
  renderHost();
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


it('shows a real phone link from global contacts only when the chat is opened, without dialing automatically', async () => {
  vi.mocked(api.contact.get).mockResolvedValue(contact([{ phone: null }, { phone: 'не указан' }, { phone: '+7 (999) 123-45-67' }, { phone: '8 (800) 000-00-00' }]));
  renderHost();
  expect(api.contact.get).not.toHaveBeenCalled();
  fireEvent.click(screen.getByRole('button', { name: 'Написать менеджеру' }));
  const call = await screen.findByRole('link', { name: 'Позвонить менеджеру' });
  expect(call).toHaveAttribute('href', 'tel:+79991234567');
  expect(screen.getByText('Позвонить менеджеру')).toHaveAttribute('aria-hidden', 'true');
  expect(screen.getByRole('dialog', { name: 'Чат с менеджером' })).toContainElement(call);
  expect(screen.getByRole('button', { name: 'Свернуть чат' })).toBeVisible();
  expect(await screen.findByLabelText('Сообщение')).toBeVisible();
  expect(api.support.session).toHaveBeenCalledTimes(1);
});

it.each([[[]], [[{ phone: null }, { phone: '' }, { phone: 'нет телефона' }, { phone: '+7 12' }]]])('does not render a dead call link for missing or invalid contacts', async (phones) => {
  vi.mocked(api.contact.get).mockResolvedValue(contact(phones));
  renderHost();
  fireEvent.click(screen.getByRole('button', { name: 'Написать менеджеру' }));
  await screen.findByLabelText('Сообщение');
  await waitFor(() => expect(api.contact.get).toHaveBeenCalledTimes(1));
  expect(screen.queryByRole('link', { name: 'Позвонить менеджеру' })).not.toBeInTheDocument();
});

it('keeps the call link accessible in the modal mobile chat', async () => {
  vi.mocked(useMediaMatch).mockReturnValue(true);
  vi.mocked(api.contact.get).mockResolvedValue(contact([{ phone: '8 (999) 123-45-67' }]));
  renderHost();
  fireEvent.click(screen.getByRole('button', { name: 'Написать менеджеру' }));
  const call = await screen.findByRole('link', { name: 'Позвонить менеджеру' });
  expect(call).toHaveAttribute('href', 'tel:89991234567');
  expect(screen.getByRole('dialog', { name: 'Чат с менеджером' })).toHaveAttribute('aria-modal', 'true');
  call.focus();
  expect(call).toHaveFocus();
  expect(screen.getByRole('button', { name: 'Свернуть чат' })).toBeVisible();
});

it('keeps the chat available when global contacts cannot be read', async () => {
  vi.mocked(api.contact.get).mockRejectedValue(new Error('synthetic unavailable'));
  renderHost();
  fireEvent.click(screen.getByRole('button', { name: 'Написать менеджеру' }));
  expect(await screen.findByLabelText('Сообщение')).toBeVisible();
  expect(screen.queryByRole('link', { name: 'Позвонить менеджеру' })).not.toBeInTheDocument();
});
