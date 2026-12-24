import { PRODUCT_CORE_PARAMS } from '../lib/product-list-search';
import { act, fireEvent, waitFor, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { hydrateRoot } from 'react-dom/client';
import { renderToString } from 'react-dom/server';
import { Link, MemoryRouter, Route, Routes, useNavigate } from 'react-router-dom';
import { SWRConfig, useSWRConfig } from 'swr';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import Footer from '../components/layout/Footer/Footer';
import { AuthProvider } from '../contexts/AuthContext';
import { RegionProvider } from '../contexts/RegionContext';
import { useAuth } from '../hooks/useAuth';
import { useRegion } from '../hooks/useRegion';
import { SSRContext } from '../contexts/ssr-context';
import { useCategoryTree } from '../hooks/useCategoryTree';
import { useRoomTree } from '../hooks/useRoomTree';
import Catalog from '../pages/catalog/page';
import CatalogCategory from '../pages/catalog-category/page';
import { useProductPage } from '../pages/product/hooks/useProductPage';
import Search from '../pages/search/page';
import { deferred } from './deferred';
import { SESSION_CHANGE_KEY } from '../lib/session-queue';
import { parseCatalogQuery, toApiParams } from '../lib/catalog-query';
import type { Category, Product, ProductListResponse, User } from '../lib/api';
import FeaturedProducts from '../pages/home/components/FeaturedProducts';
import { useHomeSliders } from '../pages/home/lib/home-sliders';
import Home from '../pages/home/page';
import type { SSRContext as SSRData } from '../types/ssr';
import { ssrToSwrFallback } from '../utils/ssr-to-swr';

const fakes = vi.hoisted(() => ({
  api: {
    categories: { list: vi.fn(), menuTree: vi.fn(), get: vi.fn() },
    rooms: { menuTree: vi.fn() },
    contact: { get: vi.fn() },
    sliders: { home: vi.fn() },
    products: { featured: vi.fn(), get: vi.fn(), search: vi.fn(), list: vi.fn(), filters: vi.fn() },
    auth: { login: vi.fn(), logout: vi.fn(), me: vi.fn() },
  },
}));
vi.mock('../lib/api', () => ({ api: fakes.api }));
vi.mock('../hooks/usePrefetchCategory', () => ({ usePrefetchCategory: () => () => {} }));
vi.mock('../pages/home/components/PromoBoard', () => ({ PromoBoardConnected: () => null }));
vi.mock('../pages/home/components/PromoBanner', () => ({ PromoBannerConnected: () => null }));
vi.mock('../pages/home/components/CategoryCarousel', () => ({ CategoryCarouselConnected: () => null }));

// The live search/catalog hooks run unchanged; only the visual grid is simplified.
vi.mock('../components/catalog/ProductGrid', () => ({
  default: ({ products }: { products: Product[] }) => <ul>{products.map((item) =>
    <li key={item.id}>{item.name}: {item.price} / {item.nearest_stock}</li>)}</ul>,
}));

function MenuAndSliders() {
  const { categories } = useCategoryTree();
  const { rooms } = useRoomTree();
  const { sliders } = useHomeSliders();
  return <p>{categories.length + rooms.length + (sliders?.top?.main?.length ?? 0)}</p>;
}

async function hydrate(
  data: SSRData,
  children: ReactNode,
  onHydrated: (target: HTMLElement) => void | Promise<void>,
  path = '/',
) {
  const tree = (
    <MemoryRouter initialEntries={[path]}>
      <SWRConfig value={{ provider: () => new Map(), fallback: ssrToSwrFallback(data), dedupingInterval: 0 }}>
        <SSRContext.Provider value={{ data }}>
          <AuthProvider initialUser={data.user} authChecked={data.authChecked ?? true}>
            <RegionProvider initialRegion={data.region}>{children}</RegionProvider>
          </AuthProvider>
        </SSRContext.Provider>
      </SWRConfig>
    </MemoryRouter>
  );
  const target = document.createElement('div');
  document.body.appendChild(target);
  target.innerHTML = renderToString(tree);
  const errors: unknown[] = [];
  const root = hydrateRoot(target, tree, { onRecoverableError: (error) => errors.push(error) });
  try {
    await act(async () => {});
    await onHydrated(target);
    expect(errors).toEqual([]);
  } finally {
    await act(async () => root.unmount());
    target.remove();
  }
}

const contact = {
  contact: {
    company_name: 'Market', home_meta_title: 'Market', address: null,
    phones: [], emails: [], social_networks: [], working_hours: [], map_embed: null,
  },
};
const sliders = { top: { main: [], right_top: null, right_bottom: null }, bottom: [] };

beforeEach(() => {
  vi.clearAllMocks();
  fakes.api.products.get.mockReset();
  fakes.api.auth.me.mockReset();
  fakes.api.auth.login.mockReset();
  fakes.api.auth.logout.mockReset();
  window.localStorage.clear();
  vi.stubGlobal('matchMedia', vi.fn(() => ({
    matches: false, addEventListener: vi.fn(), removeEventListener: vi.fn(),
  })));
  fakes.api.products.filters.mockResolvedValue({
    filters: { price: { min: 0, max: 9000 }, colors: [], sizes: [], attributes: [] },
  });
  fakes.api.categories.list.mockResolvedValue({ data: [] });
  fakes.api.categories.menuTree.mockResolvedValue({ tree: [] });
  fakes.api.rooms.menuTree.mockResolvedValue({ tree: [] });
  fakes.api.contact.get.mockResolvedValue(contact);
  fakes.api.sliders.home.mockResolvedValue({ data: sliders });
  fakes.api.products.featured.mockResolvedValue({ data: [] });
});

afterEach(() => vi.unstubAllGlobals());

describe('SSR snapshots are reused during hydration', () => {
  it('does not refetch home contacts, sliders, menus or an empty featured list', async () => {
    await hydrate(
      { categoryTree: [], roomTree: [], home: { contact, sliders, featuredProducts: [] } },
      <><Home /><Footer /><MenuAndSliders /></>,
      () => {
        expect(fakes.api.contact.get).not.toHaveBeenCalled();
        expect(fakes.api.sliders.home).not.toHaveBeenCalled();
        expect(fakes.api.categories.menuTree).not.toHaveBeenCalled();
        expect(fakes.api.rooms.menuTree).not.toHaveBeenCalled();
        expect(fakes.api.products.featured).not.toHaveBeenCalled();
      },
    );
  });

  it('reserves one featured section when SSR has no product response and the client is waiting', async () => {
    const pending = deferred<ProductListResponse>();
    fakes.api.products.featured.mockReturnValueOnce(pending.promise);
    await hydrate({ home: { contact, sliders } }, <FeaturedProducts />, (target) => {
      const section = target.querySelector('section[aria-busy="true"]');
      expect(section).not.toBeNull();
      expect(within(target).getAllByRole('heading', { name: 'Хит продаж' })).toHaveLength(1);
      expect(section?.querySelectorAll('.grid > [aria-hidden]')).toHaveLength(8);
    });
  });

  it('does not refetch a successful empty catalog snapshot', async () => {
    await hydrate({ home: { categories: [] } }, <Catalog />, () => {
      expect(fakes.api.categories.list).not.toHaveBeenCalled();
    });
  });

  it('fetches a missing server snapshot, and home and footer still share the contacts request', async () => {
    await hydrate({}, <><Home /><Footer /><MenuAndSliders /></>, async () => {
      await waitFor(() => expect(fakes.api.contact.get).toHaveBeenCalledTimes(1));
      expect(fakes.api.sliders.home).toHaveBeenCalledTimes(1);
      expect(fakes.api.categories.menuTree).toHaveBeenCalledTimes(1);
      expect(fakes.api.rooms.menuTree).toHaveBeenCalledTimes(1);
      expect(fakes.api.products.featured).toHaveBeenCalledTimes(1);
    });
  });

  it('refetches when the saved location differs from the SSR request', async () => {
    saveLocation();
    await hydrate(
      { home: { featuredProducts: [] } },
      <FeaturedProducts />,
      async () => {
        await waitFor(() => expect(fakes.api.products.featured).toHaveBeenCalledTimes(1));
        expect(fakes.api.products.featured).toHaveBeenCalledWith({ region_id: 7, directory_external_id: 'fixture-directory' });
      },
    );
  });
});

const region = { id: 7, name: 'Fixture region', type: 'region' };
const destination = {
  externalId: 'fixture-directory', name: 'Fixture city', label: 'Fixture city', source: 'test',
};
function saveLocation() {
  localStorage.setItem('customer_locality', JSON.stringify({ locality: destination, shippingLocation: region }));
}

const category: Category = {
  id: 4, slug: 'chairs', name: 'Chairs', description: null, image: null, image_thumb: null,
  image_hd: null, image_fullhd: null, icon: null, seo: null, products_count: 1,
  parent_id: null, full_path: null, children: [],
};
const categoryState = {
  category,
  productsParams: toApiParams(parseCatalogQuery(''), { scope: 'category', slug: 'chairs' }),
  products: listing('SSR chair', 120, 9),
};
function product(name: string, price: number, stock: number) {
  return { id: 19, slug: 'chair', name, price, nearest_stock: stock } as Product;
}
function listing(name: string, price: number, stock: number): ProductListResponse {
  return { data: [product(name, price, stock)], meta: { current_page: 1, last_page: 1, total: 1 } };
}
function CategoryPage() {
  return <Routes><Route path="/catalog/:category" element={<CatalogCategory />} /></Routes>;
}
function ProductProbe() {
  const { product: item } = useProductPage('chair');
  const { selectLocality } = useRegion();
  const { logout, login } = useAuth();
  return <>
    <output data-testid="product">{item ? `${item.price} / ${item.nearest_stock}` : 'pending'}</output>
    <button onClick={() => selectLocality(destination, region)}>Change location</button>
    <button onClick={() => void logout()}>Sign out</button>
    <button onClick={() => void login('buyer-b@example.invalid', 'fixture-password')}>Sign in as B</button>
  </>;
}

describe('A01 storefront hydration', () => {
  it('reuses the search page for the same query, sort and pagination', async () => {
    const products = { ...listing('SSR result', 120, 9), meta: { current_page: 2, last_page: 3, total: 50 } };
    await hydrate({ authChecked: true, search: { query: 'chair', products, sort: 'cheap' } }, <Search />, (target) => {
      expect(within(target).getByText('SSR result: 120 / 9')).toBeInTheDocument();
      expect(fakes.api.products.search).not.toHaveBeenCalled();
    }, '/search?q=chair&page=2&sort=cheap');
  });

  it('reuses the product snapshot without re-fetching its price or stock', async () => {
    await hydrate({ authChecked: true, product: { product: product('Chair', 120, 9) } }, <ProductProbe />, (target) => {
      expect(within(target).getByTestId('product')).toHaveTextContent('120 / 9');
      expect(fakes.api.products.get).not.toHaveBeenCalled();
    }, '/product/chair');
  });

  it('reuses category metadata and cards, loading facets only once', async () => {
    await hydrate({ authChecked: true, category: categoryState }, <CategoryPage />, async (target) => {
      await waitFor(() => expect(fakes.api.products.filters).toHaveBeenCalledTimes(1));
      expect(within(target).getByText('SSR chair: 120 / 9')).toBeInTheDocument();
      expect(fakes.api.categories.get).not.toHaveBeenCalled();
      expect(fakes.api.products.list).not.toHaveBeenCalled();
    }, '/catalog/chairs');
  });

  it('keeps already rendered cards available while late facets are announced outside the layout', async () => {
    const pending = deferred<{ filters: { colors: []; sizes: []; attributes: [] } }>();
    fakes.api.products.filters.mockReturnValueOnce(pending.promise);
    await hydrate({ authChecked: true, category: categoryState }, <CategoryPage />, async (target) => {
      const view = within(target);
      const status = await view.findByText('Загружаем параметры фильтрации…');
      const card = view.getByText('SSR chair: 120 / 9');
      expect(status).toHaveClass('sr-only');
      expect(status).toHaveAttribute('role', 'status');
      await act(async () => pending.resolve({ filters: { colors: [], sizes: [], attributes: [] } }));
      // Keep the live region mounted; clear just the announcement after the response.
      expect(status).toBeEmptyDOMElement();
      expect(view.getByText('SSR chair: 120 / 9')).toBe(card);
      expect(fakes.api.products.list).not.toHaveBeenCalled();
    }, '/catalog/chairs');
  });

  it('loads exactly one listing and one separate facet request for the restored delivery point', async () => {
    saveLocation();
    fakes.api.products.list.mockResolvedValueOnce(listing('Regional chair', 145, 2));
    await hydrate({ authChecked: true, category: categoryState }, <CategoryPage />, async (target) => {
      await within(target).findByText('Regional chair: 145 / 2');
      expect(within(target).queryByText('SSR chair: 120 / 9')).not.toBeInTheDocument();
      const location = { region_id: 7, directory_external_id: 'fixture-directory' };
      expect(fakes.api.products.list).toHaveBeenCalledExactlyOnceWith(
        expect.objectContaining({ ...location, category_slug: 'chairs', include_filters: false }),
        expect.any(AbortSignal), null,
      );
      expect(fakes.api.products.filters).toHaveBeenCalledExactlyOnceWith(
        expect.objectContaining(location), expect.any(AbortSignal), null,
      );
      expect(fakes.api.categories.get).not.toHaveBeenCalled();
    }, '/catalog/chairs');
  });

  it('updates a mounted product for the new delivery point without refetching the old point', async () => {
    fakes.api.products.get.mockResolvedValueOnce({ product: product('Chair', 145, 2) });
    await hydrate({ authChecked: true, product: { product: product('Chair', 120, 9) } }, <ProductProbe />, async (target) => {
      const page = within(target);
      expect(page.getByTestId('product')).toHaveTextContent('120 / 9');
      fireEvent.click(page.getByRole('button', { name: 'Change location' }));
      await waitFor(() => expect(page.getByTestId('product')).toHaveTextContent('145 / 2'));
      expect(fakes.api.products.get).toHaveBeenCalledExactlyOnceWith('chair', {
        ...PRODUCT_CORE_PARAMS, region_id: 7, directory_external_id: 'fixture-directory',
      });
    }, '/product/chair');
  });

  it('waits for the new buyer before requesting a private price after a cross-tab session change', async () => {
    const session = deferred<{ user: { id: number } }>();
    fakes.api.auth.me.mockReturnValueOnce(session.promise);
    fakes.api.products.get.mockResolvedValueOnce({ product: product('Chair', 91, 2) });
    await hydrate({
      product: { product: product('Chair', 42, 9) },
      user: { id: 1 } as User, authChecked: true, privateOfferContext: '42',
    }, <ProductProbe />, async (target) => {
      const price = within(target).getByTestId('product');
      expect(price).toHaveTextContent('42 / 9');
      await act(async () => window.dispatchEvent(new StorageEvent('storage', {
        key: SESSION_CHANGE_KEY,
        newValue: JSON.stringify({ scopes: ['auth'], nonce: 'fixture-new-buyer' }),
      })));
      await waitFor(() => expect(fakes.api.auth.me).toHaveBeenCalledTimes(1));
      expect(price).toHaveTextContent('pending');
      expect(fakes.api.products.get).not.toHaveBeenCalled();
      await act(async () => session.resolve({ user: { id: 2 } }));
      await waitFor(() => expect(price).toHaveTextContent('91 / 2'));
      expect(fakes.api.products.get).toHaveBeenCalledTimes(1);
    }, '/product/chair?offer=42');
  });

  it('never displays buyer A’s offer after logout or login as buyer B, even while requests are pending', async () => {
    let guestReply!: (payload: { product: Product }) => void;
    let buyerReply!: (payload: { product: Product }) => void;
    fakes.api.auth.logout.mockResolvedValueOnce(undefined);
    fakes.api.auth.login.mockResolvedValueOnce({ user: { id: 2 } });
    fakes.api.products.get.mockImplementationOnce(() =>
      new Promise((resolve: typeof guestReply) => { guestReply = resolve; }),
    ).mockImplementationOnce(() =>
      new Promise((resolve: typeof buyerReply) => { buyerReply = resolve; }),
    );
    await hydrate({
      product: { product: product('Chair', 42, 9) },
      user: { id: 1 } as User, authChecked: true, privateOfferContext: '42',
    }, <ProductProbe />, async (target) => {
      const page = within(target);
      const price = page.getByTestId('product');
      expect(price).toHaveTextContent('42 / 9');
      expect(fakes.api.products.get).not.toHaveBeenCalled();
      fireEvent.click(page.getByRole('button', { name: 'Sign out' }));
      await waitFor(() => expect(fakes.api.products.get).toHaveBeenCalledTimes(1));
      expect(price).toHaveTextContent('pending');
      fireEvent.click(page.getByRole('button', { name: 'Sign in as B' }));
      await waitFor(() => expect(fakes.api.products.get).toHaveBeenCalledTimes(2));
      expect(price).toHaveTextContent('pending');
      await act(async () => buyerReply({ product: product('Chair', 91, 2) }));
      expect(price).toHaveTextContent('91 / 2');
      await act(async () => guestReply({ product: product('Chair', 120, 9) }));
      expect(price).toHaveTextContent('91 / 2');
    }, '/product/chair?offer=42');
  });
});

const privateProductPath = '/product/chair?offer=42';

function PrivateOfferNavigation({ productPath = privateProductPath }: { productPath?: string } = {}) {
  const { user, isLoading, login, logout } = useAuth();
  return <>
    <nav>
      <Link to="/catalog">Open catalog</Link>
      <Link to={productPath}>Open private offer</Link>
    </nav>
    <output data-testid="buyer">{isLoading ? 'checking' : user?.id ?? 'guest'}</output>
    <Routes>
      <Route path="/product/:slug" element={<ProductProbe />} />
      <Route path="/catalog" element={<main>
        <h1>Catalog fixture</h1>
        <button onClick={() => void logout()}>Catalog sign out</button>
        <button onClick={() => void login('buyer-a@example.invalid', 'fixture-password')}>Catalog sign in as A</button>
        <button onClick={() => void login('buyer-b@example.invalid', 'fixture-password')}>Catalog sign in as B</button>
      </main>} />
    </Routes>
  </>;
}

type PageQueries = ReturnType<typeof within>;
function openCatalog(page: PageQueries) {
  fireEvent.click(page.getByRole('link', { name: 'Open catalog' }));
  expect(page.getByRole('heading', { name: 'Catalog fixture' })).toBeInTheDocument();
  expect(page.queryByTestId('product')).not.toBeInTheDocument();
}
function openOffer(page: PageQueries) {
  fireEvent.click(page.getByRole('link', { name: 'Open private offer' }));
  return page.getByTestId('product');
}
function signInFromCatalog(page: PageQueries, buyer: 'A' | 'B') {
  fireEvent.click(page.getByRole('button', { name: `Catalog sign in as ${buyer}` }));
  return waitFor(() => expect(page.getByTestId('buyer')).toHaveTextContent(buyer === 'A' ? /^1$/ : /^2$/));
}
function signOutFromCatalog(page: PageQueries) {
  fireEvent.click(page.getByRole('button', { name: 'Catalog sign out' }));
  return waitFor(() => expect(page.getByTestId('buyer')).toHaveTextContent('guest'));
}
function holdFirstOfferRequest() {
  const reply = deferred<{ product: Product }>();
  fakes.api.products.get.mockReturnValueOnce(reply.promise);
  return reply;
}
function hydratePrivateNavigation(run: (page: PageQueries) => Promise<void>) {
  return hydrate({
    product: { product: product('Chair', 42, 9) },
    user: { id: 1 } as User, authChecked: true, privateOfferContext: '42',
  }, <PrivateOfferNavigation />, async (target) => {
    const page = within(target);
    expect(page.getByTestId('product')).toHaveTextContent('42 / 9');
    expect(fakes.api.products.get).not.toHaveBeenCalled();
    await run(page);
  }, privateProductPath);
}

describe('A01 offer session survives route unmount', () => {
  it('does not reuse SSR after product → catalog → logout → login → product', async () => {
    fakes.api.auth.logout.mockResolvedValueOnce(undefined);
    fakes.api.auth.login.mockResolvedValueOnce({ user: { id: 1 } });
    const reply = holdFirstOfferRequest();

    await hydratePrivateNavigation(async (page) => {
      openCatalog(page);
      await signOutFromCatalog(page);
      await signInFromCatalog(page, 'A');
      expect(fakes.api.products.get).not.toHaveBeenCalled();
      const price = openOffer(page);
      expect(price).toHaveTextContent('pending');
      await waitFor(() => expect(fakes.api.products.get).toHaveBeenCalledTimes(1));
      await act(async () => reply.resolve({ product: product('Chair', 49, 8) }));
      await waitFor(() => expect(price).toHaveTextContent('49 / 8'));
    });
  });

  it('isolates buyer B on product → catalog → change buyer → product', async () => {
    fakes.api.auth.login.mockResolvedValueOnce({ user: { id: 2 } });
    const reply = holdFirstOfferRequest();

    await hydratePrivateNavigation(async (page) => {
      openCatalog(page);
      await signInFromCatalog(page, 'B');
      expect(fakes.api.products.get).not.toHaveBeenCalled();
      const price = openOffer(page);
      expect(price).toHaveTextContent('pending');
      await waitFor(() => expect(fakes.api.products.get).toHaveBeenCalledTimes(1));
      await act(async () => reply.resolve({ product: product('Chair', 91, 2) }));
      await waitFor(() => expect(price).toHaveTextContent('91 / 2'));
    });
  });

  it('invalidates the offer when another tab changes the session while the product is unmounted', async () => {
    const session = deferred<{ user: { id: number } }>();
    fakes.api.auth.me.mockReturnValueOnce(session.promise);
    const reply = holdFirstOfferRequest();

    await hydratePrivateNavigation(async (page) => {
      openCatalog(page);
      await act(async () => window.dispatchEvent(new StorageEvent('storage', {
        key: SESSION_CHANGE_KEY,
        newValue: JSON.stringify({ scopes: ['auth'], nonce: 'fixture-new-session-on-catalog' }),
      })));
      await waitFor(() => expect(fakes.api.auth.me).toHaveBeenCalledTimes(1));
      expect(page.getByTestId('buyer')).toHaveTextContent('checking');
      await act(async () => session.resolve({ user: { id: 1 } }));
      expect(page.getByTestId('buyer')).toHaveTextContent(/^1$/);
      expect(fakes.api.products.get).not.toHaveBeenCalled();
      const price = openOffer(page);
      expect(price).toHaveTextContent('pending');
      await waitFor(() => expect(fakes.api.products.get).toHaveBeenCalledTimes(1));
      await act(async () => reply.resolve({ product: product('Chair', 67, 6) }));
      await waitFor(() => expect(price).toHaveTextContent('67 / 6'));
    });
  });

  it('does not reuse the SWR entry of the same buyer from the prior login', async () => {
    fakes.api.auth.logout.mockResolvedValueOnce(undefined);
    fakes.api.auth.login.mockResolvedValueOnce({ user: { id: 2 } }).mockResolvedValueOnce({ user: { id: 2 } });
    fakes.api.products.get.mockResolvedValueOnce({ product: product('Chair', 91, 2) });
    const newPrice = deferred<{ product: Product }>();
    fakes.api.products.get.mockReturnValueOnce(newPrice.promise);

    await hydratePrivateNavigation(async (page) => {
      openCatalog(page);
      await signInFromCatalog(page, 'B');
      const oldPrice = openOffer(page);
      await waitFor(() => expect(oldPrice).toHaveTextContent('91 / 2'));
      expect(fakes.api.products.get).toHaveBeenCalledTimes(1);

      openCatalog(page);
      await signOutFromCatalog(page);
      await signInFromCatalog(page, 'B');
      expect(fakes.api.products.get).toHaveBeenCalledTimes(1);
      const price = openOffer(page);
      expect(price).toHaveTextContent('pending');
      await waitFor(() => expect(fakes.api.products.get).toHaveBeenCalledTimes(2));
      await act(async () => newPrice.resolve({ product: product('Chair', 103, 4) }));
      await waitFor(() => expect(price).toHaveTextContent('103 / 4'));
    });
  });
});

it('keeps the logged-in price of a regular product out of a later guest session', async () => {
  fakes.api.auth.logout.mockResolvedValueOnce(undefined);
  fakes.api.auth.login.mockResolvedValueOnce({ user: { id: 1 } });
  fakes.api.products.get
    .mockResolvedValueOnce({ product: product('Chair', 120, 9) })
    .mockResolvedValueOnce({ product: product('Chair', 103, 4) });
  const path = '/product/chair';
  await hydrate({
    product: { product: product('Chair', 95, 7) },
    user: { id: 1 } as User, authChecked: true,
  }, <PrivateOfferNavigation productPath={path} />, async (target) => {
    const page = within(target);
    expect(page.getByTestId('product')).toHaveTextContent('95 / 7');
    expect(fakes.api.products.get).not.toHaveBeenCalled();
    openCatalog(page);
    await signOutFromCatalog(page);
    const guest = openOffer(page);
    expect(guest).toHaveTextContent('pending');
    await waitFor(() => expect(guest).toHaveTextContent('120 / 9'));
    openCatalog(page);
    await signInFromCatalog(page, 'A');
    const member = openOffer(page);
    expect(member).toHaveTextContent('pending');
    await waitFor(() => expect(member).toHaveTextContent('103 / 4'));
    expect(fakes.api.products.get).toHaveBeenCalledTimes(2);
  }, path);
});

function ListingReturnProbe() {
  const navigate = useNavigate();
  const { mutate } = useSWRConfig();
  return <>
    <button onClick={() => navigate('/product/chair')}>Open item</button>
    <button onClick={() => navigate(-1)}>Back to results</button>
    <button onClick={() => {
      // The application listener handles ordinary SWR; the mounted infinite
      // listing receives this same global event for its aggregate.
      void mutate(() => true);
      window.dispatchEvent(new Event('swr-revalidate'));
    }}>Invalidate storefront data</button>
    <Routes>
      <Route path="/catalog/:category" element={<CatalogCategory />} />
      <Route path="/search" element={<Search />} />
      <Route path="/product/:slug" element={<p>Item page</p>} />
    </Routes>
  </>;
}

describe('A06 listing SSR and client cache precedence', () => {
  it.each([
    ['catalog', null, null], ['catalog', 7, null], ['catalog', 7, '42'],
    ['search', null, null], ['search', 7, null], ['search', 7, '42'],
  ] as const)('hydrates %s, reuses fresh API data, then refreshes expired data (buyer %s, offer %s)',
    async (kind, buyer, offer) => {
      const isSearch = kind === 'search';
      const base = isSearch ? '/search?q=chair' : '/catalog/chairs';
      const path = offer ? base + (isSearch ? '&' : '?') + 'offer=' + offer : base;
      const snapshot = listing('Fixture chair', 120, 9);
      const request = isSearch ? fakes.api.products.search : fakes.api.products.list;
      request.mockResolvedValueOnce(listing('Fixture chair', 94, 4))
        .mockResolvedValueOnce(listing('Fixture chair', 87, 2));
      // Without a cached category context a client-only revisit may need taxonomy,
      // but it must not make an extra commercial request while the result is fresh.
      fakes.api.categories.get.mockResolvedValue({ category });
      let now = Date.now();
      const clock = vi.spyOn(Date, 'now').mockImplementation(() => now);
      try {
        await hydrate({
          authChecked: true,
          ...(buyer ? { user: { id: buyer } as User } : {}),
          privateOfferContext: offer,
          ...(isSearch ? { search: { query: 'chair', products: { ...snapshot, meta: snapshot.meta } } }
            : { category: { ...categoryState, products: snapshot } }),
        }, <ListingReturnProbe />, async (target) => {
          const ui = within(target);
          expect(ui.getByText('Fixture chair: 120 / 9')).toBeInTheDocument();
          expect(request).not.toHaveBeenCalled();
          now += 1_000;
          fireEvent.click(ui.getByRole('button', { name: 'Invalidate storefront data' }));
          await waitFor(() => expect(ui.getByText('Fixture chair: 94 / 4')).toBeInTheDocument());
          fireEvent.click(ui.getByRole('button', { name: 'Open item' }));
          expect(ui.getByText('Item page')).toBeInTheDocument();
          fireEvent.click(ui.getByRole('button', { name: 'Back to results' }));
          expect(ui.getByText('Fixture chair: 94 / 4')).toBeInTheDocument();
          expect(request).toHaveBeenCalledTimes(1);

          fireEvent.click(ui.getByRole('button', { name: 'Open item' }));
          now += 16_000;
          fireEvent.click(ui.getByRole('button', { name: 'Back to results' }));
          expect(ui.queryByText('Fixture chair: 120 / 9')).not.toBeInTheDocument();
          await waitFor(() => expect(ui.getByText('Fixture chair: 87 / 2')).toBeInTheDocument());
          expect(request).toHaveBeenCalledTimes(2);
          expect(request.mock.calls.map((call) => call[2])).toEqual([offer, offer]);
        }, path);
      } finally { clock.mockRestore(); }
    });
});
