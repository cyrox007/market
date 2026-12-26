import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { SWRConfig } from 'swr';
import { useMediaMatch } from '../../hooks/useMediaQuery';
import type { ContactInfo } from '../../lib/api';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { useState } from 'react';
import { api } from '../../lib/api';
import SupportChatPopup from './SupportChatPopup';
import { SupportLauncher, SupportLauncherContext, SupportTopicAction } from './SupportLauncher';
import type { ServiceTopic } from './service-topics';
vi.mock('../../hooks/useMediaQuery', () => ({ useMediaMatch: vi.fn(() => false) }));
const auth = vi.hoisted(() => ({ user: null as null | {id: number; name: string} }));
vi.mock('../../hooks/useAuth', () => ({ useAuth: () => ({ user: auth.user, isLoading: false }) }));
vi.mock('../../lib/api', () => ({ api: { support: { session: vi.fn(), list: vi.fn(), start: vi.fn(), messages: vi.fn(), read: vi.fn(), poll: vi.fn() }, orders: { listCompact: vi.fn() }, contact: { get: vi.fn() } } }));
function Host() {
  const [open, setOpen] = useState(false);
  const [city, setCity] = useState(false);
  const [request, setRequest] = useState<{topic: ServiceTopic; key: number} | null>(null);
  return <SupportLauncherContext.Provider value={topic => { setRequest(old => topic ? { topic, key: (old?.key ?? 0) + 1 } : null); setOpen(true); }}><SupportLauncher>Написать менеджеру</SupportLauncher><SupportTopicAction topic="warranty">По гарантии</SupportTopicAction><SupportTopicAction topic="quality-return">По возврату</SupportTopicAction><p>Карточка товара</p><button onClick={() => setCity(true)}>Выберите город</button>{city && <div role="dialog" aria-modal="true" aria-label="Город"><button onClick={() => setCity(false)}>Закрыть город</button></div>}<SupportChatPopup open={open} topicRequest={request} onClose={() => { setOpen(false); setRequest(null); }} /></SupportLauncherContext.Provider>;
}
const contact = (patch: Partial<ContactInfo> = {}) => ({ contact: { phones: [], company_name: null, address: null, emails: [], social_networks: [], working_hours: [], map_embed: null, ...patch } as ContactInfo });
function renderHost(path = '/') {
  return render(<SWRConfig value={{provider:()=>new Map(), shouldRetryOnError:false, dedupingInterval:0}}><MemoryRouter initialEntries={[path]}><Host /></MemoryRouter></SWRConfig>);
}
afterEach(cleanup);
beforeEach(() => { auth.user = null; vi.resetAllMocks(); vi.mocked(useMediaMatch).mockReturnValue(false); vi.mocked(api.contact.get).mockResolvedValue(contact()); vi.mocked(api.support.session).mockResolvedValue({ csrf: 'synthetic', authenticated: false, challenge: null }); vi.mocked(api.support.list).mockResolvedValue({ data: [], next_before: null }); });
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

const historyRow = { id: '9', state: 'closed' as const, unread: false, updated_at: '2026-12-25T12:00:00Z' };
const startedRow = { ...historyRow, id: '22' };
it('service topic opens a new guest draft in the same popup, not recent history, and close restores normal draft', async () => {
  renderHost('/guarantee');
  fireEvent.click(screen.getByRole('button', {name:'Написать менеджеру'}));
  fireEvent.change(await screen.findByLabelText('Сообщение'), {target:{value:'Обычный черновик'}});
  fireEvent.click(screen.getByRole('button', {name:'Свернуть чат'}));
  await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
  vi.mocked(api.support.list).mockResolvedValue({data:[historyRow],next_before:null});
  fireEvent.click(screen.getByRole('button', {name:'По гарантии'}));
  expect(await screen.findByLabelText('Тема обращения')).toHaveTextContent('Гарантийное обращение');
  expect(await screen.findByLabelText('Сообщение')).toHaveValue('');
  expect(screen.getByLabelText('Имя')).toBeInTheDocument();
  expect(api.support.messages).not.toHaveBeenCalled();
  expect(api.orders.listCompact).not.toHaveBeenCalled();
  expect(api.support.start).not.toHaveBeenCalled();
  fireEvent.change(screen.getByLabelText('Сообщение'), {target:{value:'Тематический черновик'}});
  fireEvent.click(screen.getByRole('button', {name:'Свернуть чат'}));
  await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
  fireEvent.click(screen.getByRole('button', {name:'Написать менеджеру'}));
  expect(await screen.findByLabelText('Сообщение')).toHaveValue('Обычный черновик');
  expect(screen.queryByLabelText('Тема обращения')).not.toBeInTheDocument();
  fireEvent.click(screen.getByRole('button', {name:'Свернуть чат'}));
  await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
  fireEvent.click(screen.getByRole('button', {name:'По возврату'}));
  expect(await screen.findByLabelText('Тема обращения')).toHaveTextContent('Возврат товара надлежащего качества');
  expect(await screen.findByLabelText('Сообщение')).toHaveValue('');
  expect(api.support.start).not.toHaveBeenCalled();
});

it('buyer explicitly selects own order and sends one contextual start; no older dialog selected', async () => {
  auth.user = {id: 7, name:'Тестовый покупатель'};
  vi.mocked(api.support.session).mockResolvedValue({csrf:'synthetic',authenticated:true,challenge:null});
  vi.mocked(api.support.list).mockResolvedValue({data:[historyRow],next_before:null});
  vi.mocked(api.orders.listCompact).mockResolvedValue({data:[{id:71,number:'TEST-71'}],meta:{current_page:1,last_page:1,per_page:10,total:1},links:{first:'',last:'',prev:null,next:null}} as Awaited<ReturnType<typeof api.orders.listCompact>>);
  vi.mocked(api.support.start).mockResolvedValue({conversation:startedRow});
  vi.mocked(api.support.messages).mockResolvedValue({conversation:startedRow,data:[],next_before:null});
  renderHost('/guarantee');
  fireEvent.click(screen.getByRole('button',{name:'По гарантии'}));
  expect(await screen.findByLabelText('Тема обращения')).toHaveTextContent('Гарантийное обращение');
  expect(screen.queryByLabelText('Имя')).not.toBeInTheDocument();
  await screen.findByRole('option',{name:'№TEST-71'});
  fireEvent.change(screen.getByLabelText('Выбрать из моих заказов'),{target:{value:'71'}});
  fireEvent.change(screen.getByLabelText('Сообщение'),{target:{value:'Тестовый вопрос'}});
  expect(api.support.messages).not.toHaveBeenCalled();
  expect(api.support.start).not.toHaveBeenCalled();
  fireEvent.click(screen.getByRole('button',{name:'Отправить'}));
  await screen.findByRole('heading',{name:'Обращение №22 · Закрыто'});
  expect(api.support.start).toHaveBeenCalledTimes(1);
  expect(api.support.start).toHaveBeenCalledWith('synthetic', {body:'Тема: Гарантийное обращение\nЗаказ №TEST-71\n\nТестовый вопрос', nonce:expect.any(String)},expect.any(AbortSignal));
  expect(api.support.messages).toHaveBeenCalledWith('22',null,expect.any(AbortSignal));
});

it('uses the authoritative configured primary and shared tooltip instead of an arbitrary first number', async () => {
  vi.mocked(api.contact.get).mockResolvedValue(contact({phones:[{phone:'+7 (999) 000-00-00'},{phone:'+7 (999) 123-45-67',is_primary:true}],phones_configured:true,primary_phone:'+7 (999) 123-45-67',primary_phone_e164:'+79991234567'}));
  renderHost();
  expect(api.contact.get).not.toHaveBeenCalled();
  fireEvent.click(screen.getByRole('button',{name:'Написать менеджеру'}));
  const call=await screen.findByRole('link',{name:'Позвонить менеджеру'});
  expect(call).toHaveAttribute('href','tel:+79991234567');
  expect(screen.getByText('Позвонить менеджеру')).toHaveAttribute('aria-hidden','true');
  expect(screen.getByRole('dialog',{name:'Чат с менеджером'})).toContainElement(call);
  expect(screen.getByRole('button',{name:'Свернуть чат'})).toBeVisible();
  expect(await screen.findByLabelText('Сообщение')).toBeVisible();
  expect(api.support.session).toHaveBeenCalledTimes(1);
});

it('keeps the existing legacy configured-number contract before the primary API is available', async () => {
  vi.mocked(api.contact.get).mockResolvedValue(contact({phones:[{phone:null},{phone:'не указан'},{phone:'+7 (999) 123-45-67'},{phone:'8 (800) 000-00-00'}]}));
  renderHost();fireEvent.click(screen.getByRole('button',{name:'Написать менеджеру'}));
  expect(await screen.findByRole('link',{name:'Позвонить менеджеру'})).toHaveAttribute('href','tel:+79991234567');
});

it.each([
  {}, {phones:[{phone:null},{phone:''},{phone:'нет телефона'},{phone:'+7 12'}]},
  {phones:[],phones_configured:true,primary_phone:null,primary_phone_e164:null},
  {phones:[{phone:'+79991234567'}],phones_configured:true,primary_phone:null,primary_phone_e164:null},
  {phones_configured:false,primary_phone:null,primary_phone_e164:null},
] as Partial<ContactInfo>[])('does not render a dead/fallback call action for absent or invalid global contacts: %j', async patch => {
  vi.mocked(api.contact.get).mockResolvedValue(contact(patch));
  renderHost();fireEvent.click(screen.getByRole('button',{name:'Написать менеджеру'}));
  await screen.findByLabelText('Сообщение');await waitFor(()=>expect(api.contact.get).toHaveBeenCalledTimes(1));
  expect(screen.queryByRole('link',{name:'Позвонить менеджеру'})).not.toBeInTheDocument();
});

it('keeps the call accessible in the mobile topic modal and canonicalizes legacy 8 to +7', async () => {
  vi.mocked(useMediaMatch).mockReturnValue(true);
  vi.mocked(api.contact.get).mockResolvedValue(contact({phones:[{phone:'8 (999) 123-45-67'}]}));
  renderHost('/guarantee');fireEvent.click(screen.getByRole('button',{name:'По гарантии'}));
  const call=await screen.findByRole('link',{name:'Позвонить менеджеру'});
  expect(call).toHaveAttribute('href','tel:+79991234567');
  expect(screen.getByRole('dialog',{name:'Чат с менеджером'})).toHaveAttribute('aria-modal','true');
  expect(await screen.findByLabelText('Тема обращения')).toHaveTextContent('Гарантийное обращение');
  call.focus();expect(call).toHaveFocus();expect(screen.getByRole('button',{name:'Свернуть чат'})).toBeVisible();
});

it.each([new Error('synthetic unavailable'),{status:503,data:{code:'contact_settings_reconciliation_required'}}])('keeps topic chat available but hides call when global contacts cannot be read', async error => {
  vi.mocked(api.contact.get).mockRejectedValue(error);
  renderHost('/guarantee');fireEvent.click(screen.getByRole('button',{name:'По гарантии'}));
  expect(await screen.findByLabelText('Сообщение')).toBeVisible();
  expect(screen.getByLabelText('Тема обращения')).toBeVisible();
  expect(screen.queryByRole('link',{name:'Позвонить менеджеру'})).not.toBeInTheDocument();
});
