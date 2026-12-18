import { act, waitFor } from '@testing-library/react';
import type { ReactNode } from 'react';
import { hydrateRoot } from 'react-dom/client';
import { renderToString } from 'react-dom/server';
import { MemoryRouter } from 'react-router-dom';
import { SWRConfig } from 'swr';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import Footer from '../components/layout/Footer/Footer';
import { SSRContext } from '../contexts/ssr-context';
import { useCategoryTree } from '../hooks/useCategoryTree';
import { useRoomTree } from '../hooks/useRoomTree';
import Catalog from '../pages/catalog/page';
import FeaturedProducts from '../pages/home/components/FeaturedProducts';
import { useHomeSliders } from '../pages/home/lib/home-sliders';
import Home from '../pages/home/page';
import type { SSRContext as SSRData } from '../types/ssr';
import { ssrToSwrFallback } from '../utils/ssr-to-swr';

const fakes = vi.hoisted(() => ({
  api: {
    categories: { list: vi.fn(), menuTree: vi.fn() },
    rooms: { menuTree: vi.fn() },
    contact: { get: vi.fn() },
    sliders: { home: vi.fn() },
    products: { featured: vi.fn() },
  },
  location: { params: {} as { region_id?: number; directory_external_id?: string }, ready: true },
}));
vi.mock('../lib/api', () => ({ api: fakes.api }));
vi.mock('../hooks/useLocationParams', () => ({ useLocationParams: () => fakes.location }));
vi.mock('../hooks/usePrefetchCategory', () => ({ usePrefetchCategory: () => () => {} }));
vi.mock('../pages/home/components/PromoBoard', () => ({ PromoBoardConnected: () => null }));
vi.mock('../pages/home/components/PromoBanner', () => ({ PromoBannerConnected: () => null }));
vi.mock('../pages/home/components/CategoryCarousel', () => ({ CategoryCarouselConnected: () => null }));

function MenuAndSliders() {
  const { categories } = useCategoryTree();
  const { rooms } = useRoomTree();
  const { sliders } = useHomeSliders();
  return <p>{categories.length + rooms.length + (sliders?.top?.main?.length ?? 0)}</p>;
}

async function hydrate(data: SSRData, children: ReactNode, onHydrated: () => void | Promise<void>) {
  const tree = (
    <MemoryRouter>
      <SWRConfig value={{ provider: () => new Map(), fallback: ssrToSwrFallback(data), dedupingInterval: 0 }}>
        <SSRContext.Provider value={{ data }}>{children}</SSRContext.Provider>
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
    await onHydrated();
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
  window.localStorage.clear();
  fakes.location.params = {};
  fakes.api.categories.list.mockResolvedValue({ data: [] });
  fakes.api.categories.menuTree.mockResolvedValue({ tree: [] });
  fakes.api.rooms.menuTree.mockResolvedValue({ tree: [] });
  fakes.api.contact.get.mockResolvedValue(contact);
  fakes.api.sliders.home.mockResolvedValue({ data: sliders });
  fakes.api.products.featured.mockResolvedValue({ data: [] });
});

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
    fakes.location.params = { region_id: 7, directory_external_id: 'fixture-directory' };
    await hydrate(
      { home: { featuredProducts: [] } },
      <FeaturedProducts />,
      async () => {
        await waitFor(() => expect(fakes.api.products.featured).toHaveBeenCalledTimes(1));
        expect(fakes.api.products.featured).toHaveBeenCalledWith(fakes.location.params);
      },
    );
  });
});
