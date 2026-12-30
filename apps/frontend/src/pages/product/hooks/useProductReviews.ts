import { useEffect, useRef, useState } from 'react';
import useSWR from 'swr';
import { api, type Review } from '../../../lib/api';
import { useSSR } from '../../../contexts/ssr-context';
import { useLocationParams } from '../../../hooks/useLocationParams';
import { nextReviewReadOrder } from '../lib/reviewReadOrder';

export type ReviewsStatus = 'ready' | 'loading' | 'error';

const NONE: Review[] = [];

type NativeConfirmation = {
  scope: string;
  count: number | null;
  readOrder: number;
  // A known count transition invalidates earlier lists even if the count later
  // returns to its old value. An unknown count must not invalidate anything.
  invalidatedAt: number;
  useInitialSSR: boolean;
};

/** Approved native reviews, the entire (not paginated) list. Keep the valid
 * SSR seed, but never display it after a newer incompatible product summary. */
export function useProductReviews(productId: number, count: number | null, summaryReadOrder = 0) {
  const ssrContext = useSSR();
  const ssr = ssrContext?.productReviews;
  const { params } = useLocationParams();
  const scope = JSON.stringify([productId, params.region_id ?? null, params.directory_external_id ?? null]);
  const initial: NativeConfirmation = {
    scope, count, readOrder: summaryReadOrder, invalidatedAt: 0,
    useInitialSSR: summaryReadOrder === 0,
  };
  const [observed, setObserved] = useState(initial);
  let current = observed.scope === scope ? observed : initial;
  if (count !== null && (current.count === null || summaryReadOrder >= current.readOrder)
      && (count !== current.count || summaryReadOrder !== current.readOrder)) {
    const changed = current.count !== null && count !== current.count;
    current = {
      ...current, count, readOrder: summaryReadOrder,
      invalidatedAt: changed ? summaryReadOrder : current.invalidatedAt,
      useInitialSSR: current.useInitialSSR && !changed,
    };
  }
  // The PDP itself only accepts SSR in this exact location. Never reuse
  // an initial review seed for a later SKU or location's fresh core payload.
  const fallback = current.useInitialSSR && current.count !== 0 && ssr?.productId === productId
    && params.region_id === ssrContext?.region?.id && !params.directory_external_id
    ? { data: ssr.data, readOrder: 0 } : undefined;
  const { data, error, mutate, isValidating } = useSWR(
    current.count === 0 ? null : [`/products/${productId}/reviews`, scope],
    async () => {
      const readOrder = nextReviewReadOrder();
      const response = await api.reviews.list(productId);
      return { data: response.data, readOrder };
    },
    {
      fallbackData: fallback,
      revalidateOnMount: !fallback,
      revalidateOnFocus: false,
      keepPreviousData: false,
      shouldRetryOnError: false,
      dedupingInterval: 60_000,
    },
  );

  const stale = Boolean(data && (
    data.readOrder < current.invalidatedAt ||
    (current.count !== null && data.data.length !== current.count && data.readOrder <= current.readOrder)
  ));
  // The native endpoint returns every approved review, not a page. A newer
  // successful read is also an authoritative count (including zero). Keep
  // that confirmation when the key is disabled or a later summary is unknown.
  if (data && !stale && (current.count === null || data.readOrder > current.readOrder)) {
    current = {
      ...current, count: data.data.length, readOrder: data.readOrder,
      useInitialSSR: current.useInitialSSR && data.readOrder === 0,
    };
  }
  if (current !== observed) setObserved(current);

  const attempted = useRef<string | null>(null);
  useEffect(() => {
    // Removing fallbackData after a count transition does not remount SWR.
    // Revalidate once for that incompatible snapshot; no infinite retry if
    // the endpoint now reports a legitimately newer (different-sized) list.
    if (current.count === 0 || isValidating || error || (!stale && (data || current.invalidatedAt === 0))) return;
    const token = JSON.stringify([scope, current.readOrder, current.count, data?.readOrder]);
    if (attempted.current === token) return;
    attempted.current = token;
    void mutate().catch(() => {});
  }, [scope, current.readOrder, current.count, current.invalidatedAt, data, stale, isValidating, error, mutate]);

  const visible = current.count === 0 || stale ? undefined : data;
  const reviews = visible?.data ?? NONE;
  const confirmedCount = current.count ?? visible?.data.length ?? null;
  const status: ReviewsStatus = current.count === 0 || visible ? 'ready' : error ? 'error' : 'loading';
  return { reviews, confirmedCount, confirmedReadOrder: current.readOrder, status, retry: () => { void mutate().catch(() => {}); } };
}
