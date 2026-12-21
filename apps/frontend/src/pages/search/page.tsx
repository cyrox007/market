import { useState, useEffect, useMemo, useRef } from 'react';
import { Link, useLocation, useSearchParams } from 'react-router-dom';
import useSWR, { unstable_serialize, useSWRConfig } from 'swr';
import { isSheetHistoryEntry, SearchInput } from '../../components/ui/primitives';
import SortControl from '../../components/catalog/SortControl';
import { useMediaQuery } from '../../hooks/useMediaQuery';
import { api } from '../../lib/api';
import { useSSR } from '../../contexts/ssr-context';
import { useRegion } from '../../hooks/useRegion';
import { useListingPricingContext } from '../../hooks/useListingPricingContext';
import { useListingScrollRestoration } from '../../lib/catalog-listing/historyRestoration';
import { listingCacheIsFresh } from '../../lib/catalog-listing/pageKey';
import { snapshotTime } from '../../lib/catalog-listing/viewFreshness';
import { getSearchKey } from '../../utils/ssr-to-swr';
import { isDirectoryUnavailable } from '../../lib/product-list-search';
import Button from '../../components/ui/primitives/Button';
import { usePageSeo } from '../../hooks/usePageSeo';
import { SEARCH_SEO } from './seo';
import {
  CATALOG_PER_PAGE,
  CATALOG_SORT_OPTIONS,
  DEFAULT_SORT,
  searchSort,
  withSort,
  type CatalogSort,
} from '../../lib/catalog-query';
import { BELOW_MD, STOREFRONT_CONTAINER } from '../../lib/layout';
import { scrollToTop } from '../../lib/motion';
import CategoryBreadcrumbs from '../../components/catalog/CategoryBreadcrumbs';
import ProductCount from '../../components/catalog/ProductCount';
import EmptyState from '../../components/catalog/EmptyState';
import PageLinks from '../../components/catalog/PageLinks';
import ProductGrid from '../../components/catalog/ProductGrid';

export default function Search() {
  const [searchParams, setSearchParams] = useSearchParams();
  const ssrData = useSSR();
  const entryKey = useLocation().key;
  const pricing = useListingPricingContext();
  const { cache } = useSWRConfig();
  const { region, locality, locationReady } = useRegion();
  // Сортировка ниже 980 — шторкой снизу, как в каталоге
  const compact = useMediaQuery(BELOW_MD);

  // Используем SSR данные если они есть
  const initialSearchQuery = ssrData?.search?.query || '';
  const initialProducts = ssrData?.search?.products || null;

  const query = searchParams.get('q') || '';
  const [input, setInput] = useState({ query, value: query });
  if (input.query !== query) setInput({ query, value: query });
  const searchQuery = input.query === query ? input.value : query;
  const setSearchQuery = (value: string) => setInput({ query, value });

  usePageSeo(SEARCH_SEO);

  // Параметры для SWR/API из URL. sort_by и sort_order — как в API, ключ кэша уникален при смене сортировки.
  const searchParamsForSWR = useMemo(() => {
    const q = searchParams.get('q');
    if (!q || q.trim().length < 2) return null;

    const rawPage = Number.parseInt(searchParams.get('page') || '1', 10);
    const page = Number.isSafeInteger(rawPage) && rawPage > 0 ? rawPage : 1;
    const { sort, sort_by, sort_order } = searchSort(searchParams);

    return {
      query: q,
      page,
      sort,
      sort_by,
      sort_order,
      region_id: region?.id,
      directory_external_id: locality?.externalId,
    };
  }, [searchParams, region?.id, locality?.externalId]);

  // The result key is scoped to the same buyer/session/offer as the request.
  const key = searchParamsForSWR
    ? [getSearchKey(searchParamsForSWR.query, searchParamsForSWR), pricing.key, pricing.offer] as const
    : null;
  const shouldUseSSRSearch = Boolean(
    pricing.canUseSsr && initialProducts &&
    listingCacheIsFresh({ loadedAt: snapshotTime(initialProducts) }) &&
    initialSearchQuery === searchParamsForSWR?.query &&
    searchParamsForSWR &&
    !searchParamsForSWR.directory_external_id && searchParamsForSWR.region_id === ssrData?.region?.id &&
    searchParamsForSWR.page === (initialProducts.meta?.current_page || 1) &&
    searchParamsForSWR.sort === (ssrData?.search?.sort ?? DEFAULT_SORT),
  );
  const fallback = shouldUseSSRSearch && initialProducts
    ? { response: initialProducts, loadedAt: snapshotTime(initialProducts) }
    : undefined;
  const activeKey = key && !pricing.authPending && (locationReady || shouldUseSSRSearch) ? key : null;
  const serializedKey = activeKey ? unstable_serialize(activeKey) : '';
  const cached = serializedKey ? cache.get(serializedKey)?.data : undefined;
  const { data: result, error, isValidating, mutate } = useSWR(
    activeKey,
    activeKey && searchParamsForSWR
      ? async ([, , offer]) => ({
          response: await api.products.search(searchParamsForSWR.query, {
            per_page: CATALOG_PER_PAGE,
            page: searchParamsForSWR.page,
            sort_by: searchParamsForSWR.sort_by,
            sort_order: searchParamsForSWR.sort_order,
            region_id: searchParamsForSWR.region_id,
            directory_external_id: searchParamsForSWR.directory_external_id,
          }, offer),
          loadedAt: Date.now(),
        })
      : null,
    {
      fallbackData: fallback,
      revalidateIfStale: !listingCacheIsFresh(cached ?? fallback),
      revalidateOnFocus: false,
      shouldRetryOnError: false,
    },
  );
  useEffect(() => {
    if (serializedKey && fallback && cache.get(serializedKey)?.data === undefined) {
      void mutate(fallback, { revalidate: false }).catch(() => {});
    }
  }, [cache, fallback, mutate, serializedKey]);
  const previousVisit = useRef({ key: serializedKey, entryKey });
  useEffect(() => {
    const previous = previousVisit.current;
    previousVisit.current = { key: serializedKey, entryKey };
    // A same-key browser navigation keeps SWR mounted. Recheck only on entry
    // transitions; do not make timestamp expiry a new polling mechanism.
    if (serializedKey && previous.key === serializedKey && previous.entryKey !== entryKey &&
      !listingCacheIsFresh(cache.get(serializedKey)?.data ?? fallback)) {
      void mutate().catch(() => {});
    }
  }, [cache, entryKey, fallback, mutate, serializedKey]);
  const searchData = activeKey ? result?.response : undefined;

  const searchMeta = searchData?.meta;
  const products = error ? [] : searchData?.data ?? [];
  const isLoading = Boolean(searchParamsForSWR && !searchData && !error);
  const currentPage = searchParamsForSWR?.page ?? 1;
  const totalPages = searchMeta?.last_page ?? 1;
  const total = searchMeta?.total ?? 0;
  useListingScrollRestoration(Boolean(!searchParamsForSWR || error || searchData));

  // Wishlist и compare загружаются через централизованный хук useWishlistAndCompare

  const submitSearch = (value: string) => {
    if (value.length >= 2) {
      const newParams = new URLSearchParams();
      newParams.set('q', value);
      newParams.set('page', '1');
      if (pricing.offer) newParams.set('offer', pricing.offer);
      setSearchParams(newParams);
    }
  };

  const handlePageChange = (page: number) => {
    const newParams = new URLSearchParams(searchParams);
    newParams.set('page', page.toString());
    setSearchParams(newParams);
    scrollToTop();
  };

  const handleSortChange = (sort: CatalogSort) => {
    // Выбрали в шторке сортировки — адрес заменяет её запись в истории
    setSearchParams(withSort(searchParams, sort), { replace: isSheetHistoryEntry() });
  };

  const hrefOf = (page: number) => {
    const next = new URLSearchParams(searchParams);
    if (page > 1) next.set('page', String(page));
    else next.delete('page');
    return `/search?${next.toString()}`;
  };
  const tooShort = query.trim().length < 2;

  // Вид — как у списка каталога (market-docs/52): крошки, заголовок с числом, сетка, номера
  return (
    <main className="bg-surface">
      <div
        className={`${STOREFRONT_CONTAINER} pb-16 pt-6 max-md:pb-12 max-md:pt-5 max-vsm:pb-10 max-vsm:pt-4`}
      >
        <CategoryBreadcrumbs name="Поиск" inCatalog={false} />
        <div className="mt-7 flex flex-wrap items-baseline gap-x-3 gap-y-2 max-md:mt-5">
          <h1 className="text-24 font-bold text-ink">Результаты поиска</h1>
          {!tooShort && !isLoading && !error && (
            <ProductCount total={total} className="font-medium md:text-14" />
          )}
        </div>

        {/* Тот же SearchInput, что в шапке (Figma 235:3090 «search») */}
        <SearchInput
          value={searchQuery}
          onChange={(e) => setSearchQuery(e.target.value)}
          onSearch={submitSearch}
          placeholder="Диван-кровать, шкаф-купе, матрас..."
          aria-label="Поиск по каталогу"
          wrapperClassName="mt-6 max-w-2xl"
        />

        {!isLoading && !error && searchMeta?.corrected_query && (
          <p className="mt-4 text-14 text-ink-secondary">
            Показаны результаты по запросу «{searchMeta.corrected_query}»
          </p>
        )}
        {!isLoading && !error && !!searchMeta?.suggestions?.length && (
          <div className="mt-4 flex flex-wrap gap-x-3 gap-y-1 text-14">
            <span>Возможно, вы имели в виду</span>
            {searchMeta.suggestions.map((suggestion: string) => {
              const params = new URLSearchParams(searchParams);
              params.set('q', suggestion);
              params.delete('page');

              return (
                <Link key={suggestion} to={`?${params.toString()}`} className="underline">
                  {suggestion}
                </Link>
              );
            })}
          </div>
        )}

        {!tooShort && products.length > 0 && (
          <div className="mt-6">
            <SortControl
              options={CATALOG_SORT_OPTIONS}
              value={searchSort(searchParams).sort}
              asSheet={compact}
              onChange={handleSortChange}
            />
          </div>
        )}

        <div className="mt-6">
          {tooShort ? (
            <EmptyState title="Введите запрос для поиска" hint="Минимум 2 символа." />
          ) : error ? (
            <div role="alert"><EmptyState
              title={isDirectoryUnavailable(error) ? 'Не удалось уточнить наличие для вашего города' : 'Не удалось загрузить результаты поиска'}
              action={<Button isLoading={isValidating} onClick={() => void mutate().catch(() => {})}>Попробовать снова</Button>}
            /></div>
          ) : !isLoading && products.length === 0 ? (
            <EmptyState
              title={`По запросу «${query}» ничего не нашлось`}
              hint="Попробуйте изменить запрос или поискать по другим словам."
            />
          ) : (
            <ProductGrid
              products={products}
              isLoading={isLoading}
              isLoadingMore={false}
              isRefreshing={false}
            />
          )}
        </div>

        {!tooShort && !isLoading && !error && (
          <div className="mt-8">
            <PageLinks
              pages={{ from: currentPage, to: currentPage }}
              lastPage={totalPages}
              hrefOf={hrefOf}
              onPage={handlePageChange}
            />
          </div>
        )}
      </div>
    </main>
  );
}
