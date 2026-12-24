import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import useSWR, { unstable_serialize, useSWRConfig } from 'swr';
import useSWRInfinite, { unstable_serialize as serializeInfinite } from 'swr/infinite';
import {
  api,
  type FiltersMeta,
  type ProductFiltersResponse,
  type ProductListParams,
  type ProductListResponse,
} from '../../../lib/api';
import { abortCatalogPageRequests, fetchCatalogPage } from '../../../lib/catalog-listing/fetchCatalogPage';
import {
  filtersSignature,
  toApiParams,
  type CatalogQuery,
  type CatalogScope,
} from '../../../lib/catalog-query';
import { rangeForHistoryPop, resolvePageRange, type PageRange } from './pageRange';
import {
  listingCacheIsFresh,
  pageKey,
  sectionOf,
  type LoadedPage,
  type PageKey,
} from '../../../lib/catalog-listing/pageKey';
import { sameParams } from './sameParams';
import { readListingAnchorPage, readListingRange, writeListingRange } from '../../../lib/catalog-listing/historyRestoration';
import { snapshotTime } from '../../../lib/catalog-listing/viewFreshness';
import { subscribeToRevalidate } from '../../../lib/revalidate-cache';

export interface ListingNavigation {
  key: string;
  url: string;
  pop: boolean;
}

export interface CatalogListingOptions {
  scope: CatalogScope;
  /** Применённый запрос — из адреса */
  query: CatalogQuery;
  /** Записать запрос в адрес */
  onQueryChange: (next: CatalogQuery) => void;
  fetchPage?: (params: ProductListParams) => Promise<ProductListResponse>;
  /** Отдельный запрос фасетов — тестируемый аналог GET /products/filters. */
  fetchFilters?: (params: ProductListParams, signal?: AbortSignal) => Promise<ProductFiltersResponse>;
  /** Ответ серверного рендеринга и запрос, которым он получен */
  initial?: { params: ProductListParams; response: ProductListResponse } | null;
  /** Сохранённый пункт ещё не прочитан — не запрашивать, иначе лишний запрос без него */
  paused?: boolean;
  navigation?: ListingNavigation;
}

export function useCatalogListing({
  scope,
  query,
  onQueryChange,
  fetchPage,
  fetchFilters,
  initial,
  paused = false,
  navigation,
}: CatalogListingOptions) {
  const base = useMemo(() => toApiParams(query, scope), [query, scope]);
  const section = sectionOf(scope);
  const filters = JSON.stringify([section, filtersSignature(query)]);
  // Private offers never become history metadata; commercial payloads stay in SWR.
  const canRememberRange = !scope.offer;
  const { cache, mutate: mutateCache } = useSWRConfig();
  const filtersParams = useMemo(() => {
    const params = { ...base };
    delete params.page;
    delete params.per_page;
    delete params.sort_by;
    delete params.sort_order;
    return params;
  }, [base]);
  const pageRequestParams = { ...base };
  delete pageRequestParams.page;
  const pageRequestSignature = JSON.stringify(pageRequestParams);
  const previousSection = useRef(section);
  const filterController = useRef<AbortController | null>(null);

  useEffect(() => {
    if (previousSection.current !== section) {
      abortCatalogPageRequests(previousSection.current, '__section_changed__');
    }
    abortCatalogPageRequests(section, pageRequestSignature);
    previousSection.current = section;
  }, [section, pageRequestSignature]);

  const [appending, setAppending] = useState<number | null>(null);
  const entryKey = navigation?.key;
  const [stored, setStored] = useState<{ range: PageRange; entryKey?: string }>(() => ({
    range: { from: query.page, to: query.page, filters },
    entryKey,
  }));
  const restoreRange = useMemo(() => {
    if (!canRememberRange || !navigation?.pop) return;
    const saved = readListingRange(navigation.key, navigation.url);
    if (!saved || saved.signature !== filters || saved.to !== query.page ||
      saved.from <= 0 || saved.from > saved.to) return;
    return {
      saved,
      window: rangeForHistoryPop(saved, readListingAnchorPage(navigation.key, navigation.url)),
    };
  }, [canRememberRange, filters, navigation?.key, navigation?.pop, navigation?.url, query.page]);
  const entryChanged = entryKey !== stored.entryKey;
  const append = navigation?.pop ? null : appending;
  const prior = stored.range;
  const range = restoreRange
    ? prior.from === restoreRange.window.from && prior.to === restoreRange.window.to && prior.filters === filters
      ? prior : { ...restoreRange.window, filters }
    : entryChanged && append !== query.page
      ? { from: query.page, to: query.page, filters }
      : resolvePageRange(prior, query.page, filters, append);
  if (range !== prior || entryChanged) setStored({ range, entryKey });

  const firstParams = useMemo(() => ({ ...base, page: range.from }), [base, range.from]);
  const fromServer =
    initial && range.from === range.to && sameParams(initial.params, firstParams) &&
    listingCacheIsFresh({ loadedAt: snapshotTime(initial.response) })
      ? [{ section, response: initial.response, loadedAt: snapshotTime(initial.response) }]
      : undefined;
  const wantedSize = range.to - range.from + 1;
  const initialSize = useRef(wantedSize).current;
  const getKey = (i: number, previous?: LoadedPage | null): PageKey | null => {
    const page = range.from + i;
    if ((paused && !fromServer) || page > range.to ||
      (previous?.response.meta?.last_page && page > previous.response.meta.last_page)) return null;
    return pageKey(scope, { ...base, page });
  };
  const aggregateKey = serializeInfinite(getKey);
  const firstPageKey = getKey(0);
  const cachedFirst = firstPageKey
    ? cache.get(unstable_serialize(firstPageKey))?.data as LoadedPage | undefined
    : undefined;
  // A speculative load or previous visit may already have the updated page even
  // if the aggregate is gone. Never rebuild it with the older document snapshot.
  const fallback = fromServer && cachedFirst ? [cachedFirst] : fromServer;

  const {
    data: loaded,
    size,
    setSize,
    isValidating,
    error,
    mutate,
  } = useSWRInfinite<LoadedPage, Error, typeof getKey>(
    getKey,
    // Both the speculative preloader and the listing use the same in-flight request.
    async ([, pageSection, params, offer]) => ({
      section: pageSection,
      response: await (fetchPage ? fetchPage(params) : fetchCatalogPage(pageSection, params, offer)),
      loadedAt: Date.now(),
    }),
    {
      fallbackData: fallback,
      initialSize,
      revalidateOnMount: fromServer ? false : undefined,
      revalidateIfStale: false,
      revalidateFirstPage: false,
      revalidateOnFocus: false,
      revalidateOnReconnect: false, // The catalog reconnect below explicitly refreshes each visible page.
      keepPreviousData: !navigation?.pop,
      refreshInterval: 0,
      shouldRetryOnError: false,
    },
  );

  // Seed the ordinary SWR page & aggregate rather than retaining private SSR responses on history entries.
  useEffect(() => {
    if (!fallback || !firstPageKey || cache.get(aggregateKey)?.data !== undefined) return;
    if (cache.get(unstable_serialize(firstPageKey))?.data === undefined) {
      void mutateCache(firstPageKey, fallback[0], { revalidate: false }).catch(() => {});
    }
    void mutate(fallback, { revalidate: false }).catch(() => {});
  }, [aggregateKey, cache, firstPageKey, fallback, mutate, mutateCache]);

  useEffect(() => {
    if (!aggregateKey || paused) return;
    // The global SWR predicate intentionally ignores infinite aggregate keys.
    // Forward whole-cache invalidation to the mounted list via its scoped mutate.
    const revalidate = () => { void mutate().catch(() => {}); };
    const unsubscribe = subscribeToRevalidate((keys) => { if (!keys) revalidate(); });
    window.addEventListener('online', revalidate);
    return () => {
      window.removeEventListener('online', revalidate);
      unsubscribe();
    };
  }, [aggregateKey, paused, mutate]);

  const filtersKey = paused ? null : ['catalog-filters', section, filtersParams, scope.offer] as const;
  const {
    data: loadedFilters,
    error: filtersError,
    isLoading: filtersLoading,
    isValidating: filtersValidating,
    mutate: mutateFilters,
  } = useSWR(
    filtersKey,
    async ([, filterSection, params, offer]) => {
      filterController.current?.abort();
      const controller = new AbortController();
      filterController.current = controller;
      const response = await (fetchFilters
        ? fetchFilters(params, controller.signal)
        : offer !== undefined ? api.products.filters(params, controller.signal, offer) : api.products.filters(params, controller.signal));

      return { section: filterSection, response, loadedAt: Date.now() };
    },
    {
      keepPreviousData: !navigation?.pop,
      revalidateIfStale: !listingCacheIsFresh(
        filtersKey ? cache.get(unstable_serialize(filtersKey))?.data : undefined,
      ),
      revalidateOnFocus: false,
      shouldRetryOnError: false,
    },
  );

  useEffect(() => {
    if (paused) filterController.current?.abort();
  }, [paused]);

  useEffect(() => () => filterController.current?.abort(), []);

  const currentFilters = !paused && loadedFilters?.section === section
    ? loadedFilters.response
    : undefined;
  const filtersMeta: FiltersMeta | null = currentFilters?.filters ?? null;
  const retryFilters = useCallback(() => {
    void mutateFilters().catch(() => {});
  }, [mutateFilters]);

  useEffect(() => {
    if (size !== wantedSize) void setSize(wantedSize).catch(() => {});
  }, [size, wantedSize, setSize]);

  const checkedRange = useRef<string | null>(null);
  const rangeKey = JSON.stringify([aggregateKey, wantedSize, entryKey]);
  useEffect(() => { checkedRange.current = null; }, [rangeKey]);
  useEffect(() => {
    if (!aggregateKey || paused || isValidating || error || !loaded?.length ||
      loaded[0]?.section !== section || checkedRange.current === rangeKey) return;
    if (size !== wantedSize) return;
    const availablePageCount = Math.min(wantedSize, Math.max(1,
      (loaded[0].response.meta?.last_page ?? range.to) - range.from + 1));
    if (loaded.length < availablePageCount) return;

    checkedRange.current = rangeKey;
    // Aggregate/page caches can expire separately. Revalidate only absent or stale pages,
    // without treating the whole infinite key as a second independent cache.
    const needsPage = (page: LoadedPage | undefined) => !listingCacheIsFresh(page);
    if (Array.from({ length: availablePageCount }, (_, index) => {
      const key = getKey(index);
      return key ? cache.get(unstable_serialize(key))?.data : undefined;
    }).some(needsPage)) {
      void mutate(loaded.slice(0, availablePageCount), { revalidate: needsPage }).catch(() => {});
    }
  });

  const data = useMemo(
    () => (loaded && loaded[0]?.section === section
      ? loaded.slice(0, wantedSize).map((page) => page.response) : undefined),
    [loaded, section, wantedSize],
  );
  const first = data?.[0];
  const lastPage = first?.meta?.last_page ?? 1;
  const visiblePages = data?.length ?? 0;
  const requestedPages = Math.min(wantedSize, Math.max(1, lastPage - range.from + 1));
  const isLoadingMore = !error && Boolean(data) && visiblePages < requestedPages;
  useEffect(() => {
    if (!canRememberRange || !navigation || paused || !data?.length || error || data.length < requestedPages ||
      data.some((page, index) => page.meta?.current_page != null && page.meta.current_page !== range.from + index)) return;
    if (restoreRange && (range.from !== restoreRange.saved.from || range.to !== restoreRange.saved.to)) return;
    writeListingRange(navigation.key, navigation.url, { from: range.from, to: range.to, signature: filters });
  }, [canRememberRange, navigation, paused, data, error, requestedPages, range.from, range.to, filters, restoreRange]);

  const retry = useCallback(() => {
    void mutate().catch(() => {});
  }, [mutate]);

  const { products, productPages } = useMemo(() => {
    const byId = new Map<number, ProductListResponse['data'][number]>();
    const pages = new Map<number, number>();
    for (const [index, page] of (data ?? []).entries()) {
      for (const p of page.data) {
        if (p.is_visible_in_region !== false && !byId.has(p.id)) {
          byId.set(p.id, p);
          pages.set(p.id, page.meta?.current_page ?? range.from + index);
        }
      }
    }
    return { products: [...byId.values()], productPages: pages };
  }, [data, range.from]);

  const loadMore = useCallback(() => {
    const page = range.to + 1;
    setAppending(page);
    onQueryChange({ ...query, page });
  }, [range.to, query, onQueryChange]);

  const goToPage = useCallback(
    (page: number) => {
      setAppending(null);
      onQueryChange({ ...query, page });
    },
    [query, onQueryChange],
  );

  return {
    products,
    productPages,
    total: first?.meta?.total ?? 0,
    lastPage,
    pages: { from: range.from, to: Math.min(range.to, Math.max(range.from, lastPage)) },
    hasMore: range.to < lastPage,
    isLoading: !data && !error,
    error,
    availabilityUnconfirmed: data?.some((page) => page.availability_confirmed === false) ?? false,
    isRetrying: Boolean(error) && isValidating,
    retry,
    isLoadingMore,
    /** Новый запрос грузится, на экране — прежний список */
    isRefreshing: !error && isValidating && Boolean(data) && !isLoadingMore,
    filtersMeta,
    filtersError,
    isLoadingFilters: !paused && !currentFilters && !filtersError && filtersLoading,
    isRefreshingFilters: filtersValidating,
    retryFilters,
    loadMore,
    goToPage,
  };
}
