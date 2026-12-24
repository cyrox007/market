import { useEffect, useMemo } from 'react';
import { useParams, useLocation } from 'react-router-dom';
import CatalogListing from './listing/CatalogListing';
import CatalogPageSkeleton from './components/CatalogPageSkeleton';
import { pageView } from './pageView';
import { preloadCatalogPage } from '../../lib/catalog-listing/preloadPage';
import { useUrlCatalogQuery } from './listing/useUrlCatalogQuery';
import { getCategoryFragment } from '../../lib/category-fragment-cache';
import { useCatalogCategory } from './hooks/useCatalogCategory';
import { useSSR } from '../../contexts/ssr-context';
import { useRegion } from '../../hooks/useRegion';
import { usePageSeo } from '../../hooks/usePageSeo';
import { usePrefetchCategory } from '../../hooks/usePrefetchCategory';
import type { CatalogScope } from '../../lib/catalog-query';
import { useListingPricingContext } from '../../hooks/useListingPricingContext';
import { hasSettlementPoint } from '../../lib/locality-point';

export default function CatalogCategory() {
  // Адрес может быть вложенным (/catalog/gostinaia/gotovye-stenki) — категория в последнем сегменте
  const { category: firstSegment, '*': nestedPath } = useParams<{
    category: string;
    '*': string;
  }>();
  const slug = nestedPath?.split('/').filter(Boolean).pop() ?? firstSegment;
  // Одна страница на каталог и комнаты: источник данных выбираем по адресу
  const isRooms = useLocation().pathname.startsWith('/rooms');

  const ssrData = useSSR();
  const { region, locality, locationReady } = useRegion();
  const prefetchCategory = usePrefetchCategory();
  const pricing = useListingPricingContext();
  const { effectiveCategory: category, displayName, seo, notFound } = useCatalogCategory(slug, isRooms);
  usePageSeo(seo);

  const view = pageView({ slug, category, notFound });
  const scope = useMemo<CatalogScope>(
    () => ({
      scope: isRooms ? 'room' : 'category',
      slug: slug ?? '',
      regionId: region?.id,
      localityId: locality?.externalId,
      nearby: hasSettlementPoint(locality),
      pricingKey: pricing.key,
      offer: pricing.offer,
    }),
    [isRooms, slug, region?.id, locality, pricing.key, pricing.offer],
  );

  // Начало клиентского перехода, включая ожидание категории; SSR измеряет от гидрации.
  const timingStart = useMemo(
    () => (typeof window !== 'undefined' ? window.performance.now() : null),
    [isRooms, slug, region?.id, locality?.externalId],
  );
  const ssrListing = ssrData?.category;
  const initial =
    pricing.canUseSsr && ssrListing?.products && ssrListing.productsParams
      ? { params: ssrListing.productsParams, response: ssrListing.products }
      : null;

  // Пока раздел грузится, товары — параллельно: у конечного раздела список возьмёт их из кэша
  const [query] = useUrlCatalogQuery();
  const loading = view === 'loading';
  useEffect(() => {
    if (loading && locationReady && !pricing.authPending) preloadCatalogPage(scope, query);
  }, [loading, locationReady, pricing.authPending, scope, query]);

  if (view === 'notFound') {
    return (
      <div className="min-h-screen bg-white">
        <div className="max-w-[1280px] mx-auto px-4 py-12">
          <h1 className="text-2xl font-bold">Категория не найдена</h1>
        </div>
      </div>
    );
  }

  // Название — только из фрагментного кэша: displayName до ответа — «Каталог» или прежний раздел
  if (view === 'loading') {
    return (
      <CatalogPageSkeleton
        name={slug ? getCategoryFragment(slug)?.name : undefined}
        inCatalog={!isRooms}
      />
    );
  }

  return (
    <CatalogListing
      category={category}
      displayName={displayName}
      scope={scope}
      initial={initial}
      paused={!locationReady || pricing.authPending}
      timingStart={timingStart}
      onPrefetchCategory={prefetchCategory}
    />
  );
}
