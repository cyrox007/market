import { STOREFRONT_CONTAINER, STOREFRONT_GRID } from '../../../lib/layout';
import ProductCardSkeleton from '../../../components/ui/ProductCardSkeleton';
import CategoryBreadcrumbs from '../../../components/catalog/CategoryBreadcrumbs';

const BAR = 'animate-pulse rounded bg-surface-grey motion-reduce:animate-none';

/** Раздел ещё не загружен: лендинг это или список — неизвестно, поэтому нейтральная заглушка */
export default function CatalogPageSkeleton({
  name,
  inCatalog = true,
}: {
  name?: string;
  inCatalog?: boolean;
}) {
  return (
    <main className="bg-surface" aria-busy>
      <div
        className={`${STOREFRONT_CONTAINER} pb-16 pt-6 max-md:pb-12 max-md:pt-5 max-vsm:pb-10 max-vsm:pt-4`}
      >
        {name ? (
          <CategoryBreadcrumbs name={name} inCatalog={inCatalog} />
        ) : (
          <div className={`${BAR} h-4 w-56 max-vsm:h-3.5`} />
        )}
        {name ? (
          <h1 className="mt-7 text-24 font-bold text-ink max-md:sr-only">
            {name}
          </h1>
        ) : (
          <div className={`${BAR} mt-7 h-7 w-64 max-md:hidden`} />
        )}
        <div className={`${STOREFRONT_GRID} mt-8 max-md:mt-6`}>
          {Array.from({ length: 8 }, (_, i) => (
            <ProductCardSkeleton key={i} />
          ))}
        </div>
      </div>
    </main>
  );
}
