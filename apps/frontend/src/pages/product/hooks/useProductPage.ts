import { useEffect, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import useSWR from 'swr';
import { api } from '../../../lib/api';
import type { ProductPagePayload } from '../../../lib/api';
import { useSSR } from '../../../contexts/ssr-context';
import { useAuth } from '../../../hooks/useAuth';
import { STOREFRONT_SESSION_CHANGED } from '../../../lib/session-queue';
import { useLocationParams } from '../../../hooks/useLocationParams';
import { getProductKey } from '../../../utils/ssr-to-swr';
import { isDirectoryUnavailable } from '../../../lib/product-list-search';

export type ProductPageStatus = 'ready' | 'loading' | 'not-found' | 'error';

/** Товар по адресу: с сервера, если он прислал этот же товар, иначе из API; при смене региона — перезапрос */
export function useProductPage(slug: string | undefined) {
  const ssrContext = useSSR();
  const ssr = ssrContext?.product;
  const { params, ready } = useLocationParams();
  // Закрытая цена по ссылке: заголовок X-Private-Price-Context подставляет сам клиент API
  // из ?offer, а здесь он разделяет кэш — обычная карточка не наследует цену предложения
  // (market-docs/pilot-checkout-implementation.md)
  const offer = useSearchParams()[0].get('offer');
  const ssrOffer = ssrContext?.privateOfferContext ?? null;
  const { user, isLoading: authPending } = useAuth();
  const buyer = user?.id ?? null;
  const [sessionRevision, setSessionRevision] = useState(0);
  useEffect(() => {
    if (!offer) return;
    const invalidateOffer = () => setSessionRevision((revision) => revision + 1);
    window.addEventListener(STOREFRONT_SESSION_CHANGED, invalidateOffer);
    return () => window.removeEventListener(STOREFRONT_SESSION_CHANGED, invalidateOffer);
  }, [offer]);
  const matchesBuyer = !offer || (
    !authPending && ssrContext?.authChecked === true && sessionRevision === 0 && buyer === (ssrContext?.user?.id ?? null)
  );

  const ssrPayload: ProductPagePayload | undefined =
    ssr?.product && ssr.product.slug === slug && ssrOffer === offer && matchesBuyer &&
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
    slug && (!offer || !authPending) && (ready || ssrPayload)
      ? `${getProductKey(slug, params)}${offer ? `|offer:${offer}|buyer:${buyer ?? 'guest'}|session:${sessionRevision}` : ''}`
      : null;
  const { data, error, isLoading, isValidating, mutate } = useSWR(key, () => api.products.get(slug!, params), {
    fallbackData: ssrPayload,
    // SSR пункт не знает (он в localStorage): с пунктом ответ сервера перезапрашиваем
    revalidateOnMount: !ssrPayload || Boolean(params.directory_external_id),
    revalidateOnFocus: false,
    dedupingInterval: 60_000,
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
