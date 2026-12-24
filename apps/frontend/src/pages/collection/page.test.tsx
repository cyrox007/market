import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { SWRConfig } from 'swr';
import { afterEach, expect, it, vi } from 'vitest';
import { api } from '../../lib/api';
import CollectionPage from './page';

const region = vi.hoisted(() => ({ id: 1 }));
vi.mock('../../lib/api', () => ({ api: { products: { collection: vi.fn() } } }));
vi.mock('../../hooks/useRegion', () => ({
  useRegion: () => ({ region: { name: 'Москва' }, getRegionId: () => region.id }),
}));
vi.mock('../../components/ui/ProductCardConnected', () => ({
  default: ({ product }: { product: { name: string } }) => <article>{product.name}</article>,
}));

afterEach(() => {
  cleanup();
  vi.resetAllMocks();
  region.id = 1;
});

function openCollection() {
  const config = { provider: () => new Map(), shouldRetryOnError: false };
  const view = () => (
    <SWRConfig value={config}>
      <MemoryRouter initialEntries={['/collections/sale']}>
        <Routes>
          <Route path="/collections/:slug" element={<CollectionPage />} />
        </Routes>
      </MemoryRouter>
    </SWRConfig>
  );
  const { rerender } = render(view());
  return () => rerender(view());
}

function products(name: string) {
  return { data: [{ id: 1, name }] } as Awaited<ReturnType<typeof api.products.collection>>;
}

it('loads products after a server error when the buyer retries', async () => {
  vi.mocked(api.products.collection)
    .mockRejectedValueOnce({ status: 500 })
    .mockResolvedValueOnce(products('Кресло'));
  openCollection();
  fireEvent.click(await screen.findByRole('button', { name: 'Попробовать снова' }));
  expect(await screen.findByText('Кресло')).toBeVisible();
});

it('shows an empty state and reloads the list when the region changes', async () => {
  vi.mocked(api.products.collection)
    .mockResolvedValueOnce({ data: [] })
    .mockResolvedValueOnce(products('Кресло в новом регионе'));
  const rerender = openCollection();
  expect(await screen.findByText('В этой подборке пока нет товаров')).toBeVisible();
  expect(screen.getByRole('link', { name: 'Перейти в каталог' })).toHaveAttribute('href', '/catalog');
  region.id = 2;
  rerender();
  expect(await screen.findByText('Кресло в новом регионе')).toBeVisible();
  expect(api.products.collection).toHaveBeenLastCalledWith('sale', { region_id: 2 });
});

it('identifies an unknown collection', async () => {
  vi.mocked(api.products.collection).mockRejectedValueOnce({ status: 404 });
  openCollection();
  expect(await screen.findByText('Подборка не найдена')).toBeVisible();
  expect(screen.queryByRole('button', { name: 'Попробовать снова' })).not.toBeInTheDocument();
});
