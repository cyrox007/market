import { fireEvent, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { SWRConfig } from 'swr';
import { expect, it, vi } from 'vitest';
import { api, type Store } from '../../lib/api';
import Stores from './page';

vi.mock('../../lib/api', () => ({ api: { stores: { cities: vi.fn(), list: vi.fn() } } }));

it('keeps the page title while loading and recovers from a failed store request', async () => {
  vi.mocked(api.stores.cities).mockResolvedValue({ cities: ['Москва'] });
  vi.mocked(api.stores.list)
    .mockRejectedValueOnce(new Error('500'))
    .mockResolvedValueOnce({
      data: [
        {
          id: 1,
          name: 'Магазин на Мира',
          city: 'Москва',
          address: 'Мира, 1',
          phone: '+7 999 123-45-67',
        } as Store,
      ],
    });
  render(
    <SWRConfig value={{ provider: () => new Map() }}>
      <MemoryRouter>
        <Stores />
      </MemoryRouter>
    </SWRConfig>,
  );
  expect(screen.getByRole('heading', { name: 'Наши магазины' })).toBeVisible();
  fireEvent.click(await screen.findByRole('button', { name: 'Попробовать снова' }));
  expect(await screen.findByRole('link', { name: '+7 999 123-45-67' })).toHaveAttribute(
    'href',
    'tel:+79991234567',
  );
});

const defaultStoreFields = {
  slug: '',
  hours: null,
  coordinates: null,
  latitude: null,
  longitude: null,
  yandex_map: null,
  description: null,
  image: null,
  image_thumb: null,
  image_hd: null,
  image_fullhd: null,
  full_path: null,
  seo: null,
};

it('filters using canonical resource city, uses actual pickup readiness and no fake map', async () => {
  vi.mocked(api.stores.list).mockResolvedValue({
    data: [
      {
        ...defaultStoreFields,
        id: 1,
        name: 'Салон 1',
        city: 'Липецк',
        address: 'Тестовый адрес',
        phone: '',
        pickup_enabled: true,
        has_own_stock: false,
        coordinates_array: null,
      },
      {
        ...defaultStoreFields,
        id: 2,
        name: 'Салон 2',
        city: 'Воронеж',
        address: '',
        phone: '',
        pickup_enabled: false,
        has_own_stock: true,
        coordinates_array: null,
      },
    ],
  });
  render(
    <SWRConfig value={{ provider: () => new Map() }}>
      <MemoryRouter>
        <Stores />
      </MemoryRouter>
    </SWRConfig>,
  );
  expect(await screen.findByRole('heading', { name: 'Салон 1' })).toBeVisible();
  expect(screen.getByText('Самовывоз по подтверждённому заказу')).toBeVisible();
  expect(screen.queryByTitle(/Магазин на карте/)).not.toBeInTheDocument();
  expect(screen.getByText('Есть собственный склад')).toBeVisible();
  fireEvent.change(screen.getByLabelText('Город'), { target: { value: 'Воронеж' } });
  expect(screen.queryByRole('heading', { name: 'Салон 1' })).not.toBeInTheDocument();
  expect(screen.getByRole('heading', { name: 'Салон 2' })).toBeVisible();
  expect(screen.queryByText('Самовывоз по подтверждённому заказу')).not.toBeInTheDocument();
  expect(screen.queryByRole('link', { name: 'Маршрут' })).not.toBeInTheDocument();
});
