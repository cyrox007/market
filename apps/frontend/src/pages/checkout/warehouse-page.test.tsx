import { act, cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { MemoryRouter } from 'react-router-dom';
import WarehouseCheckout from './warehouse-page';
import { RegionContext } from '../../contexts/region-context';
import { api } from '../../lib/api';
import { deferred } from '../../test/deferred';
import type { User, WarehouseQuote, PreparedOfferQuote } from '../../lib/api';

function Checkout({ regionId = null }: { regionId?: number | null } = {}) {
  return (
    <RegionContext.Provider value={{
      locality: { externalId: 'city48', name: 'Липецк', label: 'Липецк', source: 'gar', regionExternalId: 'region48' },
      locationReady: true,
      region: null,
      selectLocality: vi.fn(),
      selectRegion: vi.fn(),
      getRegionId: () => regionId,
    }}>
      <WarehouseCheckout />
    </RegionContext.Provider>
  );
}

const { navigate, reload, cart, auth } = vi.hoisted(() => ({
  navigate: vi.fn(),
  reload: vi.fn(),
  auth: { user: null as User | null },
  cart: {
    subtotal: 1000,
    pricing_signature: undefined as string | undefined,
    cart_composition_signature: undefined as string | undefined,
    items: [
      { id: 1, product_id: 17, name: 'Стол', price: 1000, total: 1000, stock: 3, quantity: 1 },
    ],
  },
}));
vi.mock('react-router-dom', async () => ({
  ...(await vi.importActual('react-router-dom')),
  useNavigate: () => navigate,
}));
vi.mock('../../hooks/useAuth', () => ({ useAuth: () => auth }));
vi.mock('../../hooks/useCart', () => ({ useCart: () => ({ cart, reloadCart: reload }) }));
vi.mock('../../components/CheckoutAddress', () => ({
  default: ({ onChange }: { onChange: (id: string) => void }) => (
    <button type="button" onClick={() => onChange('house-guid')}>
      Выбрать дом
    </button>
  ),
}));
vi.mock('../../lib/api', () => ({
  api: {
    addresses: { list: vi.fn() },
    paymentMethods: { list: vi.fn() },
    orders: { create: vi.fn(), prepare: vi.fn(), prepareBundle: vi.fn(), prepareOffer: vi.fn() },
    shipping: { quote: vi.fn(), pickupOptions: vi.fn(), pickupPreparedOffer: vi.fn() },
  },
}));

beforeEach(() => {
  vi.clearAllMocks();
  window.matchMedia = vi
    .fn()
    .mockReturnValue({ matches: false, addEventListener: vi.fn(), removeEventListener: vi.fn() });
  auth.user = null;
  cart.subtotal = 1000;
  cart.pricing_signature = undefined;
  cart.cart_composition_signature = undefined;
  cart.items = [{ id: 1, product_id: 17, name: 'Стол', price: 1000, total: 1000, stock: 3, quantity: 1 }];
  reload.mockResolvedValue(undefined);
  vi.mocked(api.addresses.list).mockResolvedValue({ data: [] });
  vi.mocked(api.paymentMethods.list).mockResolvedValue({
    data: [{ id: 1, code: 'cash', name: 'Наличные', is_active: true, sort_order: 0 }],
  });
  vi.mocked(api.shipping.pickupOptions).mockResolvedValue({
    pickup: [{ warehouse_id: 4, store_id: 2, name: 'Липецк', address: 'Адрес магазина' }],
  });
  vi.mocked(api.shipping.quote).mockResolvedValue({
    available: true,
    subtotal: 1000,
    options: [],
    selected: {
      warehouse_id: 4,
      warehouse_name: 'Центральный',
      delivery_cost: 500,
      assembly_cost: 0,
      total_fulfillment_cost: 500,
      service_options: {
        assembly: { available: false, required: false, price: null },
        handling: [],
        additional: [],
      },
    },
  });
  vi.mocked(api.orders.create).mockResolvedValue({ order: { id: 99, can_pay: false } as never });
});
it('selects the default saved address and sends address_id without legacy location fields', async () => {
  auth.user = { id: 1, name: 'Иванов Иван', first_name: 'Иван', last_name: 'Иванов', phone: '+79001234567', email: 'buyer@example.test' };
  vi.mocked(api.addresses.list).mockResolvedValue({
    data: [
      {
        id: 7,
        title: 'Дача',
        full_address: 'Другой адрес',
        is_default: false,
        directory_external_id: 'other-house',
      },
      {
        id: 8,
        title: 'Дом',
        full_address: 'Липецк, Советская, 64',
        is_default: true,
        directory_external_id: 'house-guid',
      },
    ],
  });
  render(
    <MemoryRouter>
      <Checkout />
    </MemoryRouter>,
  );
  await waitFor(() =>
    expect(api.shipping.quote).toHaveBeenCalledWith(expect.objectContaining({ address_id: 8 })),
  );
  fireEvent.submit(screen.getByRole('button', { name: 'Оформить заказ' }).closest('form')!);
  await waitFor(() =>
    expect(api.orders.create).toHaveBeenCalledWith(
      expect.objectContaining({ address_id: 8, contact_name: 'Иванов Иван' }),
    ),
  );
  expect(vi.mocked(api.orders.create).mock.calls[0][0]).not.toHaveProperty('directory_external_id');
});
afterEach(cleanup);

it('prefills confirmed composite name parts and preserves edited contacts after auth refresh', async () => {
  auth.user = { id: 1, name: 'Смирнова Петрова Анна Мария Игоревна', first_name: 'Анна Мария', last_name: 'Смирнова Петрова', patronymic: 'Игоревна', email: 'a@example.test' };
  const { rerender } = render(<MemoryRouter><Checkout /></MemoryRouter>);
  await waitFor(() => expect(screen.getByRole('radio', { name: 'Наличными при получении' })).toBeChecked());
  expect(screen.getByLabelText('Фамилия')).toHaveValue('Смирнова Петрова');
  expect(screen.getByLabelText('Имя')).toHaveValue('Анна Мария');
  expect(screen.getByLabelText('Отчество')).toHaveValue('Игоревна');
  fireEvent.change(screen.getByLabelText('Имя'), { target: { value: 'Другой получатель' } });
  auth.user = { ...auth.user, first_name: 'Обновлённое имя' };
  rerender(<MemoryRouter><Checkout /></MemoryRouter>);
  expect(screen.getByLabelText('Имя')).toHaveValue('Другой получатель');
});

it('does not guess legacy buyer name parts during checkout', async () => {
  auth.user = { id: 1, name: 'Анна Мария де ла Крус', email: 'a@example.test' };
  render(<MemoryRouter><Checkout /></MemoryRouter>);
  await waitFor(() => expect(screen.getByRole('radio', { name: 'Наличными при получении' })).toBeChecked());
  expect(screen.getByLabelText('Имя')).toHaveValue('');
  expect(screen.getByLabelText('Фамилия')).toHaveValue('');
  expect(screen.getByLabelText('Отчество')).toHaveValue('');
  expect(screen.getByText(/Анна Мария де ла Крус/)).toBeInTheDocument();
  expect(screen.getByLabelText('Почта')).toHaveValue('a@example.test');
});

it.each([
  { status: 422, data: { available: false, subtotal: 1000, selected: null, options: [], reason: 'Нет подходящего склада' }, hint: 'Для выбранного адреса и товаров нет доступной доставки.' },
  { status: 503, data: { message: 'Расчёт временно недоступен' }, hint: 'Не удалось рассчитать доставку по выбранному адресу. Обновите страницу или попробуйте позже.' },
])('explains a selected address with a failed delivery quote ($status) without requesting another address', async ({ status, data, hint }) => {
  auth.user = { id: 1, name: 'Иванов Иван', phone: '+79001234567', email: 'buyer@example.test' };
  vi.mocked(api.addresses.list).mockResolvedValue({ data: [{ id: 8, title: 'Дом', is_default: true, full_address: 'Липецк, 1-й Лесной, 4' }] });
  vi.mocked(api.shipping.quote).mockRejectedValue({ status, data });
  render(<MemoryRouter><Checkout /></MemoryRouter>);
  expect(await screen.findByText(hint)).toBeInTheDocument();
  expect(screen.queryByText('Выберите адрес для расчёта полной стоимости.')).not.toBeInTheDocument();
  expect(screen.getByRole('button', { name: 'Оформить заказ' })).toBeDisabled();
  if (status === 422) expect(screen.getByText('Недоступна')).toBeInTheDocument();
  expect(api.orders.create).not.toHaveBeenCalled();
});

it('selects a delivery warehouse with the shared menu and recalculates the quote', async () => {
  const first = { warehouse_id: 4, warehouse_name: 'Центральный', delivery_cost: 500, assembly_cost: 0, total_fulfillment_cost: 500 };
  const second = { ...first, warehouse_id: 8, warehouse_name: 'Другой', delivery_cost: 900, total_fulfillment_cost: 900 };
  vi.mocked(api.shipping.quote).mockImplementation(async request => ({
    available: true,
    subtotal: 1000,
    options: [first, second],
    selected: (request as { warehouse_id?: number }).warehouse_id === 8 ? second : first,
  }));
  render(<MemoryRouter><Checkout /></MemoryRouter>);
  fireEvent.click(screen.getByRole('button', { name: 'Выбрать дом' }));
  const field = await screen.findByRole('combobox', { name: 'Вариант доставки' });
  fireEvent.click(field);
  expect(screen.getByRole('listbox', { name: 'Вариант доставки' })).toBeInTheDocument();
  fireEvent.click(screen.getByRole('option', { name: /Другой.*900/ }));
  await waitFor(() => expect(api.shipping.quote).toHaveBeenLastCalledWith(expect.objectContaining({ warehouse_id: 8 })));
  await waitFor(() => expect(screen.getByRole('combobox', { name: 'Вариант доставки' })).toHaveTextContent(/Другой.*900/));
  expect(screen.queryByRole('listbox')).not.toBeInTheDocument();
  expect(api.orders.create).not.toHaveBeenCalled();
});

it('disables an upcoming gateway and chooses an available online payment method', async () => {
  vi.mocked(api.paymentMethods.list).mockResolvedValue({
    data: [
      {
        id: 2,
        code: 'card_ecom',
        name: 'Онлайн-оплата',
        is_active: false,
        is_coming_soon: true,
        selectable: false,
        sort_order: 0,
      },
      {
        id: 1,
        code: 'card_in_store',
        name: 'Банковская карта',
        is_active: true,
        selectable: true,
        sort_order: 1,
      },
    ],
  });
  render(
    <MemoryRouter>
      <Checkout />
    </MemoryRouter>,
  );
  await waitFor(() =>
    expect(screen.getByRole('combobox', { name: 'Способ оплаты' })).toHaveTextContent(
      'Банковская карта',
    ),
  );
  fireEvent.click(screen.getByRole('combobox', { name: 'Способ оплаты' }));
  const option = await screen.findByRole('option', { name: 'Онлайн-оплата — Скоро' });
  expect(option).toHaveAttribute('aria-disabled', 'true');
  expect(screen.getByRole('combobox', { name: 'Способ оплаты' })).toHaveTextContent(
    'Банковская карта',
  );
});

it('shows the upcoming digital ruble but cannot select it or submit an order', async () => {
  vi.mocked(api.paymentMethods.list).mockResolvedValue({
    data: [
      {
        id: 2,
        code: 'digital_ruble',
        name: 'Цифровой рубль',
        is_active: false,
        is_coming_soon: true,
        selectable: false,
        sort_order: 0,
      },
    ],
  });
  const { container } = render(
    <MemoryRouter>
      <Checkout />
    </MemoryRouter>,
  );
  await screen.findByText('Нет доступных способов оплаты');
  fireEvent.click(screen.getByRole('combobox', { name: 'Способ оплаты' }));
  const option = await screen.findByRole('option', { name: 'Цифровой рубль — Скоро' });
  expect(option).toHaveAttribute('aria-disabled', 'true');
  fireEvent.click(option);
  expect(
    (screen.getByRole('button', { name: 'Оформить заказ' }) as HTMLButtonElement).disabled,
  ).toBe(true);
  fireEvent.submit(container.querySelector('form')!);
  expect(api.orders.create).not.toHaveBeenCalled();
});

async function contacts(paymentLabel = 'Наличными при получении') {
  fireEvent.change(screen.getByLabelText('Фамилия'), { target: { value: 'Иванов' } });
  fireEvent.change(screen.getByLabelText('Имя'), { target: { value: 'Покупатель' } });
  fireEvent.change(screen.getByLabelText('Телефон'), { target: { value: '+79001234567' } });
  fireEvent.change(screen.getByLabelText('Почта'), { target: { value: 'buyer@example.test' } });
  await waitFor(() =>
    expect(screen.getByRole('radio', { name: paymentLabel })).toBeChecked(),
  );
}
it('rejects pasted junk in every checkout name field before sending an order, then accepts legitimate names', async () => {
  render(<MemoryRouter><Checkout /></MemoryRouter>);
  await contacts();
  fireEvent.click(screen.getByText('Выбрать дом'));
  await waitFor(() => expect(screen.getByLabelText('Итоговая стоимость')).toHaveTextContent(/1\s500/));
  const fields = ['Фамилия', 'Имя', 'Отчество'];
  for (const label of fields) {
    fireEvent.change(screen.getByLabelText(label), { target: { value: 'Иван/12😀' } });
    expect(screen.getByLabelText(label)).toHaveAttribute('aria-invalid', 'true');
  }
  fireEvent.submit(screen.getByRole('button', { name: 'Оформить заказ' }).closest('form')!);
  expect(api.orders.create).not.toHaveBeenCalled();
  for (const [index, value] of ['Дюпон-Смирнова', 'Anne-Marie', "O’Connor"].entries()) {
    fireEvent.change(screen.getByLabelText(fields[index]), { target: { value } });
  }
  fireEvent.submit(screen.getByRole('button', { name: 'Оформить заказ' }).closest('form')!);
  await waitFor(() => expect(api.orders.create).toHaveBeenCalledWith(expect.objectContaining({contact_name:'Дюпон-Смирнова Anne-Marie O’Connor'})));
});
it('joins the three contact fields into the server contact_name without extra spaces', async () => {
  render(
    <MemoryRouter>
      <Checkout />
    </MemoryRouter>,
  );
  await contacts();
  fireEvent.change(screen.getByLabelText('Отчество'), { target: { value: ' Петрович ' } });
  fireEvent.click(screen.getByText('Выбрать дом'));
  await waitFor(() =>
    expect(screen.getByLabelText('Итоговая стоимость')).toHaveTextContent(/1\s500/),
  );
  fireEvent.submit(screen.getByRole('button', { name: 'Оформить заказ' }).closest('form')!);
  await waitFor(() =>
    expect(api.orders.create).toHaveBeenCalledWith(
      expect.objectContaining({ contact_name: 'Иванов Покупатель Петрович' }),
    ),
  );
});
it('allows pickup after switching away from an unfinished delivery calculation', async () => {
  const pending = deferred<Awaited<ReturnType<typeof api.shipping.quote>>>();
  vi.mocked(api.shipping.quote).mockReturnValueOnce(pending.promise);
  render(
    <MemoryRouter>
      <Checkout />
    </MemoryRouter>,
  );
  await contacts();
  fireEvent.click(screen.getByText('Выбрать дом'));
  await screen.findByText('Рассчитываем доставку…');
  fireEvent.click(screen.getByRole('radio', { name: /Самовывоз/ }));
  fireEvent.click(screen.getByRole('combobox', { name: 'Точка самовывоза' }));
  fireEvent.click(await screen.findByRole('option', { name: 'Липецк — Адрес магазина' }));
  expect(screen.getByRole('button', { name: 'Оформить заказ' })).toBeEnabled();
  fireEvent.submit(screen.getByRole('button', { name: 'Оформить заказ' }).closest('form')!);
  await act(async () => {
    pending.resolve({ available: false, subtotal: 1, options: [], selected: null });
  });
  await waitFor(() => expect(api.orders.create).toHaveBeenCalled());
  expect(
    screen.queryByText('Доставка по выбранному адресу недоступна для всего заказа.'),
  ).not.toBeInTheDocument();
});
it('submits the building and selected warehouse, without legacy shipping fields or client costs', async () => {
  render(
    <MemoryRouter>
      <Checkout />
    </MemoryRouter>,
  );
  await contacts();
  fireEvent.click(screen.getByText('Выбрать дом'));
  await waitFor(() =>
    expect(screen.getByLabelText('Итоговая стоимость')).toHaveTextContent(/1\s500/),
  );
  fireEvent.submit(screen.getByRole('button', { name: 'Оформить заказ' }).closest('form')!);
  await waitFor(() => expect(api.orders.create).toHaveBeenCalledTimes(1));
  const body = vi.mocked(api.orders.create).mock.calls[0][0];
  expect(body).toMatchObject({
    directory_external_id: 'house-guid',
    warehouse_id: 4,
    expected_subtotal: 1000,
  });
  expect(body).not.toHaveProperty('shipping_location_id');
  expect(body).not.toHaveProperty('delivery_cost');
  expect(body).not.toHaveProperty('items');
  await waitFor(() => expect(navigate).toHaveBeenCalledWith('/orders/99'));
});
it('distinguishes loading from a pickup failure and lets the customer retry', async () => {
  const pending = deferred<Awaited<ReturnType<typeof api.shipping.pickupOptions>>>();
  vi.mocked(api.shipping.pickupOptions).mockReturnValueOnce(pending.promise);
  render(<MemoryRouter><Checkout /></MemoryRouter>);
  fireEvent.click(screen.getByRole('radio', { name: 'Самовывоз' }));
  expect(screen.getByText('Проверяем точки самовывоза…')).toBeInTheDocument();
  expect(screen.queryByText('Нет доступных вариантов')).not.toBeInTheDocument();
  await act(async () => pending.reject(new Error('unavailable')));
  fireEvent.click(await screen.findByRole('button', { name: 'Проверить ещё раз' }));
  expect(await screen.findByRole('combobox', { name: 'Точка самовывоза' })).toBeInTheDocument();
});

it('submits pickup store and warehouse without a customer delivery address', async () => {
  render(
    <MemoryRouter>
      <Checkout />
    </MemoryRouter>,
  );
  await contacts();
  fireEvent.click(screen.getByRole('radio', { name: /Самовывоз/ }));
  fireEvent.click(screen.getByRole('combobox', { name: 'Точка самовывоза' }));
  fireEvent.click(await screen.findByRole('option', { name: 'Липецк — Адрес магазина' }));
  fireEvent.submit(screen.getByRole('button', { name: 'Оформить заказ' }).closest('form')!);
  await waitFor(() => expect(api.orders.create).toHaveBeenCalledTimes(1));
  const body = vi.mocked(api.orders.create).mock.calls[0][0];
  expect(body).toMatchObject({ delivery_type: 'pickup', warehouse_id: 4, store_id: 2 });
  expect(body).not.toHaveProperty('directory_external_id');
});
it('refreshes a changed pickup date and requires explicit confirmation before creating an order', async () => {
  const firstSignature = 'a'.repeat(64);
  const nextSignature = 'b'.repeat(64);
  const point = { warehouse_id: 4, store_id: 2, name: 'Липецк', address: 'Адрес магазина' };
  const initial = { pickup: [{ ...point, pickup_signature: firstSignature, ready: { days_min: 0, days_max: 0, date_min: '2026-12-25', date_max: '2026-12-25', label: 'Сегодня' } }] };
  const next = { pickup: [{ ...point, pickup_signature: nextSignature, ready: { days_min: 3, days_max: 3, date_min: '2026-12-28', date_max: '2026-12-28', label: '28.12.2026' } }] };
  vi.mocked(api.shipping.pickupOptions).mockResolvedValue(initial);
  vi.mocked(api.orders.create).mockRejectedValueOnce({ status: 409, data: { code: 'pickup_changed', message: 'Условия самовывоза изменились' } });
  render(<MemoryRouter><Checkout /></MemoryRouter>);
  await contacts();
  fireEvent.click(screen.getByRole('radio', { name: /Самовывоз/ }));
  fireEvent.click(await screen.findByRole('combobox', { name: 'Точка самовывоза' }));
  fireEvent.click(await screen.findByRole('option', { name: 'Липецк — Адрес магазина' }));
  expect(screen.getByRole('status', { name: 'Готовность самовывоза' })).toHaveTextContent('Сегодня');
  vi.mocked(api.shipping.pickupOptions).mockResolvedValue(next);
  fireEvent.submit(screen.getByRole('button', { name: 'Оформить заказ' }).closest('form')!);
  await waitFor(() => expect(api.orders.create).toHaveBeenCalledTimes(1));
  expect(vi.mocked(api.orders.create).mock.calls[0][0]).toMatchObject({ expected_pickup_signature: firstSignature });
  await waitFor(() => expect(api.shipping.pickupOptions).toHaveBeenCalledTimes(2));
  expect(screen.getByRole('button', { name: 'Оформить заказ' })).toBeDisabled();
  fireEvent.click(await screen.findByRole('combobox', { name: 'Точка самовывоза' }));
  fireEvent.click(await screen.findByRole('option', { name: 'Липецк — Адрес магазина' }));
  expect(screen.getByRole('status', { name: 'Готовность самовывоза' })).toHaveTextContent('28.12.2026');
  expect(screen.getByRole('button', { name: 'Оформить заказ' })).toBeDisabled();
  fireEvent.click(screen.getByRole('button', { name: 'Подтвердить новые условия самовывоза' }));
  expect(api.orders.create).toHaveBeenCalledTimes(1);
  fireEvent.submit(screen.getByRole('button', { name: 'Оформить заказ' }).closest('form')!);
  await waitFor(() => expect(api.orders.create).toHaveBeenCalledTimes(2));
  expect(vi.mocked(api.orders.create).mock.calls[1][0]).toMatchObject({ expected_pickup_signature: nextSignature });
});

it('shows actual shortened pickup hours, refreshes the same date and hides obsolete weekly text', async () => {
  const point = { warehouse_id: 4, store_id: 2, name: 'Липецк', address: 'Адрес магазина', hours: '09:00–18:00' };
  const date = { days_min: 0, days_max: 0, date_min: '2027-01-02', date_max: '2027-01-02', label: 'Сегодня', timezone: 'Europe/Moscow' };
  const firstSignature = 'a'.repeat(64);
  const nextSignature = 'b'.repeat(64);
  const initial = { pickup: [{ ...point, pickup_signature: firstSignature, ready: { ...date, pickup_schedule_kind: 'shortened' as const, pickup_intervals: [{ opens: '11:00', closes: '12:00' }, { opens: '13:00', closes: '14:00' }] } }] };
  const next = { pickup: [{ ...point, pickup_signature: nextSignature, ready: { ...date, pickup_schedule_kind: 'shortened' as const, pickup_intervals: [{ opens: '13:00', closes: '14:00' }] } }] };
  vi.mocked(api.shipping.pickupOptions).mockResolvedValue(initial);
  vi.mocked(api.orders.create).mockRejectedValueOnce({ status: 409, data: { code: 'pickup_changed', message: 'Условия самовывоза изменились' } });
  render(<MemoryRouter><Checkout /></MemoryRouter>);
  await contacts();
  fireEvent.click(screen.getByRole('radio', { name: /Самовывоз/ }));
  fireEvent.click(await screen.findByRole('combobox', { name: 'Точка самовывоза' }));
  fireEvent.click(await screen.findByRole('option', { name: 'Липецк — Адрес магазина' }));
  const notice = () => screen.getByRole('status', { name: 'Готовность самовывоза' });
  expect(notice()).toHaveTextContent('Сокращённый рабочий день');
  expect(notice()).toHaveTextContent('11:00–12:00, 13:00–14:00');
  expect(notice()).not.toHaveTextContent('09:00–18:00');
  vi.mocked(api.shipping.pickupOptions).mockResolvedValue(next);
  fireEvent.submit(screen.getByRole('button', { name: 'Оформить заказ' }).closest('form')!);
  await waitFor(() => expect(api.shipping.pickupOptions).toHaveBeenCalledTimes(2));
  fireEvent.click(await screen.findByRole('combobox', { name: 'Точка самовывоза' }));
  fireEvent.click(await screen.findByRole('option', { name: 'Липецк — Адрес магазина' }));
  expect(notice()).not.toHaveTextContent('11:00–12:00');
  expect(notice()).toHaveTextContent('13:00–14:00');
  expect(screen.getByRole('button', { name: 'Оформить заказ' })).toBeDisabled();
  fireEvent.click(screen.getByRole('button', { name: 'Подтвердить новые условия самовывоза' }));
  expect(api.orders.create).toHaveBeenCalledTimes(1);
  fireEvent.submit(screen.getByRole('button', { name: 'Оформить заказ' }).closest('form')!);
  await waitFor(() => expect(api.orders.create).toHaveBeenCalledTimes(2));
  expect(vi.mocked(api.orders.create).mock.calls[1][0]).toMatchObject({ expected_pickup_signature: nextSignature });
});

it('does not present normal weekly hours where pickup readiness is unknown', async () => {
  vi.mocked(api.shipping.pickupOptions).mockResolvedValue({ pickup: [{ warehouse_id: 4, store_id: 2, name: 'Липецк', address: 'Адрес магазина', hours: '09:00–18:00',
    ready: { days_min: null, days_max: null, label: 'Срок уточняется', requires_confirmation: true, pickup_intervals: null, pickup_schedule_kind: null } }] });
  render(<MemoryRouter><Checkout /></MemoryRouter>);
  await contacts();
  fireEvent.click(screen.getByRole('radio', { name: /Самовывоз/ }));
  fireEvent.click(await screen.findByRole('combobox', { name: 'Точка самовывоза' }));
  fireEvent.click(await screen.findByRole('option', { name: 'Липецк — Адрес магазина' }));
  const notice = screen.getByRole('status', { name: 'Готовность самовывоза' });
  expect(notice).toHaveTextContent('Срок уточняется');
  expect(notice).toHaveTextContent('Часы выдачи уточняются');
  expect(notice).not.toHaveTextContent('09:00–18:00');
});

it('allows cross-source pickup online even with cash unavailable and keeps truthful confirmation notice', async () => {
  vi.mocked(api.paymentMethods.list).mockResolvedValue({ data: [
    { id: 1, code: 'card_sberbank', name: 'Сбербанк', is_active: true, sort_order: 0 },
  ] });
  const signature = 'c'.repeat(64);
  vi.mocked(api.shipping.pickupOptions).mockResolvedValue({ pickup: [{
    warehouse_id: 4, store_id: null, name: 'Тула', address: 'Адрес склада', requires_source_confirmation: true,
    pickup_signature: signature, ready: { days_min: null, days_max: null, label: 'Срок уточняется', requires_confirmation: true },
  }] });
  render(<MemoryRouter><Checkout /></MemoryRouter>);
  await waitFor(() => expect(screen.getByRole('radio', { name: 'Онлайн' })).toBeChecked());
  fireEvent.click(screen.getByRole('radio', { name: /Самовывоз/ }));
  fireEvent.click(await screen.findByRole('combobox', { name: 'Точка самовывоза' }));
  fireEvent.click(await screen.findByRole('option', { name: 'Тула — Адрес склада' }));
  await waitFor(() => expect(screen.getByRole('radio', { name: 'Онлайн' })).toBeChecked());
  expect(screen.getByRole('radio', { name: 'Онлайн' })).toBeEnabled();
  expect(screen.getByRole('radio', { name: 'Наличными при получении' })).toBeDisabled();
  await contacts('Онлайн');
  expect(screen.getByRole('status', { name: 'Готовность самовывоза' })).toHaveTextContent('Товар поступит с другого склада. Срок подтвердит менеджер.');
  fireEvent.submit(screen.getByRole('button', { name: 'Оформить заказ' }).closest('form')!);
  await waitFor(() => expect(api.orders.create).toHaveBeenCalledTimes(1));
  expect(vi.mocked(api.orders.create).mock.calls[0][0]).toMatchObject({
    payment_method: 'card_sberbank', delivery_type: 'pickup', warehouse_id: 4, expected_pickup_signature: signature,
  });
});

it('refreshes a 409 price change and requires explicit confirmation of the newly displayed quote', async () => {
  const oldSignature = 'a'.repeat(64);
  const nextSignature = 'b'.repeat(64);
  cart.pricing_signature = oldSignature;
  const initialQuote = deliveryQuote(1000, oldSignature, [{ id: 1, price: 1000, total: 1000, quantity: 1 }]);
  const refreshed = deferred<Awaited<ReturnType<typeof api.shipping.quote>>>();
  vi.mocked(api.shipping.quote).mockResolvedValueOnce(initialQuote).mockReturnValueOnce(refreshed.promise);
  reload.mockImplementationOnce(async () => {
    cart.subtotal = 1200;
    cart.pricing_signature = nextSignature;
    cart.items = [{ ...cart.items[0], price: 1200, total: 1200 }];
  });
  vi.mocked(api.orders.create).mockRejectedValueOnce({ status: 409, data: { message: 'Цена изменилась' } });
  render(<MemoryRouter><Checkout /></MemoryRouter>);
  await contacts();
  fireEvent.click(screen.getByText('Выбрать дом'));
  await waitFor(() => expect(screen.getByRole('button', { name: 'Оформить заказ' })).toBeEnabled());
  fireEvent.submit(screen.getByRole('button', { name: 'Оформить заказ' }).closest('form')!);
  await waitFor(() => expect(reload).toHaveBeenCalled());
  await waitFor(() => expect(api.shipping.quote).toHaveBeenCalledTimes(2));
  expect(api.orders.create).toHaveBeenCalledTimes(1);
  expect(vi.mocked(api.orders.create).mock.calls[0][0]).toMatchObject({ expected_subtotal: 1000, expected_pricing_signature: oldSignature, expected_fulfillment_cost: 500 });
  expect(screen.getByRole('button', { name: 'Оформить заказ' })).toBeDisabled();
  expectConfirmationUnavailable();
  fireEvent.submit(screen.getByRole('button', { name: 'Оформить заказ' }).closest('form')!);
  expect(api.orders.create).toHaveBeenCalledTimes(1);

  await act(async () => refreshed.resolve(deliveryQuote(1200, nextSignature, [{ id: 1, price: 1200, total: 1200, quantity: 1 }])));
  expect(await screen.findByRole('button', { name: 'Подтвердить новую стоимость' })).toBeEnabled();
  expect(screen.getByRole('alert')).toHaveTextContent('Цена изменилась');
  expect(screen.getByText('Стол').parentElement).toHaveTextContent(/1 шт\. × 1\s200/);
  expect(screen.getByLabelText('Итоговая стоимость')).toHaveTextContent(/1\s700/);
  expect(screen.getByRole('button', { name: 'Оформить заказ' })).toBeDisabled();
  fireEvent.submit(screen.getByRole('button', { name: 'Оформить заказ' }).closest('form')!);
  expect(api.orders.create).toHaveBeenCalledTimes(1);
  fireEvent.click(screen.getByRole('button', { name: 'Подтвердить новую стоимость' }));
  await waitFor(() => expect(screen.getByRole('button', { name: 'Оформить заказ' })).toBeEnabled());
  expect(api.orders.create).toHaveBeenCalledTimes(1);
  fireEvent.submit(screen.getByRole('button', { name: 'Оформить заказ' }).closest('form')!);
  await waitFor(() => expect(api.orders.create).toHaveBeenCalledTimes(2));
  expect(vi.mocked(api.orders.create).mock.calls[1][0]).toMatchObject({ expected_subtotal: 1200, expected_pricing_signature: nextSignature, expected_fulfillment_cost: 500 });
});
it('prefills the one-click form and sends its comment with the direct item', async () => {
  vi.mocked(api.orders.prepare).mockResolvedValue({
    items: [{ product_id: 42, quantity: 2 }],
    subtotal: 2000,
    colors: [
      {
        element: null,
        solution: {
          id: 1,
          name: 'Прямой серый материал',
          slug: 'gray',
          icon_url: null,
          base_colors: [],
        },
      },
    ],
  });
  vi.mocked(api.shipping.quote).mockResolvedValue({...deliveryQuote(2000, undefined), priced_components: [{product_id:42,name:'Товар',sku:'TEST',quantity:2,unit_price:1000,total:2000}]});
  render(
    <MemoryRouter
      initialEntries={[
        {
          pathname: '/checkout',
          search: '?product_id=42&quantity=2',
          state: {
            oneClick: {
              name: 'Иванов Иван',
              phone: '+7 (912) 345-67-89',
              comment: 'Позвоните после 18',
            },
          },
        },
      ]}
    >
      <Checkout />
    </MemoryRouter>,
  );
  expect(screen.getByLabelText('Фамилия')).toHaveValue('');
  expect(screen.getByLabelText('Имя')).toHaveValue('');
  expect(screen.getByText(/Иванов Иван/)).toBeInTheDocument();
  fireEvent.change(screen.getByLabelText('Фамилия'), { target: { value: 'Иванов' } });
  fireEvent.change(screen.getByLabelText('Имя'), { target: { value: 'Иван' } });
  expect(screen.getByLabelText('Телефон')).toHaveValue('+7 (912) 345-67-89');
  expect(screen.getByLabelText('Комментарий к заказу')).toHaveValue('Позвоните после 18');
  expect(await screen.findByText('Прямой серый материал')).toBeInTheDocument();
  fireEvent.change(screen.getByLabelText('Почта'), { target: { value: 'buyer@example.test' } });
  await waitFor(() =>
    expect(screen.getByRole('radio', { name: 'Наличными при получении' })).toBeChecked(),
  );
  fireEvent.click(screen.getByText('Выбрать дом'));
  await waitFor(() =>
    expect(screen.getByLabelText('Итоговая стоимость')).toHaveTextContent(/2\s500/),
  );
  expect(screen.getByText('Прямой серый материал')).toBeInTheDocument();
  fireEvent.submit(screen.getByRole('button', { name: 'Оформить заказ' }).closest('form')!);
  await waitFor(() => expect(api.orders.create).toHaveBeenCalledTimes(1));
  expect(vi.mocked(api.orders.create).mock.calls[0][0]).toMatchObject({
    items: [{ product_id: 42, quantity: 2 }],
    comment: 'Позвоните после 18',
    contact_name: 'Иванов Иван',
    accept_offer: true,
    accept_personal_data: true,
  });
});

it('preserves a saved address without a directory GUID when switching delivery modes', async () => {
  auth.user = { id: 1, name: 'Иванов Иван', phone: '+79001234567', email: 'buyer@example.test' };
  vi.mocked(api.addresses.list).mockResolvedValue({
    data: [
      {
        id: 7,
        title: 'Основной',
        full_address: 'Первый адрес',
        is_default: true,
        directory_external_id: 'first',
      },
      { id: 8, title: 'Дача', full_address: 'Второй адрес', is_default: false },
    ],
  });
  render(
    <MemoryRouter>
      <Checkout />
    </MemoryRouter>,
  );
  fireEvent.click(await screen.findByRole('radio', { name: /Дача/ }));
  await waitFor(() =>
    expect(api.shipping.quote).toHaveBeenLastCalledWith(expect.objectContaining({ address_id: 8 })),
  );
  fireEvent.click(screen.getByRole('radio', { name: 'Самовывоз' }));
  fireEvent.click(screen.getByRole('radio', { name: 'Доставка' }));
  await waitFor(() => expect(screen.getByRole('radio', { name: /Дача/ })).toBeChecked());
  await waitFor(() =>
    expect(api.shipping.quote).toHaveBeenLastCalledWith(expect.objectContaining({ address_id: 8 })),
  );
});
it.each([
  { status: 'estimate_only', min: 3, max: 6, text: 'Ориентировочный срок: 3–6 дней' },
  { status: 'requires_confirmation', min: 3, max: 6, text: 'Срок уточняется' },
  { status: 'estimate_only', min: null, max: null, text: 'Срок уточняется' },
])(
  'labels the delivery estimate without promising a date: $status $min',
  async ({ status, min, max, text }) => {
    vi.mocked(api.shipping.quote).mockResolvedValue({
      available: true,
      subtotal: 1000,
      options: [],
      selected: {
        warehouse_id: 4,
        warehouse_name: 'Центральный',
        delivery_cost: 500,
        assembly_cost: 0,
        total_fulfillment_cost: 500,
        delivery_days_min: min,
        delivery_days_max: max,
        delivery: { days_min: 3, days_max: 6, label: 'Доставка 5 ноября' },
        delivery_schedule: {
          status: status as 'estimate_only' | 'requires_confirmation',
          date_selection_enabled: false,
          time_selection_enabled: false,
          confirmation_required: true,
          notice:
            'Срок ориентировочный. Дату и время доставки согласует менеджер после оформления заказа.',
        },
        service_options: {
          assembly: { available: false, required: false, price: null },
          handling: [],
          additional: [],
        },
      },
    });
    render(
      <MemoryRouter>
        <Checkout />
      </MemoryRouter>,
    );
    fireEvent.click(screen.getByText('Выбрать дом'));
    expect(await screen.findByText(text)).toBeInTheDocument();
    expect(screen.getByText(/Дату и время доставки согласует менеджер/)).toBeInTheDocument();
    expect(screen.queryByText(/Доставка 5 ноября/)).not.toBeInTheDocument();
  },
);
it('offers only online and cash, with a gateway list only for online payment', async () => {
  vi.mocked(api.paymentMethods.list).mockResolvedValue({
    data: [
      { id: 1, code: 'card', name: 'Картой при получении', is_active: true, sort_order: 0 },
      { id: 2, code: 'card_in_store', name: 'Райффайзен', is_active: true, sort_order: 1 },
      { id: 3, code: 'card_sberbank', name: 'Сбербанк', is_active: true, sort_order: 2 },
      { id: 4, code: 'cash', name: 'Наличные', is_active: true, sort_order: 3 },
    ],
  });
  render(
    <MemoryRouter>
      <Checkout />
    </MemoryRouter>,
  );
  await waitFor(() => expect(screen.getByRole('radio', { name: 'Онлайн' })).toBeChecked());
  expect(screen.queryByRole('radio', { name: 'Другие способы' })).not.toBeInTheDocument();
  expect(screen.getAllByText('Райффайзен')).toHaveLength(1);
  fireEvent.click(screen.getByRole('combobox', { name: 'Способ оплаты' }));
  expect(screen.getAllByRole('option')).toHaveLength(2);
  fireEvent.click(screen.getByRole('option', { name: 'Сбербанк' }));
  expect(screen.getByRole('combobox', { name: 'Способ оплаты' })).toHaveTextContent('Сбербанк');
  fireEvent.click(screen.getByRole('radio', { name: 'Наличными при получении' }));
  expect(screen.queryByRole('combobox', { name: 'Способ оплаты' })).not.toBeInTheDocument();
});


it('direct private bundle keeps the selected SKU, region and quote component totals through checkout', async () => {
  const items = [{product_id: 11, quantity: 1}, {product_id: 12, quantity: 1}];
  vi.mocked(api.orders.prepareBundle).mockResolvedValue({items, subtotal:19230, priced_components:[
    {product_id:11,name:'Шкаф',sku:'TEST-11',quantity:1,unit_price:14802.04,total:14802.04},
    {product_id:12,name:'Антресоль',sku:'TEST-12',quantity:1,unit_price:4427.96,total:4427.96},
  ]});
  vi.mocked(api.shipping.quote).mockResolvedValue({available:true,subtotal:16130,options:[],selected:{
    warehouse_id:4,warehouse_name:'Центральный',delivery_cost:3100,assembly_cost:0,total_fulfillment_cost:3100,
    service_options:{assembly:{available:false,required:false,price:null},handling:[],additional:[]},
  },priced_components:[
    {product_id:11,name:'Шкаф',sku:'TEST-11',quantity:1,unit_price:12415.86,total:12415.86},
    {product_id:12,name:'Антресоль',sku:'TEST-12',quantity:1,unit_price:3714.14,total:3714.14},
  ]} as Awaited<ReturnType<typeof api.shipping.quote>>);
  render(<MemoryRouter initialEntries={['/checkout?bundle_id=77&primary_sku_id=78&quantity=1&offer=2']}><Checkout regionId={57}/></MemoryRouter>);
  await contacts();
  await waitFor(()=>expect(api.orders.prepareBundle).toHaveBeenCalledWith(77,78,1,57,'2'));
  fireEvent.click(screen.getByText('Выбрать дом'));
  await waitFor(()=>expect(api.shipping.quote).toHaveBeenCalledWith(expect.objectContaining({bundle_id:77,primary_sku_id:78,bundle_quantity:1,region_id:57,items}),'2'));
  await waitFor(()=>expect(screen.getByLabelText('Итоговая стоимость')).toHaveTextContent(/19\s230/));
  expect(screen.getAllByText(/12\s415,86/).length).toBeGreaterThan(0);
  expect(screen.queryByText(/14\s802,04/)).not.toBeInTheDocument();
  expect(screen.getByRole('button',{name:'Оформить заказ'})).toBeDisabled();
  fireEvent.submit(screen.getByRole('button',{name:'Оформить заказ'}).closest('form')!);
  expect(api.orders.create).not.toHaveBeenCalled();
  fireEvent.click(await screen.findByRole('button',{name:'Подтвердить новую стоимость'}));
  expect(api.orders.create).not.toHaveBeenCalled();
  await waitFor(()=>expect(screen.getByRole('button',{name:'Оформить заказ'})).toBeEnabled());
  fireEvent.submit(screen.getByRole('button',{name:'Оформить заказ'}).closest('form')!);
  await waitFor(()=>expect(api.orders.create).toHaveBeenCalledWith(expect.objectContaining({bundle_id:77,primary_sku_id:78,bundle_quantity:1,region_id:57,expected_subtotal:16130}),'2'));
});


function expectConfirmationUnavailable() {
  const button = screen.queryByRole('button', { name: 'Подтвердить новую стоимость' });
  if (button) expect(button).toBeDisabled();
}

// Synthetic authoritative calculations. The total and line signature are server facts,
// not prices assembled from stale prepared/cart rows by the checkout UI.
const deliveryWarehouse = { warehouse_id: 4, warehouse_name: 'Центральный', delivery_cost: 500, assembly_cost: 0, total_fulfillment_cost: 500 };
const alternateWarehouse = { warehouse_id: 8, warehouse_name: 'Другой', delivery_cost: 900, assembly_cost: 0, total_fulfillment_cost: 900 };
function deliveryQuote(
  subtotal: number,
  pricing_signature?: string,
  priced_cart_items?: Array<{ id: number; price: number; total: number; quantity: number }>,
  selected = deliveryWarehouse,
  options: typeof deliveryWarehouse[] = [],
): WarehouseQuote {
  return { available: true, subtotal, pricing_signature, priced_cart_items, selected, options } as WarehouseQuote;
}

it('direct private nonbundle adopts authoritative rows and requires confirmation before posting the exact price signature', async () => {
  const preparedSignature = 'a'.repeat(64);
  const quoteSignature = 'b'.repeat(64);
  vi.mocked(api.orders.prepare).mockResolvedValue({ items: [{ product_id: 42, quantity: 2 }], subtotal: 2000, unit_price: 1000, pricing_signature: preparedSignature } as Awaited<ReturnType<typeof api.orders.prepare>>);
  const pending = deferred<Awaited<ReturnType<typeof api.shipping.quote>>>();
  vi.mocked(api.shipping.quote).mockReturnValueOnce(pending.promise);
  render(<MemoryRouter initialEntries={['/checkout?product_id=42&quantity=2&offer=2']}><Checkout regionId={57}/></MemoryRouter>);
  await contacts();
  await waitFor(() => expect(api.orders.prepare).toHaveBeenCalledWith(42, 2, 57, '2'));
  expect(await screen.findByText('Товар № 42')).toBeInTheDocument();
  expect(screen.getByText('Товар № 42').parentElement).toHaveTextContent(/2 шт\. × 1\s000/);
  fireEvent.click(screen.getByText('Выбрать дом'));
  await waitFor(() => expect(api.shipping.quote).toHaveBeenCalled());
  expect(screen.getByRole('button', { name: 'Оформить заказ' })).toBeDisabled();
  expectConfirmationUnavailable();
  fireEvent.submit(screen.getByRole('button', { name: 'Оформить заказ' }).closest('form')!);
  expect(api.orders.create).not.toHaveBeenCalled();

  await act(async () => pending.resolve({ ...deliveryQuote(1800, quoteSignature), priced_components: [
    { product_id: 42, name: 'Тестовый товар', sku: 'TEST-42', quantity: 2, unit_price: 900, total: 1800 },
  ] }));
  const row = (await screen.findByText('Тестовый товар')).parentElement;
  expect(row).toHaveTextContent(/2 шт\. × 900/);
  expect(row).toHaveTextContent(/1\s800 ₽/);
  expect(row).not.toHaveTextContent(/1\s000 ₽|2\s000 ₽/);
  expect(screen.getByLabelText('Итоговая стоимость')).toHaveTextContent(/2\s300/);
  expect(screen.getByRole('alert')).toHaveTextContent('Цена изменилась');
  expect(screen.getByRole('button', { name: 'Оформить заказ' })).toBeDisabled();
  fireEvent.submit(screen.getByRole('button', { name: 'Оформить заказ' }).closest('form')!);
  expect(api.orders.create).not.toHaveBeenCalled();
  const confirm = screen.getByRole('button', { name: 'Подтвердить новую стоимость' });
  expect(confirm).toBeEnabled();
  fireEvent.click(confirm);
  await waitFor(() => expect(screen.getByRole('button', { name: 'Оформить заказ' })).toBeEnabled());
  expect(api.orders.create).not.toHaveBeenCalled();
  expect(api.shipping.quote).toHaveBeenCalledWith(expect.objectContaining({ region_id: 57, items: [{ product_id: 42, quantity: 2 }] }), '2');
  fireEvent.submit(screen.getByRole('button', { name: 'Оформить заказ' }).closest('form')!);
  await waitFor(() => expect(api.orders.create).toHaveBeenCalledTimes(1));
  expect(api.orders.create).toHaveBeenCalledWith(expect.objectContaining({ region_id: 57, items: [{ product_id: 42, quantity: 2 }], expected_subtotal: 1800, expected_pricing_signature: quoteSignature, expected_fulfillment_cost: 500 }), '2');
});

it('cart recognizes an equal-subtotal line signature change and invalidates confirmation on a later quote', async () => {
  const cartSignature = 'a'.repeat(64);
  const firstSignature = 'b'.repeat(64);
  const secondSignature = 'c'.repeat(64);
  cart.subtotal = 2000;
  cart.pricing_signature = cartSignature;
  cart.items = [
    { id: 1, product_id: 17, name: 'Стол', price: 1000, total: 1000, stock: 3, quantity: 1 },
    { id: 2, product_id: 21, name: 'Стул', price: 1000, total: 1000, stock: 3, quantity: 1 },
  ];
  const first = deliveryQuote(2000, firstSignature, [
    { id: 1, price: 800, total: 800, quantity: 1 }, { id: 2, price: 1200, total: 1200, quantity: 1 },
  ], deliveryWarehouse, [deliveryWarehouse, alternateWarehouse]);
  const pending = deferred<Awaited<ReturnType<typeof api.shipping.quote>>>();
  vi.mocked(api.shipping.quote).mockResolvedValueOnce(first).mockReturnValueOnce(pending.promise);
  render(<MemoryRouter><Checkout /></MemoryRouter>);
  await contacts();
  fireEvent.click(screen.getByText('Выбрать дом'));
  expect(await screen.findByRole('button', { name: 'Подтвердить новую стоимость' })).toBeEnabled();
  expect(screen.getByRole('alert')).toHaveTextContent('Цена изменилась');
  expect(screen.getByText('Стол').parentElement).toHaveTextContent(/1 шт\. × 800/);
  expect(screen.getByText('Стул').parentElement).toHaveTextContent(/1 шт\. × 1\s200/);
  expect(screen.getByLabelText('Итоговая стоимость')).toHaveTextContent(/2\s500/);
  expect(screen.getByRole('button', { name: 'Оформить заказ' })).toBeDisabled();
  fireEvent.submit(screen.getByRole('button', { name: 'Оформить заказ' }).closest('form')!);
  expect(api.orders.create).not.toHaveBeenCalled();
  fireEvent.click(screen.getByRole('button', { name: 'Подтвердить новую стоимость' }));
  await waitFor(() => expect(screen.getByRole('button', { name: 'Оформить заказ' })).toBeEnabled());
  expect(api.orders.create).not.toHaveBeenCalled();

  fireEvent.click(screen.getByRole('combobox', { name: 'Вариант доставки' }));
  fireEvent.click(screen.getByRole('option', { name: /Другой.*900/ }));
  await waitFor(() => expect(api.shipping.quote).toHaveBeenLastCalledWith(expect.objectContaining({ warehouse_id: 8 })));
  expect(screen.getByRole('button', { name: 'Оформить заказ' })).toBeDisabled();
  expectConfirmationUnavailable();
  fireEvent.submit(screen.getByRole('button', { name: 'Оформить заказ' }).closest('form')!);
  expect(api.orders.create).not.toHaveBeenCalled();

  await act(async () => pending.resolve(deliveryQuote(2200, secondSignature, [
    { id: 1, price: 950, total: 950, quantity: 1 }, { id: 2, price: 1250, total: 1250, quantity: 1 },
  ], alternateWarehouse, [deliveryWarehouse, alternateWarehouse])));
  expect(await screen.findByRole('button', { name: 'Подтвердить новую стоимость' })).toBeEnabled();
  expect(screen.getByRole('alert')).toHaveTextContent('Цена изменилась');
  expect(screen.getByText('Стол').parentElement).toHaveTextContent(/1 шт\. × 950/);
  expect(screen.getByText('Стул').parentElement).toHaveTextContent(/1 шт\. × 1\s250/);
  expect(screen.getByLabelText('Итоговая стоимость')).toHaveTextContent(/3\s100/);
  expect(screen.getByRole('button', { name: 'Оформить заказ' })).toBeDisabled();
  fireEvent.submit(screen.getByRole('button', { name: 'Оформить заказ' }).closest('form')!);
  expect(api.orders.create).not.toHaveBeenCalled();
  fireEvent.click(screen.getByRole('button', { name: 'Подтвердить новую стоимость' }));
  await waitFor(() => expect(screen.getByRole('button', { name: 'Оформить заказ' })).toBeEnabled());
  expect(api.orders.create).not.toHaveBeenCalled();
  fireEvent.submit(screen.getByRole('button', { name: 'Оформить заказ' }).closest('form')!);
  await waitFor(() => expect(api.orders.create).toHaveBeenCalledTimes(1));
  expect(vi.mocked(api.orders.create).mock.calls[0][0]).toMatchObject({ warehouse_id: 8, expected_subtotal: 2200, expected_pricing_signature: secondSignature, expected_fulfillment_cost: 900 });
});

it.each([
  { name: 'addition', before: [{ id: 1, product_id: 17, name: 'Стол', price: 1000, total: 1000, stock: 3, quantity: 1 }], after: [{ id: 1, product_id: 17, name: 'Стол', price: 1000, total: 1000, stock: 3, quantity: 1 }, { id: 2, product_id: 21, name: 'Стул', price: 500, total: 500, stock: 3, quantity: 1 }] },
  { name: 'removal', before: [{ id: 1, product_id: 17, name: 'Стол', price: 1000, total: 1000, stock: 3, quantity: 1 }, { id: 2, product_id: 21, name: 'Стул', price: 500, total: 500, stock: 3, quantity: 1 }], after: [{ id: 2, product_id: 21, name: 'Стул', price: 500, total: 500, stock: 3, quantity: 1 }] },
  { name: 'same total replacement', before: [{ id: 1, product_id: 17, name: 'Стол', price: 1000, total: 1000, stock: 3, quantity: 1 }], after: [{ id: 2, product_id: 21, name: 'Стул', price: 1000, total: 1000, stock: 3, quantity: 1 }] },
])('refreshes entire cart after $name before any confirmation', async ({before, after}) => {
  cart.items = before; cart.subtotal = before.reduce((n,x)=>n+x.total,0);cart.pricing_signature = 'a'.repeat(64);
  const subtotal = after.reduce((n,x)=>n+x.total,0), signature = 'b'.repeat(64);
  const updated = deliveryQuote(subtotal, signature, after.map(({id,price,total,quantity})=>({id,price,total,quantity})));
  const refresh = deferred<void>();
  const recalculation = deferred<Awaited<ReturnType<typeof api.shipping.quote>>>();
  reload.mockImplementation(async () => { await refresh.promise; cart.items=after;cart.subtotal=subtotal;cart.pricing_signature=signature; });
  vi.mocked(api.shipping.quote).mockResolvedValueOnce(updated).mockReturnValueOnce(recalculation.promise);
  render(<MemoryRouter><Checkout/></MemoryRouter>);
  await contacts();fireEvent.click(screen.getByText('Выбрать дом'));
  await waitFor(()=>expect(reload).toHaveBeenCalledTimes(1));
  expect(screen.getByRole('button',{name:'Оформить заказ'})).toBeDisabled();expectConfirmationUnavailable();
  fireEvent.submit(screen.getByRole('button',{name:'Оформить заказ'}).closest('form')!);expect(api.orders.create).not.toHaveBeenCalled();
  await act(async()=>refresh.resolve());await waitFor(()=>expect(api.shipping.quote).toHaveBeenCalledTimes(2));
  expectConfirmationUnavailable();
  await act(async()=>recalculation.resolve(updated));
  for(const item of after)expect(await screen.findByText(item.name)).toBeInTheDocument();
  for(const item of before.filter(x=>!after.some(y=>y.id===x.id)))expect(screen.queryByText(item.name)).not.toBeInTheDocument();
  expect(screen.getByRole('button',{name:'Оформить заказ'})).toBeDisabled();
  fireEvent.click(await screen.findByRole('button',{name:'Подтвердить новую стоимость'}));
  await waitFor(()=>expect(screen.getByRole('button',{name:'Оформить заказ'})).toBeEnabled());
  expect(api.orders.create).not.toHaveBeenCalled();
  fireEvent.submit(screen.getByRole('button',{name:'Оформить заказ'}).closest('form')!);
  await waitFor(()=>expect(api.orders.create).toHaveBeenCalledWith(expect.objectContaining({expected_subtotal:subtotal,expected_pricing_signature:signature})));
});

it('reconciles an unchanged row id/quantity when the authoritative offer or kit composition signature changes', async () => {
  cart.cart_composition_signature = 'a'.repeat(64);cart.pricing_signature='1'.repeat(64);
  const changed = {...deliveryQuote(1000,'2'.repeat(64),[{id:1,quantity:1,price:1000,total:1000}]),cart_composition_signature:'b'.repeat(64)};
  reload.mockImplementation(async()=>{ cart.items=[{...cart.items[0],name:'Стол, актуальная комплектация'}];cart.cart_composition_signature=changed.cart_composition_signature;cart.pricing_signature=changed.pricing_signature; });
  vi.mocked(api.shipping.quote).mockResolvedValue(changed);
  render(<MemoryRouter><Checkout/></MemoryRouter>);await contacts();fireEvent.click(screen.getByText('Выбрать дом'));
  expect(await screen.findByText('Стол, актуальная комплектация')).toBeInTheDocument();
  await waitFor(()=>expect(api.shipping.quote).toHaveBeenCalledTimes(2));expect(reload).toHaveBeenCalledTimes(1);
  expect(await screen.findByRole('button',{name:'Подтвердить новую стоимость'})).toBeEnabled();
  expect(screen.getByRole('button',{name:'Оформить заказ'})).toBeDisabled();expect(api.orders.create).not.toHaveBeenCalled();
});

it('clears stale checkout contents if another tab empties the cart and never confirms', async () => {
  reload.mockImplementation(async()=>{cart.items=[];cart.subtotal=0;cart.pricing_signature=undefined;});
  vi.mocked(api.shipping.quote).mockRejectedValue({status:422,data:{available:false,selected:null,options:[],subtotal:0,priced_cart_items:[],message:'Корзина пуста.'}});
  render(<MemoryRouter><Checkout/></MemoryRouter>);await contacts();fireEvent.click(screen.getByText('Выбрать дом'));
  await waitFor(()=>expect(screen.queryByText('Стол')).not.toBeInTheDocument());
  expect(await screen.findByText(/Нет товаров для оформления/)).toBeInTheDocument();expectConfirmationUnavailable();
  expect(screen.getByRole('button',{name:'Оформить заказ'})).toBeDisabled();expect(api.shipping.quote).toHaveBeenCalledTimes(1);expect(api.orders.create).not.toHaveBeenCalled();
});

it('discards a late quote for the old cart when a newer cart has already been rendered', async () => {
  const late=deferred<Awaited<ReturnType<typeof api.shipping.quote>>>();
  const fresh={...deliveryQuote(1000,'b'.repeat(64),[{id:2,quantity:1,price:1000,total:1000}]),cart_composition_signature:'b'.repeat(64)};
  cart.cart_composition_signature='a'.repeat(64);cart.pricing_signature='a'.repeat(64);
  vi.mocked(api.shipping.quote).mockReturnValueOnce(late.promise).mockResolvedValueOnce(fresh);
  const {rerender}=render(<MemoryRouter><Checkout/></MemoryRouter>);await contacts();fireEvent.click(screen.getByText('Выбрать дом'));
  await waitFor(()=>expect(api.shipping.quote).toHaveBeenCalledTimes(1));
  cart.items=[{id:2,product_id:21,name:'Стул',price:1000,total:1000,stock:3,quantity:1}];cart.pricing_signature='b'.repeat(64);cart.cart_composition_signature='b'.repeat(64);
  rerender(<MemoryRouter><Checkout/></MemoryRouter>);
  await act(async()=>late.resolve({...deliveryQuote(1000,'a'.repeat(64),[{id:1,quantity:1,price:1000,total:1000}]),cart_composition_signature:'a'.repeat(64)}));
  await waitFor(()=>expect(api.shipping.quote).toHaveBeenCalledTimes(2));expect(await screen.findByText('Стул')).toBeInTheDocument();expect(screen.queryByText('Стол')).not.toBeInTheDocument();
  expect(reload).not.toHaveBeenCalled();expect(await screen.findByRole('button',{name:'Подтвердить новую стоимость'})).toBeEnabled();expect(api.orders.create).not.toHaveBeenCalled();
});

it('bounds repeated composition mismatch and fails closed until an explicit retry', async () => {
  const changed=deliveryQuote(1000,'b'.repeat(64),[{id:9,quantity:1,price:1000,total:1000}]);
  vi.mocked(api.shipping.quote).mockResolvedValue(changed);reload.mockResolvedValue(undefined);
  render(<MemoryRouter><Checkout/></MemoryRouter>);await contacts();fireEvent.click(screen.getByText('Выбрать дом'));
  expect(await screen.findByText(/Состав корзины изменился. Повторите расчёт/)).toBeInTheDocument();
  expect(api.shipping.quote).toHaveBeenCalledTimes(3);expect(reload).toHaveBeenCalledTimes(2);
  expectConfirmationUnavailable();expect(screen.getByRole('button',{name:'Оформить заказ'})).toBeDisabled();
  fireEvent.submit(screen.getByRole('button',{name:'Оформить заказ'}).closest('form')!);expect(api.orders.create).not.toHaveBeenCalled();
  vi.mocked(api.shipping.quote).mockResolvedValue(deliveryQuote(1000,undefined,[{id:1,quantity:1,price:1000,total:1000}]));
  fireEvent.click(screen.getByRole('button',{name:'Повторить расчёт'}));
  expect(await screen.findByRole('button',{name:'Подтвердить новую стоимость'})).toBeEnabled();
  expect(screen.getByRole('button',{name:'Оформить заказ'})).toBeDisabled();
});

const preparedOfferFixture = (second = {id: 42, product_id: 22, sku:'FIXTURE-B',name:'Тестовый стол',quantity:1,unit_price:7500,total:7500,bundle_components:[]},signature='a'.repeat(64)): PreparedOfferQuote => ({
  mode:'prepared_offer_checkout',offer_id:81,items:[{product_id:21,quantity:1},{product_id:second.product_id,quantity:second.quantity}],
  offer_items:[{id:41,product_id:21,sku:'FIXTURE-A',name:'Тестовый шкаф',quantity:1,unit_price:16130,total:16130,bundle_components:[]},second],
  subtotal:16130+second.total,pricing_signature:signature,
});
function preparedDelivery(data:PreparedOfferQuote):WarehouseQuote {
  return {available:true,subtotal:data.subtotal,pricing_signature:data.pricing_signature,prepared_offer:data,options:[],selected:{warehouse_id:4,warehouse_name:'Центральный',delivery_cost:3100,assembly_cost:0,total_fulfillment_cost:3100,service_options:{assembly:{available:false,required:false,price:null},handling:[],additional:[]}}};
}

it('prepares the manager-selected goods independently of the ordinary cart and submits only the authorized offer id',async()=>{
  const offer=preparedOfferFixture();
  vi.mocked(api.orders.prepareOffer).mockResolvedValue(offer);
  vi.mocked(api.shipping.quote).mockResolvedValue(preparedDelivery(offer));
  render(<MemoryRouter initialEntries={['/checkout?offer=81&prepared=1']}><Checkout/></MemoryRouter>);
  expect(await screen.findByText('Тестовый шкаф')).toBeInTheDocument();
  expect(screen.getByText('Тестовый стол')).toBeInTheDocument();
  expect(screen.queryByText('Стол',{exact:true})).not.toBeInTheDocument();
  await contacts();fireEvent.click(screen.getByText('Выбрать дом'));
  await waitFor(()=>expect(screen.getByLabelText('Итоговая стоимость')).toHaveTextContent(/26\s730/));
  expect(api.shipping.quote).toHaveBeenCalledWith(expect.objectContaining({prepared_offer_id:81}), '81');
  expect(vi.mocked(api.shipping.quote).mock.calls[0][0]).not.toHaveProperty('items');
  fireEvent.submit(screen.getByRole('button',{name:'Оформить заказ'}).closest('form')!);
  await waitFor(()=>expect(api.orders.create).toHaveBeenCalledWith(expect.objectContaining({prepared_offer_id:81,expected_subtotal:23630,expected_pricing_signature:offer.pricing_signature,expected_fulfillment_cost:3100}),'81'));
  expect(vi.mocked(api.orders.create).mock.calls[0][0]).not.toHaveProperty('items');
  expect(reload).not.toHaveBeenCalled();
});

it('distinguishes equal-name equal-price selected offer variants by the actual SKU and size', async () => {
  const base = preparedOfferFixture();
  const offer = {
    ...base, subtotal: 15000,
    offer_items: [
      { ...base.offer_items[0], name: 'Одинаковый шкаф', sku: 'FIXTURE-120', unit_price: 7500, total: 7500,
        variation_attributes: [{ attribute_slug: 'size', value_slug: '120-200', value_name: '120 × 200 см' }] },
      { ...base.offer_items[1], name: 'Одинаковый шкаф', sku: 'FIXTURE-160', unit_price: 7500, total: 7500,
        variation_attributes: [{ attribute_slug: 'size', value_slug: '160-200', value_name: '160 × 200 см' }],
        bundle_components: [{ product_id: 23, name: 'Тестовая деталь', quantity_per_bundle: 1 }] },
    ],
  };
  vi.mocked(api.orders.prepareOffer).mockResolvedValue(offer);
  vi.mocked(api.shipping.quote).mockResolvedValue(preparedDelivery(offer));
  render(<MemoryRouter initialEntries={['/checkout?offer=81&prepared=1']}><Checkout/></MemoryRouter>);
  expect(await screen.findAllByText('Одинаковый шкаф')).toHaveLength(2);
  const first = screen.getByText('Артикул: FIXTURE-120').parentElement!;
  const second = screen.getByText('Артикул: FIXTURE-160').parentElement!;
  expect(first).toHaveTextContent('120 × 200 см');
  expect(first).not.toHaveTextContent('160 × 200 см');
  expect(second).toHaveTextContent('160 × 200 см');
  expect(second).not.toHaveTextContent('120 × 200 см');
  expect(second).toHaveTextContent('Комплектация: Тестовая деталь');
  expect(screen.queryByText('Стол', { exact: true })).not.toBeInTheDocument();
  await contacts();fireEvent.click(screen.getByText('Выбрать дом'));
  await waitFor(()=>expect(screen.getByLabelText('Итоговая стоимость')).toHaveTextContent(/18\s100/));
  expect(screen.getByText('Артикул: FIXTURE-120').parentElement).toHaveTextContent('120 × 200 см');
  expect(screen.getByText('Артикул: FIXTURE-160').parentElement).toHaveTextContent('160 × 200 см');
  expect(reload).not.toHaveBeenCalled();
});

it('reconciles an equal-total replacement in the prepared offer before explicit confirmation',async()=>{
  const offer=preparedOfferFixture();
  const replacement=preparedOfferFixture({id:43,product_id:23,sku:'FIXTURE-C',name:'Тестовая тумба',quantity:1,unit_price:7500,total:7500,bundle_components:[]},'b'.repeat(64));
  const refreshed=deferred<WarehouseQuote>();
  vi.mocked(api.orders.prepareOffer).mockResolvedValue(offer);
  vi.mocked(api.shipping.quote).mockResolvedValueOnce(preparedDelivery(replacement)).mockReturnValueOnce(refreshed.promise);
  render(<MemoryRouter initialEntries={['/checkout?offer=81&prepared=1']}><Checkout/></MemoryRouter>);
  await screen.findByText('Тестовый стол');await contacts();fireEvent.click(screen.getByText('Выбрать дом'));
  expect(await screen.findByText('Тестовая тумба')).toBeInTheDocument();
  expect(screen.queryByText('Тестовый стол')).not.toBeInTheDocument();
  const submit=screen.getByRole('button',{name:'Оформить заказ'});
  expect(submit).toBeDisabled();
  expect(await screen.findByRole('button',{name:'Подтвердить новую стоимость'})).toBeDisabled();
  await act(async()=>refreshed.resolve(preparedDelivery(replacement)));
  expect(submit).toBeDisabled();fireEvent.click(await screen.findByRole('button',{name:'Подтвердить новую стоимость'}));
  await waitFor(()=>expect(submit).toBeEnabled());
  expect(api.orders.create).not.toHaveBeenCalled();
  fireEvent.submit(submit.closest('form')!);
  await waitFor(()=>expect(api.orders.create).toHaveBeenCalledWith(expect.objectContaining({prepared_offer_id:81,expected_pricing_signature:replacement.pricing_signature}), '81'));
});

it('never falls back to the ordinary cart when an invalid or revoked prepared offer is opened',async()=>{
  vi.mocked(api.orders.prepareOffer).mockRejectedValue({status:404});
  render(<MemoryRouter initialEntries={['/checkout?offer=81&prepared=1']}><Checkout/></MemoryRouter>);
  expect(await screen.findByRole('alert')).toHaveTextContent('Персональное предложение недоступно');
  expect(screen.queryByText('Стол',{exact:true})).not.toBeInTheDocument();
  expect(screen.getByRole('button',{name:'Оформить заказ'})).toBeDisabled();
  expect(api.orders.create).not.toHaveBeenCalled();
});

it('allows explicit removal of unavailable weighted lift and shows the reason after recalculation', async () => {
  const available = { warehouse_id: 4, warehouse_name: 'Центральный', delivery_cost: 500, assembly_cost: 0,
    total_fulfillment_cost: 500, service_options: {
      assembly: { available: false, required: false, price: null },
      handling: [{ id: 8, name: 'Лифт', requires_floor: false }], additional: [],
    },
  };
  vi.mocked(api.shipping.quote)
    .mockResolvedValueOnce({available: true, subtotal: 1000, options: [available], selected: available})
    .mockRejectedValueOnce({status: 422, data: {message: 'Подъём на лифте недоступен: не указан вес одного или нескольких товаров.'}})
    .mockResolvedValue({available: true, subtotal: 1000, options: [], selected: {...available,
      service_options: {...available.service_options, handling: [], handling_weight_unavailable: true}}});
  render(<MemoryRouter><Checkout /></MemoryRouter>);
  fireEvent.click(screen.getByText('Выбрать дом'));
  fireEvent.click(await screen.findByRole('checkbox', {name: 'Подъём / занос'}));
  const clear = await screen.findByRole('button', {name: 'Снять подъём и пересчитать'});
  expect(screen.getByRole('button', {name: 'Оформить заказ'})).toBeDisabled();
  fireEvent.click(clear);
  expect(await screen.findByText(/Стоимость можно уточнить у менеджера/)).toBeInTheDocument();
  await waitFor(() => expect(api.shipping.quote).toHaveBeenLastCalledWith(expect.objectContaining({delivery_handling_type_id: null})));
  expect(api.orders.create).not.toHaveBeenCalled();
});


it('submits from the lower payment section through the same guarded checkout form', async () => {
  render(<MemoryRouter><Checkout /></MemoryRouter>);
  const lower = screen.getByRole('button', {name: 'Оформить заказ в блоке оплаты'});
  const summary = screen.getByRole('button', {name: 'Оформить заказ'});
  expect(lower.closest('form')).toBe(summary.closest('form'));
  expect(lower).toBeDisabled();
  fireEvent.click(lower);
  expect(api.orders.create).not.toHaveBeenCalled();
  await contacts();
  fireEvent.click(screen.getByText('Выбрать дом'));
  await waitFor(() => expect(lower).toBeEnabled());
  // JSDOM's numeric input constraint validation depends on an incompatible
  // Decimal constructor; dispatch the native submit event through this button's
  // form. The real Chromium fixture verifies the actual submitter and placement.
  fireEvent.submit(lower.closest('form')!, {submitter: lower});
  await waitFor(() => expect(api.orders.create).toHaveBeenCalledTimes(1));
});
