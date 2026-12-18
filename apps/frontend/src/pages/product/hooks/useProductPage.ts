import { useMemo } from 'react';
import { useLocation, useSearchParams } from 'react-router-dom';
import useSWR from 'swr';
import { api } from '../../../lib/api';
import type { ProductPagePayload } from '../../../lib/api';
import { useSSR } from '../../../contexts/ssr-context';
import { useAuth } from '../../../hooks/useAuth';
import { useLocationParams } from '../../../hooks/useLocationParams';
import { getProductKey } from '../../../utils/ssr-to-swr';
import { isDirectoryUnavailable } from '../../../lib/product-list-search';

export type ProductPageStatus = 'ready' | 'loading' | 'not-found' | 'error';

const PRODUCT_DEDUPING_INTERVAL_MS = 60_000;

/** Товар по адресу: с сервера, если он прислал этот же товар, иначе из API; при смене региона — перезапрос */
export function useProductPage(slug: string | undefined) {
  const ssrContext = useSSR();
  const ssr = ssrContext?.product;
  const { params, ready } = useLocationParams();
  // Один и тот же ID закрытого предложения используется в ключе и в заголовке запроса.
  const rawOffer = useSearchParams()[0].get('offer');
  const offer = rawOffer && /^\d+$/.test(rawOffer) ? rawOffer : null;
  const rawSsrOffer = ssrContext?.privateOfferContext;
  const ssrOffer = rawSsrOffer && /^\d+$/.test(rawSsrOffer) ? rawSsrOffer : null;
  const { user, isLoading: authPending, sessionRevision } = useAuth();
  const buyer = user?.id ?? null;
  // Normal product prices may also depend on the buyer (registered/user/group rules).
  const matchesBuyer = !authPending && ssrContext?.authChecked === true &&
    sessionRevision === 0 && buyer === (ssrContext.user?.id ?? null);
  const navigationKey = useLocation().key;
  const snapshotReceivedAt = ssrContext?.productSnapshotReceivedAt;
  const snapshotIsFresh = useMemo(
    () => snapshotReceivedAt === undefined || Date.now() - snapshotReceivedAt < PRODUCT_DEDUPING_INTERVAL_MS,
    [snapshotReceivedAt, navigationKey, params.region_id, params.directory_external_id],
  );

  const ssrPayload: ProductPagePayload | undefined =
    ssr?.product && ssr.product.slug === slug && ssrOffer === offer && matchesBuyer && snapshotIsFresh &&
      !params.directory_external_id && params.region_id === ssrContext?.region?.id
      ? {
          product: ssr.product,
          variant_info: ssr.variant_info,
          bundle: ssr.bundle,
          related: ssr.related,
        }
      : undefined;

  // Без SSR ждём сохранённый пункт, иначе первый запрос уйдёт без него (market-docs/44)
  const key =
    slug && !authPending && (ready || ssrPayload)
      ? `${getProductKey(slug, params)}|pricing:${JSON.stringify([offer, buyer, sessionRevision])}`
      : null;
  const { data, error, isLoading, isValidating, mutate } = useSWR(key, () =>
    offer ? api.products.get(slug!, params, offer) : api.products.get(slug!, params), {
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
  if (isDirectoryUnavailable(error)) status = 'error';
  else if (product) status = 'ready';
  else if (error) status = error.status === 404 ? 'not-found' : 'error';
  else if (isLoading || data === undefined || (data.product && data.product.slug !== slug))
    status = 'loading';
  else status = 'not-found';

  const related = Array.isArray(data?.related?.data) && product ? data.related.data : [];

  return { product, status, related, isRefreshing, directoryUnavailable: isDirectoryUnavailable(error), retry: () => mutate() };
}
