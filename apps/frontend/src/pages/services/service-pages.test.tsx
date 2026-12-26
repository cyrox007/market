import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { SWRConfig } from 'swr';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { CustomerLocality, PaymentMethod, Store } from '../../lib/api';
import { api } from '../../lib/api';
import { RegionContext, type RegionContextType } from '../../contexts/region-context';
import Delivery from '../delivery/page';
import Pickup from '../pickup/page';
import Payment from '../payment/page';

vi.mock('../../lib/api', () => ({
  api: { stores: { list: vi.fn() }, paymentMethods: { list: vi.fn() } },
}));
vi.mock('../../components/LocationModal', () => ({
  default: ({ isOpen }: { isOpen: boolean }) =>
    isOpen ? <div role="dialog">Выбор города</div> : null,
}));

const locality: CustomerLocality = {
  externalId: 'test-city',
  name: 'Тестовый город',
  label: 'Тестовый город, область',
  source: 'gar',
};
const baseRegion: RegionContextType = {
  locality,
  locationReady: true,
  region: { id: 101, name: 'Тестовая область', type: 'region' },
  selectLocality: vi.fn(),
  selectRegion: vi.fn(),
  getRegionId: () => 101,
};
function fixtureStore(id: number, name: string, extra: Record<string, unknown> = {}) {
  return {
    id,
    name,
    address: 'Тестовая улица, 1',
    city: locality.name,
    pickup_enabled: true,
    locality,
    ...extra,
  } as unknown as Store;
}
function method(
  id: number,
  code: string,
  name: string,
  extra: Partial<PaymentMethod> = {},
): PaymentMethod {
  return {
    id,
    code,
    name,
    is_active: true,
    selectable: true,
    availability: 'available',
    sort_order: id,
    ...extra,
  };
}
function page(Page: typeof Delivery, region = baseRegion) {
  const cache = new Map();
  const element = (value: RegionContextType) => (
    <SWRConfig value={{ provider: () => cache, dedupingInterval: 0 }}>
      <MemoryRouter>
        <RegionContext.Provider value={value}>
          <Page />
        </RegionContext.Provider>
      </MemoryRouter>
    </SWRConfig>
  );
  const view = render(element(region));
  return { ...view, region: (value: RegionContextType) => view.rerender(element(value)) };
}
beforeEach(() => vi.resetAllMocks());

describe('L05/L10 — подтверждённые условия услуг', () => {
  it('delivery points to existing checkout, no fake prices, no duplicate quote', () => {
    page(Delivery);
    expect(screen.getByRole('heading', { name: 'Доставка и сборка' })).toBeVisible();
    expect(screen.getByRole('link', { name: 'Перейти к оформлению' })).toHaveAttribute(
      'href',
      '/checkout',
    );
    expect(screen.queryByText(/30 000|1 500|экспресс|бесплатно|4 часа/i)).not.toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Изменить' }));
    expect(screen.getByRole('dialog')).toBeVisible();
    expect(api.stores.list).not.toHaveBeenCalled();
    expect(api.paymentMethods.list).not.toHaveBeenCalled();
  });

  it('pickup requires actual readiness and exact locality identity, not same city name', async () => {
    vi.mocked(api.stores.list).mockResolvedValue({
      data: [
        fixtureStore(1, 'Подтверждённая точка', { hours: '10:00–18:00' }),
        fixtureStore(2, 'Отключённый магазин', { pickup_enabled: false }),
        fixtureStore(3, 'Другой одноимённый город', {
          locality: { ...locality, externalId: 'other' },
        }),
        fixtureStore(4, 'Другой справочник', { locality: { ...locality, source: 'kladr' } }),
        fixtureStore(5, 'Нет адреса', { address: ' ' }),
        fixtureStore(6, 'Точка не подтверждена', { pickup_enabled: undefined }),
      ],
    });
    page(Pickup);
    expect(await screen.findByText('Подтверждённая точка')).toBeVisible();
    expect(screen.getByText('10:00–18:00')).toBeVisible();
    for (const name of [
      'Отключённый магазин',
      'Другой одноимённый город',
      'Другой справочник',
      'Нет адреса',
      'Точка не подтверждена',
    ])
      expect(screen.queryByText(name)).not.toBeInTheDocument();
    expect(screen.getByText(/Готовность конкретного заказа/)).toBeVisible();
  });

  it('pickup distinguishes missing locality, loading and retryable failure from empty results', async () => {
    const view = page(Pickup, { ...baseRegion, locality: null, locationReady: false });
    expect(screen.getByText('Загрузка региона…')).toBeVisible();
    expect(api.stores.list).not.toHaveBeenCalled();
    view.region({ ...baseRegion, locality: null });
    expect(screen.getByText(/Выберите населённый пункт, чтобы увидеть/)).toBeVisible();
    vi.mocked(api.stores.list)
      .mockRejectedValueOnce(new Error('503'))
      .mockResolvedValueOnce({ data: [] });
    view.region(baseRegion);
    expect(await screen.findByRole('alert')).toHaveTextContent('Доступность не подтверждена');
    fireEvent.click(screen.getByRole('button', { name: 'Повторить загрузку' }));
    expect(await screen.findByText(/пока нет подтверждённых публичных точек/)).toBeVisible();
  });

  it('payment uses selected region only and excludes disabled, unsupported and coming-soon methods', async () => {
    vi.mocked(api.paymentMethods.list).mockResolvedValue({
      data: [
        method(1, 'cash', 'Наличные'),
        method(2, 'card_sberbank', 'Тестовый банк'),
        method(3, 'card_ecom', 'Скоро', { is_coming_soon: true }),
        method(4, 'card_in_store', 'Отключено', { selectable: false }),
        method(5, 'unknown', 'Не поддерживается'),
        method(6, 'card_in_store', 'Не активно', { is_active: false }),
        method(7, 'card_ecom', 'Статус скоро', { availability: 'coming_soon' }),
      ],
    });
    const view = page(Payment, { ...baseRegion, region: null, locationReady: false });
    expect(api.paymentMethods.list).not.toHaveBeenCalled();
    view.region({ ...baseRegion, region: null });
    expect(screen.getByText(/для вашего региона пока не подтверждены/)).toBeVisible();
    expect(api.paymentMethods.list).not.toHaveBeenCalled();
    view.region(baseRegion);
    expect(await screen.findByText('Тестовый банк')).toBeVisible();
    expect(api.paymentMethods.list).toHaveBeenCalledWith({ region_id: 101 });
    expect(screen.getByText('Наличными при получении')).toBeVisible();
    for (const name of ['Скоро', 'Отключено', 'Не поддерживается', 'Не активно', 'Статус скоро'])
      expect(screen.queryByText(name)).not.toBeInTheDocument();
  });

  it('does not show stale payment results from another region and offers retry on error', async () => {
    let finish!: (data: { data: PaymentMethod[] }) => void;
    vi.mocked(api.paymentMethods.list)
      .mockImplementationOnce(
        () =>
          new Promise((resolve) => {
            finish = resolve;
          }),
      )
      .mockRejectedValueOnce(new Error('503'))
      .mockResolvedValueOnce({ data: [] });
    const view = page(Payment);
    await waitFor(() => expect(api.paymentMethods.list).toHaveBeenCalledTimes(1));
    view.region({ ...baseRegion, region: { ...baseRegion.region!, id: 202 } });
    expect(await screen.findByRole('alert')).toHaveTextContent('Доступность не подтверждена');
    await act(async () => finish({ data: [method(1, 'cash', 'Старая оплата')] }));
    expect(screen.queryByText('Наличными при получении')).not.toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Повторить загрузку' }));
    expect(await screen.findByText(/Нет опубликованных доступных способов/)).toBeVisible();
    expect(api.paymentMethods.list).toHaveBeenLastCalledWith({ region_id: 202 });
  });
});
