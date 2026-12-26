import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import type { ContactInfo } from '../../lib/api';
import Returns from './page';
import Guarantee from '../guarantee/page';
import { SupportLauncherContext } from '../../components/support/SupportLauncher';

vi.mock('../../hooks/usePageSeo', () => ({ usePageSeo: vi.fn() }));
const state = vi.hoisted(() => ({ contact: null as ContactInfo | null }));
vi.mock('../../hooks/usePublicContact', () => ({ usePublicContact: () => ({ contact: state.contact, mutate: vi.fn() }) }));
beforeEach(() => {
  state.contact = { company_name: 'Тестовый продавец', address: null, map_embed: null, working_hours: [], social_networks: [], phones: [], emails: [{ email: 'general@example.test', purpose: 'general' }] } as ContactInfo;
});
afterEach(cleanup);

it('displays the approved extension without reducing statutory rights and offers a central return route', () => {
  render(<MemoryRouter><Returns /></MemoryRouter>);
  expect(screen.getByRole('heading', { name: '30 дней на возврат качественного товара' })).toBeVisible();
  expect(screen.getByText(/по закону срок отказа после передачи составляет не менее семи дней/)).toBeVisible();
  expect(screen.getByText(/срок составляет три месяца/)).toBeVisible();
  expect(screen.getByText(/крупногабаритного товара и товара весом более 5 кг/)).toBeVisible();
  expect(screen.getByText(/Деньги возвращаются не позднее 10 календарных дней/)).toBeVisible();
  expect(screen.getByRole('link', { name: 'Обратиться по возврату' })).toHaveAttribute('href','/support?topic=quality-return');
  expect(screen.getAllByRole('link', { name: /Открыть обращение/ }).map(link => link.getAttribute('href'))).toEqual([
    '/support?topic=cancel-order','/support?topic=quality-return','/support?topic=damaged-item',
    '/support?topic=missing-parts','/support?topic=manufacturing-defect','/support?topic=warranty',
  ]);
  expect(screen.getByText(/Выделенный электронный адрес для претензий пока не указан/)).toBeVisible();
  expect(screen.queryByRole('link', { name: 'general@example.test' })).not.toBeInTheDocument();
});

it('only renders the explicitly configured claims contact', () => {
  state.contact = { ...state.contact!, emails: [
    { email: 'general@example.test', purpose: 'general' },
    { email: 'claims@example.test', purpose: 'claims' },
  ] };
  render(<MemoryRouter><Returns /></MemoryRouter>);
  expect(screen.getByRole('link', { name: 'claims@example.test' })).toHaveAttribute('href','mailto:claims@example.test');
  expect(screen.queryByRole('link', { name: 'general@example.test' })).not.toBeInTheDocument();
});

it('guarantee explains per-product terms without a fabricated fixed duration and links to the existing support flow', () => {
  render(<MemoryRouter><Guarantee /></MemoryRouter>);
  expect(screen.getByText(/Срок гарантии зависит от конкретного товара и изготовителя/)).toBeVisible();
  expect(screen.getByRole('link', { name: 'Обратиться по гарантии' })).toHaveAttribute('href','/support?topic=warranty');
  expect(screen.getByRole('link', { name: 'Обратиться по качеству' })).toHaveAttribute('href','/support?topic=manufacturing-defect');
});

it('hydrated service CTAs call the shared launcher with exact topics instead of navigation', () => {
  const open=vi.fn();
  render(<MemoryRouter initialEntries={['/returns']}><SupportLauncherContext.Provider value={open}><Returns /><Guarantee /></SupportLauncherContext.Provider></MemoryRouter>);
  fireEvent.click(screen.getByRole('button',{name:'Обратиться по возврату'}));
  screen.getAllByRole('button',{name:/Открыть обращение/}).forEach(button=>fireEvent.click(button));
  fireEvent.click(screen.getByRole('button',{name:'свяжитесь с менеджером'}));
  fireEvent.click(screen.getByRole('button',{name:'Обратиться по гарантии'}));
  fireEvent.click(screen.getByRole('button',{name:'Обратиться по качеству'}));
  expect(open.mock.calls.map(([topic])=>topic)).toEqual(['quality-return','cancel-order','quality-return','damaged-item','missing-parts','manufacturing-defect','warranty','cancel-order','warranty','manufacturing-defect']);
});
