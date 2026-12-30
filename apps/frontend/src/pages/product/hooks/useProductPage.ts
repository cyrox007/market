import { useMemo } from 'react';
import { useLocation, useSearchParams } from 'react-router-dom';
import useSWR from 'swr';
import { api } from '../../../lib/api';
import type { Product, ProductPagePayload } from '../../../lib/api';
import { useSSR } from '../../../contexts/ssr-context';
import { useAuth } from '../../../hooks/useAuth';
import { useLocationParams } from '../../../hooks/useLocationParams';
import { getProductKey, getProductRelatedKey } from '../../../utils/ssr-to-swr';
import { isDirectoryUnavailable, PRODUCT_CORE_PARAMS } from '../../../lib/product-list-search';
import { nextReviewReadOrder } from '../lib/reviewReadOrder';

export type ProductPageStatus = 'ready' | 'loading' | 'not-found' | 'error';

const PRODUCT_DEDUPING_INTERVAL_MS = 60_000;

const NO_RELATED: Product[] = [];
const normalizeOffer = (value: string | null | undefined) => value && /^\d+$/.test(value) ? value : null;

function useProductPricingContext() {
  const offer = normalizeOffer(useSearchParams()[0].get('offer'));
  const { user, isLoading: authPending, sessionRevision } = useAuth();
  const buyer = user?.id ?? null;
  const pricingKey = `|pricing:${JSON.stringify([offer, buyer, sessionRevision])}`;
  return { offer, buyer, sessionRevision, authPending, pricingKey };
}

/** Товар по адресу: с сервера, если он прислал этот же товар, иначе из API; при смене региона — перезапрос */
export function useProductPage(slug: string | undefined) {
  const ssrContext = useSSR();
  const ssr = ssrContext?.product;
  const { params, ready } = useLocationParams();
  const { offer, buyer, sessionRevision, authPending, pricingKey } = useProductPricingContext();
  const ssrOffer = normalizeOffer(ssrContext?.privateOfferContext);
  // Normal product prices may also depend on the buyer (registered/user/group rules).
  const matchesBuyer = !authPending && ssrContext?.authChecked === true &&
    sessionRevision === 0 && buyer === (ssrContext.user?.id ?? null);
  const navigationKey = useLocation().key;
  const snapshotReceivedAt = ssrContext?.productSnapshotReceivedAt;
  const snapshotIsFresh = useMemo(
    () => snapshotReceivedAt === undefined || Date.now() - snapshotReceivedAt < PRODUCT_DEDUPING_INTERVAL_MS,
    [snapshotReceivedAt, navigationKey, params.region_id, params.directory_external_id],
  );

  const matchesSnapshot = ssrOffer === offer && matchesBuyer && snapshotIsFresh &&
    !params.directory_external_id && params.region_id === ssrContext?.region?.id;
  const ssrMissing = Boolean(matchesSnapshot && slug && ssrContext?.productNotFoundSlug === slug);
  const ssrPayload: (ProductPagePayload & { reviewReadOrder: number }) | undefined =
    ssr?.product && ssr.product.slug === slug && matchesSnapshot
      ? { product: ssr.product, variant_info: ssr.variant_info, reviewReadOrder: 0 }
      : undefined;

  const coreParams = { ...params, ...PRODUCT_CORE_PARAMS };
  // No request while the saved location or the pricing context is unsettled.
  const key = slug && !ssrMissing && !authPending && (ready || ssrPayload)
    ? getProductKey(slug, coreParams) + pricingKey
    : null;
  const { data, error, isLoading, isValidating, mutate } = useSWR(key, async () => {
    const reviewReadOrder = nextReviewReadOrder();
    const payload = await (offer ? api.products.get(slug!, coreParams, offer) : api.products.get(slug!, coreParams));
    return { ...payload, reviewReadOrder };
  }, {
    fallbackData: ssrPayload,
    // SSR пункт не знает (он в localStorage): с пунктом ответ сервера перезапрашиваем
    revalidateOnMount: !ssrPayload || Boolean(params.directory_external_id),
    revalidateOnFocus: false,
    dedupingInterval: PRODUCT_DEDUPING_INTERVAL_MS,
    // С закрытой ценой прошлый ответ не держим: иначе при смене предложения на экране
    // на мгновение останется цена другого контекста
    keepPreviousData: false,
    shouldRetryOnError: false,
  });

  // The location is part of the key. Do not also mutate: the region event fires
  // before the new key renders and would refetch the previous location.
  const isRefreshing = Boolean(key && isValidating && !ssrPayload);

  const product = data?.product && data.product.slug === slug ? data.product : null;

  let status: ProductPageStatus;
  if (ssrMissing) status = 'not-found';
  else if (isDirectoryUnavailable(error)) status = 'error';
  else if (product) status = 'ready';
  else if (error) status = error.status === 404 ? 'not-found' : 'error';
  else if (isLoading || data === undefined || (data.product && data.product.slug !== slug))
    status = 'loading';
  else status = 'not-found';

  return { product, reviewReadOrder: data?.reviewReadOrder ?? 0, status, isRefreshing, directoryUnavailable: isDirectoryUnavailable(error), retry: () => mutate() };
}

/** Start when the core product exposes its ID; this request does not gate the page. */
export function useProductRelated(productId: number) {
  const { params, ready } = useLocationParams();
  const { offer, authPending, pricingKey } = useProductPricingContext();
  const key = ready && !authPending ? getProductRelatedKey(productId, params) + pricingKey : null;
  const { data, error, mutate } = useSWR(
    key,
    () => api.products.related(productId, params, offer),
    { keepPreviousData: false, revalidateOnFocus: false, shouldRetryOnError: false, dedupingInterval: PRODUCT_DEDUPING_INTERVAL_MS },
  );
  return {
    items: data?.data ?? NO_RELATED,
    pending: !data && !error,
    error: !data && Boolean(error),
    retry: () => mutate(),
  };
}
