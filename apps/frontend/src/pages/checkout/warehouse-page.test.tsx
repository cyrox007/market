import { act, cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { MemoryRouter } from 'react-router-dom';
import WarehouseCheckout from './warehouse-page';
import { RegionContext } from '../../contexts/region-context';
import { api } from '../../lib/api';
import { deferred } from '../../test/deferred';
import type { User } from '../../lib/api';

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
    orders: { create: vi.fn(), prepare: vi.fn(), prepareBundle: vi.fn() },
    shipping: { quote: vi.fn(), pickupOptions: vi.fn() },
  },
}));

beforeEach(() => {
  vi.clearAllMocks();
  window.matchMedia = vi
    .fn()
    .mockReturnValue({ matches: false, addEventListener: vi.fn(), removeEventListener: vi.fn() });
  auth.user = null;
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

async function contacts() {
  fireEvent.change(screen.getByLabelText('Фамилия'), { target: { value: 'Иванов' } });
  fireEvent.change(screen.getByLabelText('Имя'), { target: { value: 'Покупатель' } });
  fireEvent.change(screen.getByLabelText('Телефон'), { target: { value: '+79001234567' } });
  fireEvent.change(screen.getByLabelText('Почта'), { target: { value: 'buyer@example.test' } });
  await waitFor(() =>
    expect(screen.getByRole('radio', { name: 'Наличными при получении' })).toBeChecked(),
  );
}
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
it('does not silently resubmit after a changed price', async () => {
  vi.mocked(api.orders.create).mockRejectedValueOnce({ status: 409 });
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
  await waitFor(() => expect(reload).toHaveBeenCalled());
  expect(api.orders.create).toHaveBeenCalledTimes(1);
  await waitFor(() => expect(screen.getByRole('button', { name: 'Оформить заказ' })).toBeEnabled());
  expect(screen.getByRole('alert')).toHaveTextContent('Цена изменилась');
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
    expect(screen.getByLabelText('Итоговая стоимость')).toHaveTextContent(/1\s500/),
  );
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
  fireEvent.submit(screen.getByRole('button',{name:'Оформить заказ'}).closest('form')!);
  await waitFor(()=>expect(api.orders.create).toHaveBeenCalledWith(expect.objectContaining({bundle_id:77,primary_sku_id:78,bundle_quantity:1,region_id:57,expected_subtotal:16130}),'2'));
});
