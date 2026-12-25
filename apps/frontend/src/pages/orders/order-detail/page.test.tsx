import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { api, type Order } from '../../../lib/api';
import OrderDetail from './page';

const session = vi.hoisted(() => ({
  user: null as { name: string; phone: string } | null,
  updateProfile: vi.fn(),
  openCart: vi.fn(),
}));
vi.mock('../../../lib/api', () => ({
  api: { orders: { get: vi.fn(), requestCancellation: vi.fn(), cancel: vi.fn(), repeat: vi.fn() } },
}));
vi.mock('../../../hooks/useAuth', () => ({ useAuth: () => session }));
vi.mock('../../../contexts/cart-panel-context', () => ({
  useCartPanel: () => ({ openCart: session.openCart }),
}));

beforeEach(() => {
  vi.resetAllMocks();
  session.user = null;
  vi.stubGlobal('matchMedia', (media: string) => ({
    matches: media === '(prefers-reduced-motion: reduce)',
    addEventListener: vi.fn(),
    removeEventListener: vi.fn(),
  }));
});

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

const order: Order = {
  id: 1,
  number: 'TEST-1',
  status: 'ready_for_pickup',
  status_label: 'Готов к выдаче',
  created_at: '2026-11-19T10:00:00Z',
  subtotal: 1000,
  total: 1000,
  delivery_cost: 0,
  assembly_cost: 0,
  requires_assembly: false,
  contact_name: 'Покупатель',
  contact_email: '',
  contact_phone: '',
  payment_method: 'cash',
  delivery_type: 'pickup',
  can_be_cancelled: false,
};

function openOrder(response: Order) {
  vi.mocked(api.orders.get).mockResolvedValue({ order: response });
  render(
    <MemoryRouter initialEntries={['/orders/1']}>
      <Routes>
        <Route path="/orders/:id" element={<OrderDetail />} />
      </Routes>
    </MemoryRouter>,
  );
}

it('shows pickup milestones from the order response without inventing a date', async () => {
  openOrder({
    ...order,
    presentation: {
      version: 1,
      group: 'active',
      status: { code: order.status, label: order.status_label },
      payment: {
        status: 'pay_on_receipt',
        label: 'Оплата при получении',
        paid_at: null,
        amount_paid: 0,
        amount_refunded: 0,
        refund_status: 'none',
        refund_label: null,
      },
      progress: [
        { code: 'ready', label: 'Готов к самовывозу', state: 'current', occurred_at: null },
      ],
      message: null,
    },
  });
  const milestone = await screen.findByText('Готов к самовывозу');
  expect(milestone.closest('li')).toHaveAttribute('aria-current', 'step');
  expect(milestone.closest('li')).not.toHaveTextContent(/\d/);
});

it('shows a partial refund in the order summary', async () => {
  openOrder({
    ...order,
    presentation: {
      version: 1,
      group: 'active',
      status: { code: order.status, label: order.status_label },
      payment: {
        status: 'partially_refunded',
        label: 'Частичный возврат',
        paid_at: null,
        amount_paid: 1000,
        amount_refunded: 400,
        refund_status: 'completed',
        refund_label: 'Частичный возврат',
      },
      progress: [],
      message: null,
    },
  });
  expect(await screen.findByText('Частичный возврат')).toBeVisible();
});

it('keeps the purchased name when an older item has no catalog entry', async () => {
  openOrder({
    ...order,
    items: [
      {
        id: 1,
        product_id: 9,
        quantity: 1,
        price: 1000,
        total: 1000,
        display: { name: 'Кресло из заказа' },
        product: null,
      },
    ],
  });
  expect(await screen.findByText('Кресло из заказа')).toBeVisible();
});

it('opens the manager contact provided for the order', async () => {
  const response = {
    ...order,
    manager_contact: {
      primary_action: { type: 'phone', label: 'Позвонить менеджеру', url: 'tel:+79991234567' },
    },
  } as const;
  openOrder(response);
  expect(await screen.findByRole('link', { name: 'Связаться с менеджером' })).toHaveAttribute(
    'href',
    'tel:+79991234567',
  );
});

it('hides the manager contact when there is no primary action', async () => {
  const response = { ...order, manager_contact: { primary_action: null } };
  openOrder(response);
  await screen.findByRole('heading', { name: 'Заказ № TEST-1' });
  expect(screen.queryByRole('link', { name: 'Связаться с менеджером' })).not.toBeInTheDocument();
});

it('validates a cancellation request, preserves the reason on failure and submits only once while pending', async () => {
  openOrder({ ...order, can_request_cancellation: true });
  const trigger = await screen.findByRole('button', { name: 'Подать заявку на отмену' });
  trigger.focus();
  fireEvent.click(trigger);
  const dialog = within(screen.getByRole('dialog', { name: 'Обращение об отмене' }));
  const submit = dialog.getByRole('button', { name: 'Отправить обращение' });
  const reason = dialog.getByRole('textbox', { name: 'Причина' });
  fireEvent.click(submit);
  expect(dialog.getByText('Укажите причину обращения — не менее 3 символов.')).toBeVisible();
  expect(api.orders.requestCancellation).not.toHaveBeenCalled();

  let reject!: (error: unknown) => void;
  vi.mocked(api.orders.requestCancellation).mockImplementationOnce(
    () => new Promise((_, fail) => { reject = fail; }),
  );
  fireEvent.change(reason, { target: { value: 'Изменились планы' } });
  fireEvent.click(submit);
  fireEvent.click(submit);
  expect(api.orders.requestCancellation).toHaveBeenCalledExactlyOnceWith(1, 'Изменились планы');
  reject({ data: { message: 'Попробуйте ещё раз' } });
  expect(await dialog.findByRole('alert')).toHaveTextContent('Попробуйте ещё раз');
  expect(reason).toHaveValue('Изменились планы');

  fireEvent.keyDown(document, { key: 'Escape' });
  await waitFor(() => expect(trigger).toHaveFocus());
});

it('calls direct cancellation and reloads the updated order', async () => {
  const initial = { ...order, can_be_cancelled: true };
  const cancelled = { ...order, status: 'cancelled', status_label: 'Заказ отменён' };
  vi.mocked(api.orders.get).mockResolvedValueOnce({ order: initial });
  vi.mocked(api.orders.cancel).mockResolvedValue({ order: cancelled, message: '' });
  openOrder(cancelled);
  fireEvent.click(await screen.findByRole('button', { name: 'Отменить заказ' }));
  const dialog = within(screen.getByRole('dialog', { name: 'Отменить заказ?' }));
  fireEvent.click(dialog.getByRole('button', { name: 'Отменить заказ' }));
  await waitFor(() => expect(api.orders.get).toHaveBeenCalledTimes(2));
  expect((await screen.findAllByText('Отменен'))[0]).toBeVisible();
  expect(api.orders.cancel).toHaveBeenCalledExactlyOnceWith(1, undefined);
  expect(api.orders.requestCancellation).not.toHaveBeenCalled();
});

it('opens the cart with a warning when repeat skips unavailable items', async () => {
  session.user = { name: order.contact_name, phone: order.contact_phone };
  vi.mocked(api.orders.repeat).mockResolvedValue({
    message: '', added_items: [], skipped_items: [], errors: [], added_count: 1, skipped_count: 1,
  });
  openOrder(order);
  const repeat = await screen.findByRole('button', { name: 'Повторить заказ' });
  fireEvent.click(repeat);
  fireEvent.click(repeat);
  await waitFor(() => expect(session.openCart).toHaveBeenCalledWith({ notice: expect.stringContaining('пропущены') }));
  expect(api.orders.repeat).toHaveBeenCalledExactlyOnceWith(1);
});

it('shows a profile save error inside the dialog and lets the buyer retry', async () => {
  session.user = { name: 'Другое имя', phone: '' };
  session.updateProfile.mockRejectedValueOnce({ data: { message: 'Не удалось сохранить имя' } });
  openOrder(order);
  fireEvent.click(await screen.findByRole('button', { name: 'Сохранить данные в профиль' }));
  const dialog = within(screen.getByRole('dialog', { name: 'Сохранить данные в профиль?' }));
  fireEvent.click(dialog.getByRole('button', { name: 'Сохранить' }));
  expect(await dialog.findByRole('alert')).toHaveTextContent('Не удалось сохранить имя');
  fireEvent.click(dialog.getByRole('button', { name: 'Сохранить' }));
  await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
  expect(session.updateProfile).toHaveBeenCalledTimes(2);
});

it.each([
  ['new', 'Обращение об отмене передано менеджеру.'],
  ['review', 'Заявка на отмену рассматривается менеджером.'],
  ['resolved', 'Заявка на отмену рассмотрена. Статус заказа и возврата обновляется отдельно.'],
])('renders the actual cancellation request state %s without asserting cancellation', async (status, message) => {
  openOrder({ ...order, cancellation_request: { status, reason: 'Синтетическое', resolution: 'Внутренний текст решения' } as NonNullable<Order['cancellation_request']> });
  expect(await screen.findByText(message)).toBeVisible();
  expect(screen.queryByText('Внутренний текст решения')).not.toBeInTheDocument();
  expect(screen.queryByText('Заказ отменён')).not.toBeInTheDocument();
});

it('does not present a closed legacy refund task as confirmation of transferred money', async () => {
  openOrder({ ...order, refund_task: { status: 'completed', amount: 1000 } });
  expect(await screen.findByText('Обращение по возврату обработано. Состояние оплаты проверяйте отдельно.')).toBeVisible();
  expect(screen.queryByText('Возврат оплаты подтверждён.')).not.toBeInTheDocument();
});
