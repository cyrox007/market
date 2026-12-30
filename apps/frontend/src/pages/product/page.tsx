import { useLayoutEffect, useRef } from 'react';
import { useParams } from 'react-router-dom';
import { usePageSeo } from '../../hooks/usePageSeo';
import { useListingScrollRestoration } from '../../lib/catalog-listing/historyRestoration';
import ProductContent from './ProductContent';
import {
  ProductLoadError,
  ProductNotFound,
  ProductPageSkeleton,
} from './components/ProductPageStates';
import { useProductPage } from './hooks/useProductPage';

export default function ProductPage() {
  const { slug } = useParams<{ slug: string }>();
  const { product, reviewReadOrder, status, isRefreshing, retry, directoryUnavailable } = useProductPage(slug);
  useListingScrollRestoration(status !== 'loading', 'product');
  const containerRef = useRef<HTMLDivElement>(null);
  const previousLayout = useRef<{ slug: string; width: number; height: number } | null>(null);
  useLayoutEffect(() => {
    const container = containerRef.current;
    if (!container) {
      previousLayout.current = null;
      return;
    }
    const previous = previousLayout.current;
    container.style.minBlockSize = status === 'loading' && previous && previous.slug === slug &&
      previous.width === window.innerWidth ? `${previous.height}px` : '';
    if (status !== 'ready' || !slug) {
      if (status !== 'loading' || previous?.slug !== slug) previousLayout.current = null;
      return;
    }

    // Only keep geometry when the pricing context invalidates this exact product.
    // The old product (including the price and buy controls) is unmounted as usual.
    const saveLayout = () => {
      previousLayout.current = { slug, width: window.innerWidth, height: container.getBoundingClientRect().height };
    };
    saveLayout();
    if (typeof ResizeObserver === 'undefined') return;
    const observer = new ResizeObserver(saveLayout);
    observer.observe(container);
    return () => observer.disconnect();
  }, [slug, status]);

  // canonical без ?variant, если бэк его не прислал; эффект — только в браузере
  const seo = product?.seo;
  usePageSeo(
    seo && {
      ...seo,
      canonical_url:
        seo.canonical_url ??
        (typeof window !== 'undefined'
          ? `${window.location.origin}/product/${product.slug}`
          : null),
    },
  );

  if (status === 'not-found') return <ProductNotFound />;
  if (status === 'error') return <ProductLoadError onRetry={() => void retry().catch(() => {})} directoryUnavailable={directoryUnavailable} />;
  return (
    <div ref={containerRef}>
      {product ? (
        <ProductContent key={product.slug} product={product} reviewReadOrder={reviewReadOrder} isRefreshing={isRefreshing} />
      ) : (
        <ProductPageSkeleton />
      )}
    </div>
  );
}
