import { act, render, screen, waitFor } from '@testing-library/react';
import { SWRConfig } from 'swr';
import { describe, expect, it, vi } from 'vitest';
import { SSRContext } from '../../../contexts/ssr-context';
import type { Product } from '../../../lib/api';
import { deferred } from '../../../test/deferred';
import FeaturedProducts from './FeaturedProducts';

const fakes = vi.hoisted(() => ({ featured: vi.fn() }));
vi.mock('../../../lib/api', () => ({ api: { products: { featured: fakes.featured } } }));
vi.mock('../../../hooks/useLocationParams', () => ({
  useLocationParams: () => ({
    params: { region_id: 7, directory_external_id: 'destination' },
    ready: true,
  }),
}));
vi.mock('../../../components/ui/ProductCardConnected', () => ({
  default: ({ product }: { product: Product }) => (
    <article>
      {product.name}: {product.price}
    </article>
  ),
}));

const products = (count: number, version: string): Product[] =>
  Array.from(
    { length: count },
    (_, id) => ({ id: id + 1, name: version, price: version === 'SSR' ? 100 : 200 }) as Product,
  );

describe('FeaturedProducts reservation during destination refresh', () => {
  it.each([0, 1, 3, 5, 8, 12])(
    'reserves the known count (%i), not previous prices',
    async (count) => {
      const response = deferred<{ data: Product[] }>();
      fakes.featured.mockReset().mockReturnValue(response.promise);
      const { container } = render(
        <SWRConfig value={{ provider: () => new Map() }}>
          <SSRContext.Provider
            value={{ data: { home: { featuredProducts: products(count, 'SSR') } } }}
          >
            <FeaturedProducts />
          </SSRContext.Provider>
        </SWRConfig>,
      );
      const section = container.querySelector('section');
      expect(section).toHaveAttribute('aria-busy', 'true');
      const cardCount = Math.min(count, 8);
      expect(section?.querySelectorAll('.grid > [aria-hidden]')).toHaveLength(cardCount);
      expect(screen.queryByText('SSR: 100')).not.toBeInTheDocument();
      expect(fakes.featured).toHaveBeenCalledWith({
        region_id: 7,
        directory_external_id: 'destination',
      });
      await act(async () => response.resolve({ data: products(count, 'Пересчитан') }));
      await waitFor(() => expect(section).not.toHaveAttribute('aria-busy'));
      expect(screen.queryAllByText('Пересчитан: 200')).toHaveLength(cardCount);
      expect(section?.querySelectorAll('.grid > [aria-hidden]')).toHaveLength(0);
    },
  );
});
