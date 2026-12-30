import { act, renderHook, waitFor } from '@testing-library/react';
import { type ReactNode } from 'react';
import { SWRConfig } from 'swr';
import { describe, expect, it, vi } from 'vitest';
import { deferred } from '../../../test/deferred';
import { nextReviewReadOrder } from '../lib/reviewReadOrder';
import { useUnifiedProductReviews } from './useUnifiedProductReviews';
import type { Review, StorefrontReviewSummary } from '../../../lib/api';

const list = vi.fn();
vi.mock('../../../lib/api', () => ({ api: { reviews: { list: (...args: unknown[]) => list(...args) } } }));
const wrapper = ({ children }: { children: ReactNode }) => (
  <SWRConfig value={{ provider: () => new Map(), dedupingInterval: 0 }}>{children}</SWRConfig>
);
const r: Review = { id: -1, rating: 5, comment: 'Published text', created_at: '2026-01-02T00:00:00Z' };
const withdrawn = { ...r, id: -2, comment: 'Withdrawn' };
const summary = (published: number): StorefrontReviewSummary => ({
  rating: 4.1, count: 10, source_count: 10, published_count: published, period_start: '2026-01-01', period_end: '2026-12-29',
});
const response = (reviews: Review[], published: number) => ({ data: reviews, review_summary: summary(published), published_count: published });

describe('unified actual ratings and published list', () => {
  it('withdrawal with unchanged full rating count invalidates the older in-flight list, retries once and preserves aggregate', async () => {
    list.mockReset();
    const old = deferred<ReturnType<typeof response>>();
    const fresh = deferred<ReturnType<typeof response>>();
    list.mockReturnValueOnce(old.promise).mockReturnValueOnce(fresh.promise);
    const { result, rerender } = renderHook(({ published, order }) =>
      useUnifiedProductReviews(7, { region_id: 1 }, true, summary(published), published, order),
    { wrapper, initialProps: { published: 2, order: nextReviewReadOrder() } });
    await waitFor(() => expect(list).toHaveBeenCalledTimes(1));
    rerender({ published: 1, order: nextReviewReadOrder() });
    await act(async () => old.resolve(response([withdrawn, r], 2)));
    expect(result.current.reviews).toEqual([]);
    await waitFor(() => expect(list).toHaveBeenCalledTimes(2));
    await act(async () => fresh.resolve(response([r], 1)));
    expect(result.current).toMatchObject({ reviews: [r], available: 1, summary: { count: 10 }, status: 'ready' });
  });

  it('scope switch and 503 do not bring back withdrawn text; retry returns authoritative unknown total', async () => {
    list.mockReset();
    const old = deferred<ReturnType<typeof response>>();
    list.mockReturnValueOnce(old.promise).mockRejectedValueOnce(new Error('503'))
      .mockResolvedValueOnce({ data: [r], review_summary: null, published_count: 2 });
    const { result, rerender } = renderHook(({ id, region, order }) =>
      useUnifiedProductReviews(id, { region_id: region }, true, null, 2, order),
    { wrapper, initialProps: { id: 7, region: 1, order: nextReviewReadOrder() } });
    await waitFor(() => expect(list).toHaveBeenCalledTimes(1));
    rerender({ id: 8, region: 2, order: nextReviewReadOrder() });
    await waitFor(() => expect(result.current.status).toBe('error'));
    await act(async () => old.resolve(response([withdrawn, r], 2)));
    expect(result.current.reviews).toEqual([]);
    act(() => result.current.retry());
    await waitFor(() => expect(result.current).toMatchObject({ reviews: [r], available: 2, summary: null, status: 'ready' }));
    expect(list).toHaveBeenCalledTimes(3);
  });
});
