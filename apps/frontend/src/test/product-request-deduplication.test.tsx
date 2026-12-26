import { PRODUCT_CORE_PARAMS } from '../lib/product-list-search';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter, Link, Route, Routes, useParams } from 'react-router-dom';
import { SWRConfig } from 'swr';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import ProductCardConnected from '../components/ui/ProductCardConnected';
import { SSRProvider } from '../contexts/SSRContext';
import { useProductPage } from '../pages/product/hooks/useProductPage';
import type { Product, ProductPagePayload } from '../lib/api';
import type { SSRContext } from '../types/ssr';
import { deferred } from './deferred';

const get = vi.hoisted(() => vi.fn());
vi.mock('../lib/api', () => ({ api: { products: { get } } }));
vi.mock('../hooks/useAuth', () => ({
  useAuth: () => ({ user: null, isLoading: false, sessionRevision: 0 }),
}));
vi.mock('../hooks/useCartActions', () => ({
  useCartActions: () => ({ cart: null }),
}));
vi.mock('../hooks/useWishlistAndCompare', () => ({
  useWishlistAndCompare: () => ({ wishlistProductIds: [], compareProductIds: [] }),
  productIdForCompare: (product: Product) => product.id,
  productIdForWishlist: (product: Product) => product.id,
}));

const context = { params: {} as Record<string, unknown>, ready: true };
vi.mock('../hooks/useLocationParams', () => ({ useLocationParams: () => context }));
const chair = { id: 19, slug: 'chair', name: 'Chair fixture', price: 120, nearest_stock: 9 } as Product;
const desk = { ...chair, id: 20, slug: 'desk', name: 'Desk fixture' };
const reply = (price = 120, nearest_stock = 9): ProductPagePayload => ({
  product: { ...chair, price, nearest_stock, images: [], description: null, specifications: null, stocks: [] },
});

function Details({ name = 'main' }: { name?: string }) {
  const { slug } = useParams();
  const { status, product, retry } = useProductPage(slug ?? chair.slug);
  return <section aria-label={name}>
    <output>{product ? `${product.price} / ${product.nearest_stock}` : status}</output>
    <button onClick={() => void retry().catch(() => {})}>Retry</button>
  </section>;
}

function mount({ path = '/catalog', snapshot = {}, consumers = 1 }: {
  path?: string; snapshot?: SSRContext; consumers?: number;
} = {}) {
  render(<MemoryRouter initialEntries={[path]}>
    <SWRConfig value={{ provider: () => new Map() }}>
      <SSRProvider data={{ authChecked: true, ...snapshot }}>
        <nav><Link to="/catalog">Catalog</Link></nav>
        <Routes>
          <Route path="/catalog" element={<>
            <ProductCardConnected product={chair} />
            <ProductCardConnected product={desk} />
            <ProductCardConnected product={chair} />
          </>} />
          <Route path="/product/:slug" element={<>
            <Details />
            {consumers > 1 && <Details name="second" />}
          </>} />
        </Routes>
      </SSRProvider>
    </SWRConfig>
  </MemoryRouter>);
}

function chairLink() {
  return screen.getAllByRole('link', { name: chair.name })[0];
}
function hover(link: HTMLElement) {
  fireEvent.mouseEnter(link);
  fireEvent.mouseLeave(link);
}
function metric(label: string, value: unknown) {
  if (process.env.A02_MEASURE) console.log('A02', label, JSON.stringify(value));
}

beforeEach(() => {
  get.mockReset().mockResolvedValue(reply());
  context.params = {};
  context.ready = true;
});
afterEach(() => vi.restoreAllMocks());

describe('A02 product requests through shared cards and SWR', () => {
  it('does not request the same card on repeated hover or across duplicate cards', async () => {
    mount();
    for (const link of screen.getAllByRole('link', { name: chair.name })) {
      for (let i = 0; i < 3; i++) hover(link);
    }
    await act(async () => {});
    metric('repeated hover', get.mock.calls);
    expect(get).not.toHaveBeenCalled();
  });

  it('does not load product details in a cursor sweep', async () => {
    mount();
    hover(chairLink());
    hover(screen.getByRole('link', { name: desk.name }));
    hover(screen.getAllByRole('link', { name: chair.name })[1]);
    await act(async () => {});
    metric('cursor sweep', get.mock.calls);
    expect(get).not.toHaveBeenCalled();
  });

  it('has one cold request when hover and pointer-down immediately precede navigation', async () => {
    const slow = deferred<ProductPagePayload>();
    get.mockReturnValue(slow.promise);
    mount();
    hover(chairLink());
    fireEvent.pointerDown(chairLink(), { pointerType: 'mouse' });
    fireEvent.click(chairLink());
    metric('hover/pointer/open pending', get.mock.calls);
    try {
      expect(get).toHaveBeenCalledExactlyOnceWith('chair', PRODUCT_CORE_PARAMS);
    } finally {
      await act(async () => slow.resolve(reply()));
    }
    expect(await screen.findByText('120 / 9')).toBeInTheDocument();
  });

  it('has one request on touch navigation and none on touch-down', async () => {
    mount();
    fireEvent.pointerDown(chairLink(), { pointerType: 'touch' });
    metric('touch-down', get.mock.calls);
    expect(get).not.toHaveBeenCalled();
    fireEvent.click(chairLink());
    expect(await screen.findByText('120 / 9')).toBeInTheDocument();
    expect(get).toHaveBeenCalledExactlyOnceWith('chair', PRODUCT_CORE_PARAMS);
  });

  it('requests once without preloading, then reuses the warm cache on return', async () => {
    get.mockImplementation(() => new Promise(resolve => setTimeout(() => resolve(reply()), 80)));
    mount();
    const cold = performance.now();
    fireEvent.click(chairLink());
    expect(await screen.findByText('120 / 9')).toBeInTheDocument();
    const coldMs = performance.now() - cold;
    expect(get).toHaveBeenCalledExactlyOnceWith('chair', PRODUCT_CORE_PARAMS);
    fireEvent.click(screen.getByRole('link', { name: 'Catalog' }));
    const warm = performance.now();
    fireEvent.click(chairLink());
    expect(await screen.findByText('120 / 9')).toBeInTheDocument();
    metric('cold/warm', { coldMs, warmMs: performance.now() - warm, totalRequests: get.mock.calls.length });
    expect(get).toHaveBeenCalledTimes(1);
  });

  it('shows the direct SSR snapshot without a fresh request', async () => {
    mount({ path: '/product/chair', snapshot: { product: reply(115, 7) } });
    expect(screen.getByText('115 / 7')).toBeInTheDocument();
    await act(async () => {});
    metric('initial SSR client', get.mock.calls);
    expect(get).not.toHaveBeenCalled();
  });

  it('shares one in-flight response between two mounted consumers', async () => {
    const slow = deferred<ProductPagePayload>();
    get.mockReturnValue(slow.promise);
    mount({ path: '/product/chair', consumers: 2 });
    expect(get).toHaveBeenCalledExactlyOnceWith('chair', PRODUCT_CORE_PARAMS);
    await act(async () => slow.resolve(reply()));
    expect(screen.getAllByText('120 / 9')).toHaveLength(2);
  });

  it('does not cancel the other consumer when one unmounts', async () => {
    const slow = deferred<ProductPagePayload>();
    get.mockReturnValue(slow.promise);
    const tree = (visible: boolean) => <MemoryRouter>
      <SWRConfig value={{ provider: () => new Map() }}>
        {visible && <Details key="first" />}
        <Details key="second" name="second" />
      </SWRConfig>
    </MemoryRouter>;
    const { rerender } = render(tree(true));
    expect(get).toHaveBeenCalledExactlyOnceWith('chair', PRODUCT_CORE_PARAMS);
    rerender(tree(false));
    await act(async () => slow.resolve(reply()));
    expect(within(screen.getByRole('region', { name: 'second' })).getByText('120 / 9')).toBeInTheDocument();
    expect(get).toHaveBeenCalledTimes(1);
  });

  it('allows retry after a shared error', async () => {
    get.mockRejectedValueOnce({ status: 500 }).mockResolvedValueOnce(reply());
    mount({ path: '/product/chair', consumers: 2 });
    await waitFor(() => expect(screen.getAllByText('error')).toHaveLength(2));
    expect(get).toHaveBeenCalledTimes(1);
    fireEvent.click(within(screen.getByRole('region', { name: 'main' })).getByRole('button', { name: 'Retry' }));
    await waitFor(() => expect(screen.getAllByText('120 / 9')).toHaveLength(2));
    expect(get).toHaveBeenCalledTimes(2);
  });

  it('uses distinct location keys and ignores a stale in-flight response', async () => {
    const old = deferred<ProductPagePayload>();
    const fresh = deferred<ProductPagePayload>();
    get.mockReturnValueOnce(old.promise).mockReturnValueOnce(fresh.promise);
    const tree = (place: string) => <MemoryRouter initialEntries={['/product/chair']}>
      <SWRConfig value={{ provider: () => new Map() }}>
        <LocationDetails place={place} />
      </SWRConfig>
    </MemoryRouter>;
    const { rerender } = render(tree('lipetsk'));
    rerender(tree('voronezh'));
    expect(get.mock.calls).toEqual([
      ['chair', { ...PRODUCT_CORE_PARAMS, region_id: 7, directory_external_id: 'lipetsk' }],
      ['chair', { ...PRODUCT_CORE_PARAMS, region_id: 7, directory_external_id: 'voronezh' }],
    ]);
    await act(async () => fresh.resolve(reply(145, 3)));
    await act(async () => old.resolve(reply(111, 8)));
    expect(screen.getByText('145 / 3')).toBeInTheDocument();
    expect(screen.queryByText('111 / 8')).not.toBeInTheDocument();
  });

  it('revalidates a client cache entry on return once the existing deduplication interval ends', async () => {
    vi.useFakeTimers();
    try {
      get.mockResolvedValueOnce(reply()).mockResolvedValueOnce(reply(130, 6));
      mount();
      await act(async () => fireEvent.click(chairLink()));
      expect(screen.getByText('120 / 9')).toBeInTheDocument();
      fireEvent.click(screen.getByRole('link', { name: 'Catalog' }));
      await act(async () => vi.advanceTimersByTimeAsync(60_001));
      await act(async () => fireEvent.click(chairLink()));
      await act(async () => vi.advanceTimersByTimeAsync(32));
      expect(screen.getByText('130 / 6')).toBeInTheDocument();
      expect(get).toHaveBeenCalledTimes(2);
    } finally {
      vi.useRealTimers();
    }
  });

  it('revalidates the SSR snapshot after it ages instead of carrying initial stock forever', async () => {
    const clock = vi.spyOn(Date, 'now');
    const initial = Date.now();
    // The provider records Date.now() during mount; freeze its exact receipt time.
    clock.mockReturnValue(initial);
    mount({ path: '/product/chair', snapshot: { product: reply(115, 7) } });
    expect(screen.getByText('115 / 7')).toBeInTheDocument();
    expect(get).not.toHaveBeenCalled();
    fireEvent.click(screen.getByRole('link', { name: 'Catalog' }));
    clock.mockReturnValue(initial + 60_001);
    fireEvent.click(chairLink());
    expect(await screen.findByText('120 / 9')).toBeInTheDocument();
    expect(get).toHaveBeenCalledExactlyOnceWith('chair', PRODUCT_CORE_PARAMS);
  });
});

function LocationDetails({ place }: { place: string }) {
  context.params = { region_id: 7, directory_external_id: place };
  return <Details key={place} />;
}
