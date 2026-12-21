import { useParams } from 'react-router-dom';
import useSWR from 'swr';
import EmptyState from '../../components/catalog/EmptyState';
import ProductGrid from '../../components/catalog/ProductGrid';
import Button from '../../components/ui/primitives/Button';
import { api } from '../../lib/api';
import { STOREFRONT_CONTAINER } from '../../lib/layout';
import { useRegion } from '../../hooks/useRegion';
import { usePageSeo } from '../../hooks/usePageSeo';
import { buildTitle } from '../../constants/seo';
import CatalogHeader from '../catalog-category/listing/CatalogHeader';
import { isDirectoryUnavailable } from '../../lib/product-list-search';

const COLLECTION_TITLE_FALLBACK: Record<string, string> = {
  new: 'Новинки',
  featured: 'Популярное',
  sale: 'Акции',
  recommended: 'Рекомендуем к покупке',
};

export default function CollectionPage() {
  const { slug = '' } = useParams<{ slug: string }>();
  const { region, getRegionId, locality, locationReady } = useRegion();
  const regionId = getRegionId();

  const { data, error, isLoading, isValidating, mutate } = useSWR(
    slug && locationReady !== false ? [`/api/products/collections/${slug}`, regionId, locality?.externalId] : null,
    () => api.products.collection(slug, locality?.externalId ? { region_id: regionId ?? undefined, directory_external_id: locality.externalId } : regionId ? { region_id: regionId } : undefined),
    { revalidateOnFocus: false, shouldRetryOnError: false },
  );

  const title = data?.collection?.name ?? COLLECTION_TITLE_FALLBACK[slug] ?? 'Подборка';
  const notFound = !slug || error?.status === 404;
  const products = (data?.data ?? []).filter((product) => product.is_visible_in_region !== false);

  usePageSeo({
    title: buildTitle(notFound ? 'Подборка не найдена' : title),
    description: 'Подборки мебели в интернет-магазине Светофор-Мебель.',
    image: '/logo.png',
    robots: notFound ? 'noindex, follow' : 'index, follow',
    open_graph_title: buildTitle(title),
    locale: 'ru_RU',
  });

  const catalogLink = <Button to="/catalog" shape="rounded">Перейти в каталог</Button>;

  return (
    <div className={`${STOREFRONT_CONTAINER} pb-16 pt-6 max-md:pb-12 max-vsm:pb-10 max-vsm:pt-4`}>
      <CatalogHeader category={null} title={title} total={data && !error ? products.length : null} showMobileTitle />
      <div className="mt-6">
        {notFound ? (
          <EmptyState title="Подборка не найдена" action={catalogLink} />
        ) : error ? (
          <EmptyState
            title={isDirectoryUnavailable(error) ? "Не удалось уточнить наличие для вашего города" : "Не удалось загрузить подборку"}
            action={
              <Button shape="rounded" isLoading={isValidating} onClick={() => void mutate()}>
                Попробовать снова
              </Button>
            }
          />
        ) : isLoading || !data || products.length ? (
          <>
            {data && region?.name && <p className="mb-4 text-14 text-ink-secondary">{region.name}</p>}
            <ProductGrid products={products} isLoading={!data} isLoadingMore={false} isRefreshing={isValidating && !!data} />
          </>
        ) : (
          <EmptyState title="В этой подборке пока нет товаров" action={catalogLink} />
        )}
      </div>
    </div>
  );
}
