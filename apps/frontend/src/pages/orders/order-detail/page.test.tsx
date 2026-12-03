import { cleanup, render, screen } from '@testing-library/react';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterEach, expect, it, vi } from 'vitest';
import { api, type Order } from '../../../lib/api';
import OrderDetail from './page';

vi.mock('../../../lib/api', () => ({ api: { orders: { get: vi.fn() } } }));
vi.mock('../../../hooks/useAuth', () => ({ useAuth: () => ({ user: null }) }));
vi.mock('../../../contexts/cart-panel-context', () => ({
  useCartPanel: () => ({ openCart: vi.fn() }),
}));

afterEach(cleanup);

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
