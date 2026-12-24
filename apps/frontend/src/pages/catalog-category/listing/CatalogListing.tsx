import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Link, useLocation, useNavigationType } from 'react-router-dom';
import type { Category } from '../../../lib/api';
import { resetFilters, type CatalogScope } from '../../../lib/catalog-query';
import { BELOW_MD, STOREFRONT_CONTAINER } from '../../../lib/layout';
import { scrollToTop } from '../../../lib/motion';
import { useMediaMatch } from '../../../hooks/useMediaQuery';
import CatalogHeader from './CatalogHeader';
import ProductCount from '../../../components/catalog/ProductCount';
import CategoryDescription from '../components/CategoryDescription';
import CategoryTiles from '../components/CategoryTiles';
import FilterChips from './chips/FilterChips';
import { countProductsIn } from './countProducts';
import AllFiltersPanel from './all-filters/AllFiltersPanel';
import EmptyResults from './empty/EmptyResults';
import CatalogPagination from './pagination/CatalogPagination';
import ProductGrid from '../../../components/catalog/ProductGrid';
import EmptyState from '../../../components/catalog/EmptyState';
import Button from '../../../components/ui/primitives/Button';
import CatalogToolbar from './toolbar/CatalogToolbar';
import { useCatalogListing, type CatalogListingOptions } from './useCatalogListing';
import { useUrlCatalogQuery } from './useUrlCatalogQuery';
import { useListingScrollRestoration } from '../../../lib/catalog-listing/historyRestoration';

interface CatalogListingProps {
  category: Category | null;
  displayName: string;
  scope: CatalogScope;
  initial: CatalogListingOptions['initial'];
  paused: boolean;
  onPrefetchCategory: (category: Category) => void;
  timingStart?: number | null;
}

/** Список товаров конечной категории и комнаты (market-docs/43, задачи 03–06) */
export default function CatalogListing({
  category,
  displayName,
  scope,
  initial,
  paused,
  onPrefetchCategory,
  timingStart,
}: CatalogListingProps) {
  const [query, setQuery] = useUrlCatalogQuery();
  const location = useLocation();
  const isPop = useNavigationType() === 'POP';
  const navigation = useMemo(() => ({
    key: location.key, url: location.pathname + location.search + location.hash, pop: isPop,
  }), [location.key, location.pathname, location.search, location.hash, isPop]);
  const listing = useCatalogListing({
    scope,
    query,
    onQueryChange: setQuery,
    initial,
    paused,
    navigation,
  });
  useListingScrollRestoration(!paused && !listing.isLoading && !listing.isLoadingMore);
  const measuredStart = useRef<number | null>(null);
  const firstProductsReady = !listing.error && !listing.isLoading && !listing.availabilityUnconfirmed && listing.products.length > 0;
  useEffect(() => {
    if (!firstProductsReady || timingStart == null || measuredStart.current === timingStart ||
        typeof window.performance.measure !== 'function' || typeof window.requestAnimationFrame !== 'function') return;
    let nextFrame = 0;
    const frame = window.requestAnimationFrame(() => {
      nextFrame = window.requestAnimationFrame(() => {
        window.performance.clearMeasures('catalog:first-products');
        window.performance.measure('catalog:first-products', { start: timingStart, end: window.performance.now() });
        measuredStart.current = timingStart;
      });
    });
    return () => {
      window.cancelAnimationFrame(frame);
      window.cancelAnimationFrame(nextFrame);
    };
  }, [firstProductsReady, timingStart]);
  const loadingFilters = listing.isLoadingFilters || listing.isRefreshingFilters;
  const shownTotal = listing.isLoading || listing.error || listing.availabilityUnconfirmed ? null : listing.total;
  // Пока новый список не пришёл, на экране прежний — его число для «Показать N» уже неверно
  const settledTotal = listing.isLoading || listing.isRefreshing || listing.error || listing.availabilityUnconfirmed ? null : listing.total;
  const countProducts = useMemo(() => countProductsIn(scope), [scope]);
  // Один раз на странице: панель создаётся при каждом открытии; null — ширина ещё неизвестна
  const compact = useMediaMatch(BELOW_MD);
  const [allFiltersOpen, setAllFiltersOpen] = useState(false);
  // Новое открытие — новый экземпляр панели со свежим черновиком
  const [allFiltersSession, setAllFiltersSession] = useState(0);
  const openAllFilters = () => {
    setAllFiltersSession((n) => n + 1);
    setAllFiltersOpen(true);
  };
  const { goToPage } = listing;
  // Номер страницы заменяет список — к началу страницы (market-docs/44)
  const openPage = useCallback(
    (page: number) => {
      goToPage(page);
      scrollToTop();
    },
    [goToPage],
  );
  const isEmpty = !listing.error && !listing.isLoading && listing.products.length === 0;
  const subcategories = useMemo(
    () => (category?.children ?? []).map((c) => ({ slug: c.slug, name: c.name })),
    [category],
  );

  return (
    <main className="bg-surface">
      <div
        className={`${STOREFRONT_CONTAINER} pb-16 pt-6 max-md:pb-12 max-md:pt-5 max-vsm:pb-10 max-vsm:pt-4`}
      >
        <CatalogHeader
          category={category}
          title={displayName}
          total={shownTotal}
          inCatalog={scope.scope !== 'room'}
        />

        {scope.scope === 'category' && category?.children?.length ? (
          <section className="mt-8 max-md:mt-7 max-vsm:mt-6" aria-label="Подкатегории">
            <CategoryTiles categories={category.children} onPrefetch={onPrefetchCategory} />
          </section>
        ) : category?.children && category.children.length > 0 && (
          <div className="mt-6 flex flex-wrap gap-2 md:gap-3">
            {category.children.map((subcat) => (
              <Link
                key={subcat.id}
                to={`/catalog/${subcat.slug}`}
                className="whitespace-nowrap rounded-pill bg-surface-grey px-4 py-2 text-14 text-ink outline-none transition-colors hover:bg-surface-border focus-visible:ring-2 focus-visible:ring-brand-green"
                onMouseEnter={() => onPrefetchCategory(subcat)}
                onFocus={() => onPrefetchCategory(subcat)}
              >
                {subcat.name}
              </Link>
            ))}
          </div>
        )}

        <p className="sr-only" role="status">
          {loadingFilters ? 'Загружаем параметры фильтрации…' : ''}
        </p>
        <div className="mt-6 max-vsm:mt-5" aria-busy={loadingFilters}>
          {listing.filtersError && (
            <div className="mb-3 flex items-center gap-3 text-sm" role="alert">
              <span>Не удалось загрузить параметры фильтрации.</span>
              <Button shape="rounded" isLoading={listing.isRefreshingFilters} onClick={listing.retryFilters}>
                Повторить
              </Button>
            </div>
          )}
          <CatalogToolbar
            compact={compact}
            query={query}
            onQueryChange={setQuery}
            meta={listing.filtersMeta}
            total={settledTotal}
            countProducts={countProducts}
            onOpenAllFilters={openAllFilters}
            loadingFilters={loadingFilters}
            nearby={Boolean(scope.localityId && scope.nearby)}
          />
        </div>

        <FilterChips
          query={query}
          meta={listing.filtersMeta}
          subcategories={subcategories}
          onQueryChange={setQuery}
          offsetClassName="pt-4 md:pt-6"
        />

        <p className="mt-4 empty:hidden md:hidden">
          <ProductCount total={shownTotal} />
        </p>

        <AllFiltersPanel
          key={allFiltersSession}
          open={allFiltersOpen}
          compact={compact === true}
          query={query}
          onQueryChange={setQuery}
          onClose={() => setAllFiltersOpen(false)}
          meta={listing.filtersMeta}
          total={settledTotal}
          countProducts={countProducts}
          subcategories={subcategories}
        />

        <div className="mt-6">
          {!listing.error && listing.availabilityUnconfirmed && (
            <div role="alert" className="mb-6">
              <EmptyState
                title="Не удалось уточнить наличие для вашего города"
                hint="Показаны предварительные результаты без точного населённого пункта. Повторите проверку доступности."
                action={
                  <Button shape="rounded" isLoading={listing.isRefreshing} onClick={listing.retry}>
                    Проверить доступность
                  </Button>
                }
              />
            </div>
          )}
          {listing.error && (
            <div role="alert" className={listing.products.length ? 'mb-6' : undefined}>
              <EmptyState
                title="Не удалось загрузить товары"
                hint={listing.products.length ? 'Показаны прежние результаты. Новый запрос не выполнен.' : 'Попробуйте повторить загрузку.'}
                action={
                  <Button shape="rounded" isLoading={listing.isRetrying} onClick={listing.retry}>
                    Повторить загрузку
                  </Button>
                }
              />
            </div>
          )}
          {(listing.error || listing.availabilityUnconfirmed) && !listing.products.length ? null : isEmpty ? (
            <EmptyResults
              query={query}
              sectionTotal={category?.products_count || null}
              onReset={() => setQuery(resetFilters(query))}
              onFirstPage={() => setQuery({ ...query, page: 1 })}
            />
          ) : (
            <ProductGrid
              products={listing.products}
              productPages={listing.productPages}
              availabilityUnconfirmed={listing.availabilityUnconfirmed}
              isLoading={listing.isLoading}
              isLoadingMore={listing.isLoadingMore}
              isRefreshing={listing.isRefreshing}
            />
          )}
        </div>

        {!listing.error && !listing.availabilityUnconfirmed && !isEmpty && !listing.isLoading && (
          <div className="mt-8 empty:hidden max-vsm:mt-6">
            <CatalogPagination
              query={query}
              pages={listing.pages}
              lastPage={listing.lastPage}
              hasMore={listing.hasMore}
              isLoadingMore={listing.isLoadingMore}
              onLoadMore={listing.loadMore}
              onPage={openPage}
            />
          </div>
        )}

        {category?.description ? (
          <div className="mt-10 max-vsm:mt-8">
            <CategoryDescription
              key={category.id}
              name={displayName}
              description={category.description}
              descriptionText={category.description_text}
            />
          </div>
        ) : null}
      </div>
    </main>
  );
}
