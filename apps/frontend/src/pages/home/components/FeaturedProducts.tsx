import { useEffect, useState } from 'react';
import useSWR from 'swr';
import { api } from '../../../lib/api';
import { useSSR } from '../../../contexts/ssr-context';
import ProductCardConnected from '../../../components/ui/ProductCardConnected';
import ProductCardSkeleton from '../../../components/ui/ProductCardSkeleton';
import { useLocationParams } from '../../../hooks/useLocationParams';
import { getHomeProductsKey } from '../../../utils/ssr-to-swr';
import { cn } from '../../../lib/cn';
import { STOREFRONT_CONTAINER } from '../../../lib/layout';
import EmptyState from '../../../components/catalog/EmptyState';
import Button from '../../../components/ui/primitives/Button';
import { isDirectoryUnavailable } from '../../../lib/product-list-search';

const DEFAULT_PLACEHOLDER_COUNT = 8;
const GRID = 'grid grid-cols-4 max-[1239.98px]:grid-cols-3 max-sm:grid-cols-2 max-vsm:grid-cols-1 gap-4';

export default function FeaturedProducts() {
  const [interactive, setInteractive] = useState(false);
  useEffect(() => setInteractive(true), []);
  const ssrData = useSSR();
  const initialFeaturedProducts = ssrData?.home?.featuredProducts;

  const { params, ready } = useLocationParams();
  const fromServer =
    initialFeaturedProducts !== undefined &&
    !params.directory_external_id &&
    params.region_id === ssrData?.region?.id;

  // SSR не знает пункт покупателя: с пунктом ответ сервера перезапрашиваем
  const { data: featuredProductsData, isLoading: isLoadingFeatured, error, mutate, isValidating } = useSWR(
    ready || fromServer
      ? getHomeProductsKey('featured', params.region_id, params.directory_external_id)
      : null,
    () => api.products.featured(params),
    {
      fallbackData: fromServer ? { data: initialFeaturedProducts } : undefined,
      revalidateOnMount: !fromServer || Boolean(params.directory_external_id),
      revalidateIfStale: true,
      shouldRetryOnError: false,
    },
  );

  const featuredProducts = featuredProductsData?.data || [];
  const isLoading = !featuredProductsData && (!ready || isLoadingFeatured);
  // Пункт получения переупорядочивает ту же подборку. Пока цены и остатки
  // уточняются, используем из снимка только число карточек (включая пустой список).
  const placeholderCount = initialFeaturedProducts?.length ?? DEFAULT_PLACEHOLDER_COUNT;

  if (error) {
    return <section className={cn(STOREFRONT_CONTAINER, 'py-8')} role="alert">
      <EmptyState title={isDirectoryUnavailable(error) ? 'Не удалось уточнить наличие для вашего города' : 'Не удалось загрузить подборку'}
        action={<Button isLoading={isValidating} onClick={() => void mutate().catch(() => {})}>Попробовать снова</Button>} />
    </section>;
  }

  return (
    <section className="py-8 md:py-16" aria-busy={isLoading || undefined}>
      <div className={STOREFRONT_CONTAINER}>
        {(isLoading ? placeholderCount > 0 : featuredProducts.length > 0) && (
          <>
            <h2 className="mb-4 font-display text-32 vsm:text-24 font-bold text-ink">
              Хит продаж
            </h2>
            <div className={GRID} data-product-shop={isLoading ? undefined : true}>
              {isLoading
                ? Array.from({ length: placeholderCount }, (_, i) => <ProductCardSkeleton key={i} />)
                : featuredProducts.map((product) => (
                    <fieldset key={product.id} disabled={!interactive} className="contents">
                      <ProductCardConnected product={product} />
                    </fieldset>
                  ))}
            </div>
          </>
        )}
      </div>
    </section>
  );
}
