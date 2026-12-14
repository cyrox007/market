import { useCallback, useEffect, useMemo, useState } from 'react';
import useSWRInfinite from 'swr/infinite';
import {
  type FiltersMeta,
  type ProductListParams,
  type ProductListResponse,
} from '../../../lib/api';
import { fetchCatalogPage } from '../../../lib/catalog-listing/fetchCatalogPage';
import {
  filtersSignature,
  toApiParams,
  type CatalogQuery,
  type CatalogScope,
} from '../../../lib/catalog-query';
import { resolvePageRange, type PageRange } from './pageRange';
import {
  pageKey,
  sectionOf,
  type LoadedPage,
  type PageKey,
} from '../../../lib/catalog-listing/pageKey';
import { sameParams } from './sameParams';

export interface CatalogListingOptions {
  scope: CatalogScope;
  /** Применённый запрос — из адреса */
  query: CatalogQuery;
  /** Записать запрос в адрес */
  onQueryChange: (next: CatalogQuery) => void;
  fetchPage?: (params: ProductListParams) => Promise<ProductListResponse>;
  /** Ответ серверного рендеринга и запрос, которым он получен */
  initial?: { params: ProductListParams; response: ProductListResponse } | null;
  /** Сохранённый пункт ещё не прочитан — не запрашивать, иначе лишний запрос без него */
  paused?: boolean;
}

export function useCatalogListing({
  scope,
  query,
  onQueryChange,
  fetchPage,
  initial,
  paused = false,
}: CatalogListingOptions) {
  const base = useMemo(() => toApiParams(query, scope), [query, scope]);
  const filters = useMemo(() => JSON.stringify([scope, filtersSignature(query)]), [scope, query]);

  const section = sectionOf(scope);
  const [appending, setAppending] = useState<number | null>(null);
  const [storedRange, setStoredRange] = useState<PageRange>(() => ({
    from: query.page,
    to: query.page,
    filters,
  }));
  const range = resolvePageRange(storedRange, query.page, filters, appending);
  if (range !== storedRange) setStoredRange(range);

  const firstParams = useMemo(() => ({ ...base, page: range.from }), [base, range.from]);
  const fromServer =
    initial && range.from === range.to && sameParams(initial.params, firstParams)
      ? [initial.response]
      : undefined;

  const {
    data: loaded,
    size,
    setSize,
    isValidating,
    error,
    mutate,
  } = useSWRInfinite<LoadedPage, Error, (i: number) => PageKey | null>(
    (i) =>
      (paused && !fromServer) || range.from + i > range.to
        ? null
        : pageKey(scope, { ...base, page: range.from + i }),
    // Без своего fetchPage (тесты) — общий загрузчик: он делит запрос с предзагрузкой,
    // у которой свой кэш SWR и которая иначе сходила бы за той же страницей второй раз
    async ([, pageSection, params]) => ({
      section: pageSection,
      response: await (fetchPage ? fetchPage(params) : fetchCatalogPage(pageSection, params)),
    }),
    {
      fallbackData: fromServer?.map((response) => ({ section, response })),
      revalidateOnMount: !fromServer,
      revalidateFirstPage: false,
      revalidateOnFocus: false,
      keepPreviousData: true,
      refreshInterval: 0,
      shouldRetryOnError: false,
    },
  );

  const wantedSize = range.to - range.from + 1;
  useEffect(() => {
    if (size !== wantedSize) void setSize(wantedSize).catch(() => {});
  }, [size, wantedSize, setSize]);

  const data = useMemo(
    () => (loaded && loaded[0]?.section === section ? loaded.map((page) => page.response) : undefined),
    [loaded, section],
  );
  const isLoadingMore = !error && Boolean(data) && (data?.length ?? 0) < wantedSize;
  const retry = useCallback(() => {
    void mutate().catch(() => {});
  }, [mutate]);

  const products = useMemo(
    () => (data ?? []).flatMap((page) => page.data).filter((p) => p.is_visible_in_region !== false),
    [data],
  );

  const first = data?.[0];
  const filtersMeta: FiltersMeta | null = first?.meta?.filters ?? null;
  const lastPage = first?.meta?.last_page ?? 1;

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
    total: first?.meta?.total ?? 0,
    lastPage,
    pages: { from: range.from, to: range.to },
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
    loadMore,
    goToPage,
  };
}
