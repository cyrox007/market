import { useEffect, useRef, useState } from 'react';
import useSWR from 'swr';
import { api, type LocationParams, type Review, type StorefrontReviewSummary } from '../../../lib/api';
import { nextReviewReadOrder } from '../lib/reviewReadOrder';
import type { ReviewsStatus } from './useProductReviews';

type Summary = StorefrontReviewSummary | null;
const NONE: Review[] = [];
const signature = (summary: Summary, available: number | null) =>
  JSON.stringify([summary?.count ?? null, summary?.rating ?? null, summary?.source_count ?? null, available]);

/** The full rating total is not the number of published text rows. Keep
 * read order and available-count confirmation independently of list length. */
export function useUnifiedProductReviews(productId: number, params: LocationParams, enabled: boolean,
  summary: Summary, available: number | null, summaryReadOrder: number) {
  const scope = JSON.stringify([productId, params.region_id ?? null, params.directory_external_id ?? null]);
  const initial = { scope, summary, available, readOrder: summaryReadOrder, invalidatedAt: 0 };
  const [observed, setObserved] = useState(initial);
  let current = observed.scope === scope ? observed : initial;
  if (summaryReadOrder >= current.readOrder && (summaryReadOrder !== current.readOrder
    || signature(summary, available) !== signature(current.summary, current.available))) {
    const changed = signature(summary, available) !== signature(current.summary, current.available);
    current = { ...current, summary, available, readOrder: summaryReadOrder,
      invalidatedAt: changed ? summaryReadOrder : current.invalidatedAt };
  }
  const empty = current.summary?.count === 0 && current.available === 0;
  const { data, error, mutate, isValidating } = useSWR(
    enabled && !empty ? ['/products/reviews/storefront', scope] : null,
    async () => {
      const readOrder = nextReviewReadOrder();
      const response = await api.reviews.list(productId, params);
      return { ...response, readOrder };
    }, { revalidateOnFocus: false, shouldRetryOnError: false, keepPreviousData: false, dedupingInterval: 60_000 });
  const incompatible = data && (data.published_count !== undefined && current.available !== null
    && data.published_count !== current.available || data.review_summary !== undefined && current.summary !== null
    && signature(data.review_summary, data.published_count ?? current.available) !== signature(current.summary, current.available));
  const stale = Boolean(data && (data.readOrder < current.invalidatedAt
    || (incompatible && data.readOrder <= current.readOrder)));
  if (data && !stale && data.readOrder > current.readOrder) {
    current = { ...current, summary: data.review_summary === undefined ? current.summary : data.review_summary,
      available: data.published_count ?? current.available, readOrder: data.readOrder };
  }
  if (current !== observed) setObserved(current);
  const attempted = useRef<string | null>(null);
  useEffect(() => {
    if (!enabled || empty || error || isValidating || (!stale && (data || current.invalidatedAt === 0))) return;
    const token = JSON.stringify([scope, current.invalidatedAt, data?.readOrder]);
    if (attempted.current === token) return;
    attempted.current = token;
    void mutate().catch(() => {});
  }, [scope, enabled, empty, current.invalidatedAt, data, stale, isValidating, error, mutate]);
  const visible = enabled && !empty && !stale ? data : undefined;
  const status: ReviewsStatus = empty || !enabled || visible ? 'ready' : error ? 'error' : 'loading';
  return { reviews: visible?.data ?? NONE, summary: current.summary, available: current.available, status,
    retry: () => { void mutate().catch(() => {}); } };
}
