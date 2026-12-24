import type { Product } from '../../lib/api';
import { CATALOG_PER_PAGE } from '../../lib/catalog-query';
import { cn } from '../../lib/cn';
import { STOREFRONT_GRID } from '../../lib/layout';
import ProductCardConnected from '../ui/ProductCardConnected';
import ProductCardSkeleton from '../ui/ProductCardSkeleton';

interface ProductGridProps {
  products: Product[];
  productPages?: ReadonlyMap<number, number>;
  isLoading: boolean;
  isLoadingMore: boolean;
  /** На экране прежний список, новый грузится */
  isRefreshing: boolean;
  availabilityUnconfirmed?: boolean;
}

const skeletons = (count: number) =>
  Array.from({ length: count }, (_, i) => <ProductCardSkeleton key={`skeleton-${i}`} />);

export default function ProductGrid({
  products,
  productPages,
  isLoading,
  isLoadingMore,
  isRefreshing,
  availabilityUnconfirmed,
}: ProductGridProps) {
  if (isLoading) {
    return (
      <div className={STOREFRONT_GRID} aria-busy>
        {skeletons(CATALOG_PER_PAGE)}
      </div>
    );
  }
  return (
    <div
      className={cn(STOREFRONT_GRID, 'transition-opacity', isRefreshing && 'opacity-60')}
      aria-busy={isRefreshing || isLoadingMore || undefined}
      data-product-shop
    >
      {products.map((product, index) => (
        <ProductCardConnected key={product.id} product={product} listingPage={productPages?.get(product.id)} priority={index < 4} availabilityUnconfirmed={availabilityUnconfirmed} />
      ))}
      {isLoadingMore && skeletons(4)}
    </div>
  );
}
