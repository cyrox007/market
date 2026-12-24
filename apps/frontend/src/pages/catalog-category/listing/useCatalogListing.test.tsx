import type { ReactNode } from 'react';
import { act, renderHook, waitFor } from '@testing-library/react';
import { SWRConfig, unstable_serialize } from 'swr';
import { describe, expect, it, vi } from 'vitest';
import type { ProductFiltersResponse, ProductListParams, ProductListResponse } from '../../../lib/api';
import {
  filtersSignature,
  parseCatalogQuery,
  toApiParams,
  type CatalogQuery,
  type CatalogScope,
} from '../../../lib/catalog-query';
import { deferred } from '../../../test/deferred';
import { pageKey, sectionOf } from '../../../lib/catalog-listing/pageKey';
import { readListingRange, writeListingRange } from '../../../lib/catalog-listing/historyRestoration';
import { useCatalogListing, type CatalogListingOptions } from './useCatalogListing';

const wrapper = ({ children }: { children: ReactNode }) => (
  <SWRConfig value={{ provider: () => new Map(), dedupingInterval: 0 }}>{children}</SWRConfig>
);

const scope = { scope: 'category', slug: 'divany', regionId: 7 } as const;

/** Страница ответа как у API: пагинация в meta, товары с id `page*100 + i` */
function pageResponse(page: number, lastPage = 5): ProductListResponse {
  return {
    data: [1, 2].map((i) => ({ id: page * 100 + i, name: `Товар ${page}-${i}` }) as never),
    meta: {
      current_page: page,
      last_page: lastPage,
      per_page: 2,
      total: lastPage * 2,
      filters: { price: { min: 1000, max: 9000 }, colors: [], sizes: [], attributes: [] },
    },
  };
}

function fakeApi() {
  return vi.fn((params: ProductListParams) => Promise.resolve(pageResponse(params.page ?? 1)));
}

function fakeFilters() {
  return vi.fn((_params: ProductListParams, _signal?: AbortSignal): Promise<ProductFiltersResponse> =>
    Promise.resolve({ filters: { price: { min: 1000, max: 9000 }, colors: [], sizes: [], attributes: [] } }),
  );
}

interface ListingProps {
  query: CatalogQuery;
  scope?: CatalogScope;
  paused?: boolean;
}

function renderListing(search: string, options: Partial<CatalogListingOptions> = {}) {
  const fetchPage = options.fetchPage ?? fakeApi();
  const fetchFilters = options.fetchFilters ?? fakeFilters();
  const onQueryChange = vi.fn<(next: CatalogQuery) => void>();
  const hook = renderHook(
    (props: ListingProps) =>
      useCatalogListing({ scope, onQueryChange, fetchPage, fetchFilters, ...options, ...props }),
    { wrapper, initialProps: { query: parseCatalogQuery(search) } as ListingProps },
  );
  const ids = () => hook.result.current.products.map((p) => p.id);
  return { ...hook, fetchPage, fetchFilters, onQueryChange, ids };
}

describe('useCatalogListing', () => {
  it('загружает фасеты отдельно, не ожидая карточки товаров', async () => {
    const slowPage = deferred<ProductListResponse>();
    const fetchPage = vi.fn(() => slowPage.promise);
    const fetchFilters = vi.fn((_params: ProductListParams, _signal?: AbortSignal) =>
      Promise.resolve({ filters: { price: { min: 250, max: 750 }, colors: [], sizes: [], attributes: [] } }),
    );
    const { result } = renderListing('', { fetchPage, fetchFilters });

    await waitFor(() => expect(result.current.filtersMeta?.price).toEqual({ min: 250, max: 750 }));
    expect(result.current.isLoading).toBe(true);
    expect(fetchPage).toHaveBeenCalledTimes(1);
    expect(fetchFilters).toHaveBeenCalledTimes(1);
    expect(fetchFilters.mock.calls[0][0]).not.toHaveProperty('page');
    expect(fetchFilters.mock.calls[0][0]).not.toHaveProperty('sort_by');
    expect(fetchFilters.mock.calls[0][0]).not.toHaveProperty('per_page');
  });

  it('не перезапрашивает фасеты при смене страницы или сортировки', async () => {
    const { fetchFilters, rerender, result } = renderListing('');
    await waitFor(() => expect(result.current.filtersMeta).not.toBeNull());
    expect(fetchFilters).toHaveBeenCalledTimes(1);

    rerender({ query: parseCatalogQuery('?page=2') });
    await waitFor(() => expect(result.current.pages.from).toBe(2));
    rerender({ query: parseCatalogQuery('?page=2&sort=cheap') });
    await waitFor(() => expect(result.current.pages.from).toBe(2));
    expect(fetchFilters).toHaveBeenCalledTimes(1);
  });

  it('отменяет устаревший запрос фасетов при смене фильтров', async () => {
    const first = deferred<ProductFiltersResponse>();
    const signals: AbortSignal[] = [];
    const fetchFilters = vi.fn((params: ProductListParams, signal?: AbortSignal) => {
      signals.push(signal!);
      return params.colors ? Promise.resolve({ filters: { price: { min: 2, max: 3 }, colors: [], sizes: [], attributes: [] } }) : first.promise;
    });
    const { rerender, result } = renderListing('', { fetchFilters });
    await waitFor(() => expect(fetchFilters).toHaveBeenCalledTimes(1));

    rerender({ query: parseCatalogQuery('?colors=grey') });
    await waitFor(() => expect(fetchFilters).toHaveBeenCalledTimes(2));
    expect(signals[0].aborted).toBe(true);
    await act(async () => first.resolve({ filters: { price: { min: 1, max: 9 }, colors: [], sizes: [], attributes: [] } }));
    expect(result.current.filtersMeta?.price).toEqual({ min: 2, max: 3 });
  });


  it.each([500, 503, 504, 'timeout'])('останавливает загрузку при ошибке %s и позволяет повторить запрос', async (status) => {
    const fetchPage = vi.fn<(params: ProductListParams) => Promise<ProductListResponse>>()
      .mockRejectedValueOnce(Object.assign(new Error('API error'), { status }))
      .mockResolvedValue(pageResponse(1));
    const { result, ids } = renderListing('', { fetchPage });
    await waitFor(() => expect(result.current.error).toBeTruthy());
    expect(result.current.isLoading).toBe(false);
    expect(fetchPage).toHaveBeenCalledTimes(1);
    act(() => result.current.retry());
    await waitFor(() => expect(ids()).toEqual([101, 102]));
    expect(result.current.error).toBeUndefined();
  });

  it('сохраняет прежние товары при ошибке фильтра', async () => {
    const fetchPage = vi.fn((params: ProductListParams) =>
      params.colors ? Promise.reject(new Error('API error')) : Promise.resolve(pageResponse(1)),
    );
    const { result, rerender, ids } = renderListing('', { fetchPage });
    await waitFor(() => expect(ids()).toEqual([101, 102]));
    rerender({ query: parseCatalogQuery('?colors=grey') });
    await waitFor(() => expect(result.current.error).toBeTruthy());
    expect(ids()).toEqual([101, 102]);
    expect(result.current.isLoading).toBe(false);
    expect(result.current.isRefreshing).toBe(false);
  });

  it('не оставляет индикатор догрузки при ошибке следующей страницы', async () => {
    const fetchPage = vi.fn((params: ProductListParams) =>
      params.page === 2 ? Promise.reject(new Error('API error')) : Promise.resolve(pageResponse(1)),
    );
    const { result, onQueryChange, rerender, ids } = renderListing('', { fetchPage });
    await waitFor(() => expect(ids()).toEqual([101, 102]));
    act(() => result.current.loadMore());
    rerender({ query: onQueryChange.mock.lastCall![0] });
    await waitFor(() => expect(result.current.error).toBeTruthy());
    expect(result.current.isLoadingMore).toBe(false);
    expect(ids()).toEqual([101, 102]);
  });

  it('не показывает результаты другого населённого пункта при ошибке', async () => {
    const fetchPage = vi.fn((params: ProductListParams) =>
      params.directory_external_id ? Promise.reject(new Error('API error')) : Promise.resolve(pageResponse(1)),
    );
    const { result, rerender, ids } = renderListing('', { fetchPage });
    await waitFor(() => expect(ids()).toEqual([101, 102]));
    rerender({ query: parseCatalogQuery(''), scope: { ...scope, localityId: 'other' } });
    await waitFor(() => expect(result.current.error).toBeTruthy());
    expect(ids()).toEqual([]);
  });

  it('помечает результаты без подтверждённой доступности', async () => {
    const fetchPage = vi.fn(async () => ({ ...pageResponse(1), availability_confirmed: false }));
    const { result } = renderListing('', { fetchPage });
    await waitFor(() => expect(result.current.availabilityUnconfirmed).toBe(true));
  });

  it('загружает страницу из адреса', async () => {
    const { result, fetchPage, ids } = renderListing('');
    await waitFor(() => expect(ids()).toEqual([101, 102]));
    expect(fetchPage).toHaveBeenCalledWith(
      expect.objectContaining({ category_slug: 'divany', page: 1 }),
    );
    expect(result.current).toMatchObject({ total: 10, lastPage: 5, pages: { from: 1, to: 1 } });
    await waitFor(() => expect(result.current.filtersMeta?.price).toEqual({ min: 1000, max: 9000 }));
  });

  it('«Показать ещё» пишет в адрес следующую страницу и дописывает её к списку', async () => {
    const { result, onQueryChange, rerender, ids } = renderListing('');
    await waitFor(() => expect(ids()).toEqual([101, 102]));

    act(() => result.current.loadMore());
    const next = onQueryChange.mock.lastCall![0];
    expect(next.page).toBe(2);

    rerender({ query: next });
    await waitFor(() => expect(ids()).toEqual([101, 102, 201, 202]));
    expect(result.current.pages).toEqual({ from: 1, to: 2 });
  });

  it('номер страницы заменяет список', async () => {
    const { result, onQueryChange, rerender, ids } = renderListing('');
    await waitFor(() => expect(ids()).toEqual([101, 102]));

    act(() => result.current.goToPage(3));
    const next = onQueryChange.mock.lastCall![0];
    expect(next.page).toBe(3);

    rerender({ query: next });
    await waitFor(() => expect(ids()).toEqual([301, 302]));
    expect(result.current.pages).toEqual({ from: 3, to: 3 });
  });

  it('открытие адреса с ?page=2 показывает только страницу 2', async () => {
    const { result, ids } = renderListing('?page=2');
    await waitFor(() => expect(ids()).toEqual([201, 202]));
    expect(result.current.pages).toEqual({ from: 2, to: 2 });
  });

  it('на последней странице «Показать ещё» нет', async () => {
    const { result, ids } = renderListing('?page=5');
    await waitFor(() => expect(ids()).toEqual([501, 502]));
    expect(result.current.hasMore).toBe(false);
  });

  it('данные серверного рендеринга для того же запроса показываются сразу, без запроса', async () => {
    const query = parseCatalogQuery('?sort=cheap&colors=grey');
    const initial = { params: toApiParams(query, scope), response: pageResponse(1) };
    const { ids, fetchPage } = renderListing('?sort=cheap&colors=grey', { initial });
    expect(ids()).toEqual([101, 102]);
    await act(() => Promise.resolve());
    expect(fetchPage).not.toHaveBeenCalled();
  });

  it('данные серверного рендеринга для другого запроса не используются', async () => {
    const initial = {
      params: toApiParams(parseCatalogQuery(''), { ...scope, regionId: 1 }),
      response: pageResponse(9),
    };
    const { ids, fetchPage } = renderListing('', { initial });
    await waitFor(() => expect(ids()).toEqual([101, 102]));
    expect(fetchPage).toHaveBeenCalledTimes(1);
  });

  it('пока выбор пункта не прочитан — не запрашивает; потом один запрос сразу с пунктом', async () => {
    const { fetchPage, rerender, ids } = renderListing('', { paused: true });
    await act(() => Promise.resolve());
    expect(fetchPage).not.toHaveBeenCalled();

    rerender({ query: parseCatalogQuery(''), scope: { ...scope, localityId: 'eacb5f15' }, paused: false });
    await waitFor(() => expect(ids()).toEqual([101, 102]));
    expect(fetchPage).toHaveBeenCalledTimes(1);
    expect(fetchPage).toHaveBeenCalledWith(
      expect.objectContaining({ directory_external_id: 'eacb5f15' }),
    );
  });

  it('пауза не прячет данные серверного рендеринга', () => {
    const initial = { params: toApiParams(parseCatalogQuery(''), scope), response: pageResponse(1) };
    const { ids } = renderListing('', { initial, paused: true });
    expect(ids()).toEqual([101, 102]);
  });

  it('при смене фильтров прежний список и фильтры на экране, пока грузится новый', async () => {
    const slow = deferred<ProductListResponse>();
    const fetchPage = vi.fn((params: ProductListParams) =>
      params.colors ? slow.promise : Promise.resolve(pageResponse(params.page ?? 1)),
    );
    const { result, rerender, ids } = renderListing('', { fetchPage });
    await waitFor(() => expect(ids()).toEqual([101, 102]));

    rerender({ query: parseCatalogQuery('?colors=grey') });
    expect(ids()).toEqual([101, 102]);
    expect(result.current.isRefreshing).toBe(true);
    expect(result.current.filtersMeta).not.toBeNull();

    await act(async () => slow.resolve(pageResponse(4)));
    await waitFor(() => expect(ids()).toEqual([401, 402]));
    expect(result.current.isRefreshing).toBe(false);
  });

  it('пока догружается следующая страница — isLoadingMore, а не перезагрузка списка', async () => {
    const slow = deferred<ProductListResponse>();
    const fetchPage = vi.fn((params: ProductListParams) =>
      params.page === 2 ? slow.promise : Promise.resolve(pageResponse(params.page ?? 1)),
    );
    const { result, onQueryChange, rerender, ids } = renderListing('', { fetchPage });
    await waitFor(() => expect(ids()).toEqual([101, 102]));

    act(() => result.current.loadMore());
    rerender({ query: onQueryChange.mock.lastCall![0] });
    await waitFor(() => expect(result.current.isLoadingMore).toBe(true));
    expect(result.current.isRefreshing).toBe(false);

    await act(async () => slow.resolve(pageResponse(2)));
    await waitFor(() => expect(ids()).toEqual([101, 102, 201, 202]));
    expect(result.current.isLoadingMore).toBe(false);
  });

  it('в другой категории товары прежней не показываются', async () => {
    const slow = deferred<ProductListResponse>();
    const fetchPage = vi.fn((params: ProductListParams) =>
      params.category_slug === 'stulya' ? slow.promise : Promise.resolve(pageResponse(1)),
    );
    const { result, rerender, ids } = renderListing('', { fetchPage });
    await waitFor(() => expect(ids()).toEqual([101, 102]));

    rerender({ query: parseCatalogQuery(''), scope: { ...scope, slug: 'stulya' } });
    expect(ids()).toEqual([]);
    expect(result.current.isLoading).toBe(true);
    expect(result.current.filtersMeta).toBeNull();

    await act(async () => slow.resolve(pageResponse(3)));
    await waitFor(() => expect(ids()).toEqual([301, 302]));
  });

  it('выбор одной подкатегории не считается переходом в другой раздел', async () => {
    const slow = deferred<ProductListResponse>();
    const fetchPage = vi.fn((params: ProductListParams) =>
      params.category_slug === 'uglovye' ? slow.promise : Promise.resolve(pageResponse(1)),
    );
    const { rerender, ids } = renderListing('', { fetchPage });
    await waitFor(() => expect(ids()).toEqual([101, 102]));

    rerender({ query: parseCatalogQuery('?category=uglovye') });
    expect(ids()).toEqual([101, 102]);
  });
  it('distinguishes identical URLs by entry, restores warm accumulated lists and only reloads absent pages', async () => {
    const cache = new Map();
    const cacheConfig = { provider: () => cache, dedupingInterval: 0 };
    const persist = ({ children }: { children: ReactNode }) => (
      <SWRConfig value={cacheConfig}>{children}</SWRConfig>
    );
    const fetchPage = fakeApi();
    const fetchFilters = fakeFilters();
    const onQueryChange = vi.fn<(next: CatalogQuery) => void>();
    type Props = { page: number; key: string; pop: boolean };
    const url = '/catalog/divany';
    const queryFor = (page: number) => parseCatalogQuery('?page=' + page);
    const uriFor = (page: number) => url + '?page=' + page;
    const nav = ({ page, key, pop }: Props) => ({ key, pop, url: uriFor(page) });
    const mount = (props: Props) => renderHook(
      (next: Props) => useCatalogListing({
        scope, fetchPage, fetchFilters, onQueryChange, query: queryFor(next.page), navigation: nav(next),
      }),
      { wrapper: persist, initialProps: props },
    );

    const start = mount({ page: 1, key: 'a06-warm-1', pop: true });
    await waitFor(() => expect(start.result.current.products).toHaveLength(2));
    for (let page = 2; page <= 5; page++) {
      act(() => start.result.current.loadMore());
      expect(onQueryChange.mock.lastCall?.[0].page).toBe(page);
      start.rerender({ page, key: 'a06-warm-' + page, pop: false });
      await waitFor(() => expect(start.result.current.products).toHaveLength(page * 2));
    }
    await waitFor(() => expect(readListingRange('a06-warm-5', uriFor(5))?.from).toBe(1));
    expect(fetchPage).toHaveBeenCalledTimes(5);
    expect(fetchFilters).toHaveBeenCalledTimes(1);
    start.unmount();

    const warm = mount({ page: 5, key: 'a06-warm-5', pop: true });
    expect(warm.result.current.products.map(({ id }) => id)).toEqual([
      101, 102, 201, 202, 301, 302, 401, 402, 501, 502,
    ]);
    await act(() => Promise.resolve());
    expect(fetchPage).toHaveBeenCalledTimes(5);
    expect(fetchFilters).toHaveBeenCalledTimes(1);
    warm.unmount();

    cache.delete(unstable_serialize(pageKey(scope, toApiParams(queryFor(3), scope))));
    const partial = mount({ page: 5, key: 'a06-warm-5', pop: true });
    await waitFor(() => expect(fetchPage).toHaveBeenCalledTimes(6));
    expect(fetchPage.mock.lastCall?.[0].page).toBe(3);
    await waitFor(() => expect(partial.result.current.products).toHaveLength(10));
    partial.unmount();

    const sig = JSON.stringify([sectionOf(scope), filtersSignature(queryFor(5))]);
    writeListingRange('a06-direct-5', uriFor(5), { from: 5, to: 5, signature: sig });
    const direct = mount({ page: 5, key: 'a06-direct-5', pop: true });
    await waitFor(() => expect(direct.result.current.products.map(({ id }) => id)).toEqual([501, 502]));
    expect(fetchPage).toHaveBeenCalledTimes(6);
    expect(fetchFilters).toHaveBeenCalledTimes(1);
  });

  it.each([19, 20, 21, 25])('returns an accumulated %i-page listing without losing the range', async (page) => {
    const search = `?page=${page}`;
    const query = parseCatalogQuery(search);
    const navigation = { key: `a06-cap-${page}`, url: `/catalog/divany${search}`, pop: true };
    writeListingRange(navigation.key, navigation.url, {
      from: 1, to: page, signature: JSON.stringify([sectionOf(scope), filtersSignature(query)]),
    });
    const fetchPage = vi.fn((params: ProductListParams) => Promise.resolve(pageResponse(params.page ?? 1, 50)));
    const { result } = renderListing(search, { navigation, fetchPage });
    const first = page > 20 ? page - 4 : 1;
    await waitFor(() => expect(result.current.products[0]?.id).toBe(first * 100 + 1));
    expect(result.current.pages).toEqual({ from: first, to: page });
    expect(fetchPage.mock.calls.map(([params]) => params.page)).toEqual(
      Array.from({ length: page - first + 1 }, (_, index) => first + index),
    );
  });

  it('ignores a previous buyer range and shows only data from the new pricing context', async () => {
    const query = parseCatalogQuery('?page=5');
    const navigation = { key: 'a06-new-buyer', url: '/catalog/divany?page=5', pop: true };
    const old = { ...scope, pricingKey: 'fixture-a' }, next = { ...scope, pricingKey: 'fixture-b' };
    writeListingRange(navigation.key, navigation.url, {
      from: 1, to: 5,
      signature: JSON.stringify([sectionOf(old), filtersSignature(query)]),
    });
    const pending = deferred<ProductListResponse>();
    const fetchPage = vi.fn((_params: ProductListParams) => pending.promise);
    const { result } = renderListing('?page=5', { scope: next, navigation, fetchPage });
    expect(result.current.products).toEqual([]);
    expect(result.current.pages.from).toBe(5);
    await waitFor(() => expect(fetchPage).toHaveBeenCalledWith(expect.objectContaining({ page: 5 })));
    await act(async () => pending.resolve(pageResponse(5)));
    await waitFor(() => expect(result.current.products.map(p => p.id)).toEqual([501, 502]));
  });

  it.each(['online', 'swr-revalidate'])('revalidates mounted SSR catalog on %s', async (event) => {
    const initial = { params: toApiParams(parseCatalogQuery(''), scope), response: pageResponse(1) };
    const updated = pageResponse(1);
    updated.data[0] = { ...updated.data[0], price: 250, in_stock: true };
    const fetchPage = vi.fn(async () => updated);
    const { result } = renderListing('', { initial, fetchPage });
    expect(result.current.products[0]?.id).toBe(101);
    expect(fetchPage).not.toHaveBeenCalled();
    act(() => window.dispatchEvent(new Event(event)));
    await waitFor(() => expect(result.current.products[0]).toMatchObject({ price: 250, in_stock: true }));
    expect(fetchPage).toHaveBeenCalledTimes(1);
  });

  it('rechecks freshness on another visit to the same mounted range after its TTL', async () => {
    let now = Date.now();
    const clock = vi.spyOn(Date, 'now').mockImplementation(() => now);
    try {
      const updated = pageResponse(1);
      updated.data[0] = { ...updated.data[0], price: 250, in_stock: true };
      const fetchPage = vi.fn().mockResolvedValueOnce(pageResponse(1)).mockResolvedValue(updated);
      const query = parseCatalogQuery('');
      const { result, rerender } = renderHook(
        ({ key }) => useCatalogListing({ scope, query, fetchPage, fetchFilters: fakeFilters(), onQueryChange: vi.fn(),
          navigation: { key, url: '/catalog/divany', pop: true } }),
        { wrapper, initialProps: { key: 'a06-first-range' } },
      );
      await waitFor(() => expect(result.current.products[0]?.id).toBe(101));
      rerender({ key: 'a06-fresh-range' });
      expect(fetchPage).toHaveBeenCalledTimes(1);
      now += 16_000;
      rerender({ key: 'a06-expired-range' });
      await waitFor(() => expect(result.current.products[0]).toMatchObject({ price: 250, in_stock: true }));
      expect(fetchPage).toHaveBeenCalledTimes(2);
    } finally { clock.mockRestore(); }
  });

  it('does not repopulate an absent aggregate with SSR over a fresher exact SWR page', async () => {
    const cache = new Map(), query = parseCatalogQuery(''), params = toApiParams(query, scope);
    const config = { provider: () => cache, dedupingInterval: 0 };
    const persist = ({ children }: { children: ReactNode }) => <SWRConfig value={config}>{children}</SWRConfig>;
    const initial = { params, response: pageResponse(1) };
    const fetchPage = fakeApi();
    const updated = pageResponse(1);
    updated.data[0] = { ...updated.data[0], price: 250, in_stock: true };
    const opts = { scope, query, initial, fetchPage, fetchFilters: fakeFilters(), onQueryChange: vi.fn() };
    const mount = () => renderHook(() => useCatalogListing(opts), { wrapper: persist });
    const first = mount();
    expect(first.result.current.products[0]?.price).toBeUndefined();
    first.unmount();

    const serialized = unstable_serialize(pageKey(scope, params));
    cache.delete('$inf$' + serialized);
    cache.set(serialized, { data: { section: sectionOf(scope), response: updated, loadedAt: Date.now() } });

    const back = mount();
    expect(back.result.current.products[0]).toMatchObject({ price: 250, in_stock: true });
    await act(async () => {});
    expect(fetchPage).not.toHaveBeenCalled();
  });

});
