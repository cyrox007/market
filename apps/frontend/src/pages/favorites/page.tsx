import ProductGrid from '../../components/catalog/ProductGrid';
import ProductCollection from '../../components/catalog/ProductCollection';
import { useProductCollection } from '../../hooks/useProductCollection';

export default function Favorites() {
  const {
    wishlistData,
    wishlistError,
    wishlistProductIds,
    clear,
    clearing,
    clearError,
    mutateWishlist,
  } = useProductCollection('favorites');
  const products = (wishlistData?.data ?? []).flatMap((item) =>
    item.product ? [item.product] : [],
  );

  return (
    <ProductCollection
      kind="favorites"
      count={wishlistProductIds.length}
      empty={!!wishlistData && !wishlistError && !wishlistProductIds.length}
      action={
        wishlistProductIds.length > 0 && (
          <button
            type="button"
            className="text-14 text-ink-secondary hover:text-brand-green"
            disabled={clearing}
            onClick={clear}
          >
            Удалить все товары
          </button>
        )
      }
    >
      {clearError && <p role="alert">{clearError}</p>}
      {wishlistError && (
        <p role="alert">
          Не удалось загрузить избранное.{' '}
          <button onClick={() => void mutateWishlist()} className="underline">
            Повторить
          </button>
        </p>
      )}
      <ProductGrid
        products={products}
        isLoading={!wishlistError && !wishlistData}
        isLoadingMore={false}
        isRefreshing={false}
      />
    </ProductCollection>
  );
}
