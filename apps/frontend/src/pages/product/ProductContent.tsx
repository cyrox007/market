import { PRODUCT_CONTAINER, PRODUCT_LAYOUT_GRID } from '../../lib/layout';
import { useState } from 'react';
import { prefersReducedMotion } from '../../lib/motion';
import type { ProductDetail } from '../../lib/api';
import { useAuth } from '../../hooks/useAuth';
import { useLocationParams } from '../../hooks/useLocationParams';
import { useRegion } from '../../hooks/useRegion';
import { useLocalityCommerceHold } from '../../hooks/useLocalityCommerceHold';
import BuyBlock from './components/BuyBlock';
import DeliveryInfo from './components/DeliveryInfo';
import ConformityDocuments from './components/ConformityDocuments';
import Gallery from './components/Gallery';
import InteriorPreparationControl from './components/InteriorPreparationControl';
import PhotoViewer from './components/PhotoViewer';
import OneClickModal from './components/OneClickModal';
import ProductContacts from './components/ProductContacts';
import ProductBreadcrumbs from './components/ProductBreadcrumbs';
import ReviewModal from './components/ReviewModal';
import ReviewsSection from './components/ReviewsSection';
import { useSelectedReviews } from './components/OzonSelectedReviews';
import ProductTabs, { PRODUCT_DETAILS_ID, type ProductTabId } from './components/ProductTabs';
import { ProductRecommendations } from './components/RelatedProducts';
import WishlistCompareButtons from './components/WishlistCompareButtons';
import { useDeliveryQuote } from './hooks/useDeliveryQuote';
import { useProductContacts } from './hooks/useProductContacts';
import { useProductCartActions } from './hooks/useProductCartActions';
import { useProductReviews } from './hooks/useProductReviews';
import { useUnifiedProductReviews } from './hooks/useUnifiedProductReviews';
import { useWriteReview } from './hooks/useWriteReview';
import { useVariantSelection } from './hooks/useVariantSelection';
import { isVariableParent, productOfferImages } from './lib/variants';
import { bundleCheckout } from './lib/bundle';
import { getSpecificationsArray } from './lib/productText';

interface Props {
  product: ProductDetail;
  isRefreshing: boolean;
  reviewReadOrder: number;
}

/** Страница одного товара; на другой товар — новый экземпляр (key), состояние не переносится */
export default function ProductContent({ product, isRefreshing, reviewReadOrder }: Props) {
  const selection = useVariantSelection(product);
  const { selectedVariant } = selection;
  const cart = useProductCartActions({
    product,
    selectedVariant,
    cartAttributes: selection.cartAttributes,
  });
  const { locality, region } = useRegion();
  const city = locality?.name ?? region?.name ?? null;
  const delivery = useDeliveryQuote(product, selectedVariant, cart.quantity);
  const nativeReviews = useProductReviews(product.id, product.reviews_count ?? null, reviewReadOrder);
  const reviewsCount = nativeReviews.confirmedCount;
  const { params: reviewParams } = useLocationParams();
  const contacts = useProductContacts(city);
  const auth = useAuth();
  const review = useWriteReview(auth);
  const writeReview = review.start;

  const [tab, setTab] = useState<ProductTabId>('description');
  // «Купить в 1 клик» открывается и когда товара нет в наличии
  const [oneClickOpen, setOneClickOpen] = useState(false);
  const oneClick = useLocalityCommerceHold();
  // SKU для прямого оформления: у вариативного родителя без выбранного варианта его нет
  const oneClickSku =
    isVariableParent(product) && !selectedVariant ? null : (selectedVariant?.id ?? product.id);
  const externalSummary = oneClickSku === null ? 0
    : selectedVariant ? selectedVariant.selected_reviews_count ?? null
    : product.selected_reviews_count ?? null;
  let incomingUnified = selectedVariant ? selectedVariant.review_summary : product.review_summary;
  const hasUnified = incomingUnified !== undefined;
  const selectedReviews = useSelectedReviews(oneClickSku, !hasUnified && tab === 'reviews', externalSummary, reviewReadOrder);
  const confirmedSubset = (reviewsCount ?? 0) + (externalSummary ?? 0);
  // A newer full native list can invalidate the product's older total.
  // Never reuse an average whose underlying count is no longer confirmed.
  const nativeChanged = hasUnified && reviewsCount !== null && product.reviews_count != null
    && reviewsCount !== product.reviews_count && nativeReviews.confirmedReadOrder > reviewReadOrder;
  if (nativeChanged) {
    if (incomingUnified?.source_count === 0 && externalSummary === 0 && nativeReviews.reviews.length === reviewsCount) {
      const sum = nativeReviews.reviews.reduce((total, row) => total + row.rating, 0);
      incomingUnified = { rating: reviewsCount ? Math.round(sum / reviewsCount * 10) / 10 : null,
        count: reviewsCount, published_count: reviewsCount, source_count: 0, period_start: null, period_end: null };
    } else {
      incomingUnified = null;
    }
  }
  const available = incomingUnified?.published_count ?? (reviewsCount !== null && externalSummary !== null
    ? confirmedSubset : confirmedSubset > 0 ? confirmedSubset : null);
  const combined = useUnifiedProductReviews(oneClickSku ?? product.id, reviewParams, hasUnified && tab === 'reviews',
    incomingUnified ?? null, available, nativeChanged ? nativeReviews.confirmedReadOrder : reviewReadOrder);
  const unified = combined.summary;
  const incomplete = hasUnified && unified?.count == null;
  const visibleReviewsCount = hasUnified ? unified?.count ?? (combined.available !== null && combined.available > 0 ? combined.available : null)
    : selectedReviews.total === null || reviewsCount === null ? null : reviewsCount + selectedReviews.total;
  const reviews = hasUnified && tab === 'reviews' ? combined : nativeReviews;

  // Фото варианта, если они есть; иначе — товара
  const images = productOfferImages(product, selectedVariant);
  const [image, setImage] = useState(0);
  const [viewerOpen, setViewerOpen] = useState(false);
  const [prevVariantId, setPrevVariantId] = useState(selectedVariant?.id);
  if (prevVariantId !== selectedVariant?.id) {
    setPrevVariantId(selectedVariant?.id);
    setImage(0);
  }

  // Наследование делает бэк: у предложения приходит своё описание, иначе родительское,
  // и пустая разметка вроде `<p></p>` своим не считается (market-docs/61).
  // Фолбэк на родителя остаётся страховкой на случай старого ответа в кэше.
  const description = selectedVariant?.description ?? product.description;
  const variantSpecs = getSpecificationsArray(selectedVariant?.specifications);
  const specifications =
    variantSpecs.length > 0
      ? variantSpecs
      : getSpecificationsArray(
          product.specifications,
          (product as { specification_names?: Record<string, string> }).specification_names,
        );

  const goToReviews = () => {
    setTab('reviews');
    document
      .getElementById(PRODUCT_DETAILS_ID)
      ?.scrollIntoView({ behavior: prefersReducedMotion() ? 'auto' : 'smooth', block: 'start' });
  };

  return (
    // overflow-x-clip: «Похожие» выходят за колонку до края экрана, а полоса прокрутки входит в 100vw
    <div className="min-h-screen overflow-x-clip bg-surface">
      <div className={`${PRODUCT_CONTAINER} py-6`}>
        <ProductBreadcrumbs product={product} />

        <div className={`${PRODUCT_LAYOUT_GRID} mb-12`}>
          <div className="min-w-0">
            <Gallery
              images={images}
              productName={product.name ?? 'Товар'}
              selectedIndex={image}
              onSelectIndex={setImage}
              onOpen={(i) => {
                setImage(i);
                setViewerOpen(true);
              }}
            />
            {import.meta.env.VITE_INTERIOR_PREPARATION_PILOT === 'true' && (
              <InteriorPreparationControl
                key={`${oneClickSku ?? 'none'}:${auth.user?.id ?? 'guest'}:${auth.sessionRevision}`}
                skuId={oneClickSku}
                productName={selectedVariant?.name ?? product.name ?? 'Товар'}
                isAuthenticated={auth.isAuthenticated}
                isAuthLoading={auth.isLoading || isRefreshing}
              />
            )}
            <PhotoViewer
              open={viewerOpen}
              images={images}
              productName={product.name ?? 'Товар'}
              index={image}
              onIndexChange={setImage}
              onClose={() => setViewerOpen(false)}
            />
          </div>

          <BuyBlock
            product={product}
            selectedVariant={selectedVariant}
            attributes={selection.attributes}
            onSelectValue={selection.selectValue}
            disabled={isRefreshing}
            city={city}
            cart={cart}
            onGoToReviews={goToReviews}
            nativeReviewsCount={reviewsCount}
            visibleReviewsCount={visibleReviewsCount}
            incompleteReviewsCount={incomplete}
            visibleRating={hasUnified ? unified?.rating ?? null : undefined}
            onOneClick={() => { oneClick.acquire(); setOneClickOpen(true); }}
            delivery={<DeliveryInfo city={city} {...delivery} />}
            titleActions={
              <WishlistCompareButtons product={product} selectedVariant={selectedVariant} />
            }
          />
        </div>

        <ProductTabs
          activeTab={tab}
          onTabChange={setTab}
          description={description}
          specifications={specifications}
          reviewsCount={visibleReviewsCount}
          incompleteReviewsCount={incomplete}
          reviews={
            <ReviewsSection
              key={oneClickSku ?? 'none'}
              rating={hasUnified ? unified?.rating ?? null : product.rating ?? 0}
              count={hasUnified ? visibleReviewsCount : reviewsCount}
              incompleteReviewsCount={incomplete}
              unifiedSummary={hasUnified ? unified : undefined}
              reviews={reviews.reviews}
              status={reviews.status}
              onWriteReview={writeReview}
              onRetry={reviews.retry}
              externalProductId={hasUnified ? null : oneClickSku}
              selection={hasUnified ? undefined : selectedReviews}
            />
          }
        />

        <ConformityDocuments key={oneClickSku ?? 'none'} productId={oneClickSku} />

        <ProductContacts contacts={contacts} />

        <OneClickModal
          open={oneClickOpen}
          onClose={() => { setOneClickOpen(false); oneClick.release(); }}
          productId={oneClickSku}
          quantity={Math.max(1, cart.quantity)}
          bundle={bundleCheckout(product, selectedVariant)}
        />

        {auth.user && (
          <ReviewModal
            open={review.open}
            onClose={review.close}
            productId={product.id}
            authorName={auth.user.name}
          />
        )}

        <div className="space-y-16">
          <ProductRecommendations productId={product.id} />
        </div>
      </div>
    </div>
  );
}
