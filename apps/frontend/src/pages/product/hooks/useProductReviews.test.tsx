import { act, renderHook, waitFor } from '@testing-library/react';
import type { ReactNode } from 'react';
import { SWRConfig } from 'swr';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { useProductReviews } from './useProductReviews';
import { nextReviewReadOrder } from '../lib/reviewReadOrder';
import { deferred } from '../../../test/deferred';

const list = vi.fn();
let ssr: unknown = null;
let regionId: number | undefined;
vi.mock('../../../hooks/useLocationParams', () => ({ useLocationParams: () => ({ params: { region_id: regionId }, ready: true }) }));

vi.mock('../../../lib/api', () => ({ api: { reviews: { list: (id: number) => list(id) } } }));
vi.mock('../../../contexts/ssr-context', () => ({ useSSR: () => ssr }));

const wrapper = ({ children }: { children: ReactNode }) => (
  <SWRConfig value={{ provider: () => new Map(), dedupingInterval: 0 }}>{children}</SWRConfig>
);
const r = { id: 1, name: 'Анна', rating: 5, comment: 'Хорошо', created_at: '1 May 2026' };

const removed = { ...r, id: 2, comment: 'Снятый отзыв' };

describe('useProductReviews', () => {
  beforeEach(() => {
    ssr = null;
    regionId = undefined;
    list.mockReset().mockResolvedValue({ data: [r] });
  });

  it('отзывов нет — не запрашивает', () => {
    const { result } = renderHook(() => useProductReviews(7, 0), { wrapper });
    expect(list).not.toHaveBeenCalled();
    expect(result.current).toMatchObject({ reviews: [], status: 'ready' });
  });

  it('грузит список товара', async () => {
    const { result } = renderHook(() => useProductReviews(7, 1), { wrapper });
    expect(result.current.status).toBe('loading');
    await waitFor(() => expect(result.current.status).toBe('ready'));
    expect(list).toHaveBeenCalledWith(7);
    expect(result.current.reviews).toEqual([r]);
  });

  it('отзывы с сервера (SSR) этого товара — сразу, без запроса', () => {
    ssr = { productReviews: { productId: 7, data: [r] } };
    const { result } = renderHook(() => useProductReviews(7, 1), { wrapper });
    expect(result.current).toMatchObject({ reviews: [r], status: 'ready' });
    expect(list).not.toHaveBeenCalled();
  });

  it('свежий подтверждённый ноль скрывает старый SSR отзыв без запроса', () => {
    ssr = { productReviews: { productId: 7, data: [r] } };
    const { result, rerender } = renderHook(({count}) => useProductReviews(7, count), { wrapper, initialProps: {count:1} });
    expect(result.current.reviews).toEqual([r]);
    rerender({count:0});
    expect(result.current).toMatchObject({reviews:[],status:'ready'});
    expect(list).not.toHaveBeenCalled();
  });

  it('SSR другого товара не подставляет', async () => {
    ssr = { productReviews: { productId: 8, data: [] } };
    const { result } = renderHook(() => useProductReviews(7, 1), { wrapper });
    await waitFor(() => expect(result.current.reviews).toEqual([r]));
  });

  it('2→1: немедленно скрывает устаревший SSR, обновляет ровно один раз и сохраняет свежий список', async () => {
    ssr = { productReviews: { productId: 7, data: [removed, r] } };
    const pending = deferred<{ data: typeof r[] }>();
    list.mockReturnValueOnce(pending.promise);
    const { result, rerender } = renderHook(({ count, order }) => useProductReviews(7, count, order),
      { wrapper, initialProps: { count: 2, order: 0 } });
    expect(result.current.reviews).toEqual([removed, r]);
    expect(list).not.toHaveBeenCalled();
    const order = nextReviewReadOrder();
    rerender({ count: 1, order });
    expect(result.current).toMatchObject({ reviews: [], confirmedCount: 1, status: 'loading' });
    await waitFor(() => expect(list).toHaveBeenCalledTimes(1));
    await act(async () => pending.resolve({ data: [r] }));
    expect(result.current).toMatchObject({ reviews: [r], confirmedCount: 1, status: 'ready' });
    rerender({ count: 1, order: nextReviewReadOrder() });
    expect(result.current.reviews).toEqual([r]);
    expect(list).toHaveBeenCalledTimes(1);
  });

  it('после ошибки не возвращает отозванный SSR; ручной повтор восстанавливает список', async () => {
    ssr = { productReviews: { productId: 7, data: [removed, r] } };
    list.mockRejectedValueOnce(new Error('synthetic unavailable')).mockResolvedValueOnce({ data: [r] });
    const { result, rerender } = renderHook(({ count, order }) => useProductReviews(7, count, order),
      { wrapper, initialProps: { count: 2 as number | null, order: 0 } });
    rerender({ count: 1, order: nextReviewReadOrder() });
    await waitFor(() => expect(result.current.status).toBe('error'));
    expect(result.current.reviews).toEqual([]);
    expect(list).toHaveBeenCalledTimes(1);
    // A missing summary is unknown; it is not a zero or permission to restore SSR.
    rerender({ count: null, order: nextReviewReadOrder() });
    expect(result.current).toMatchObject({ reviews: [], confirmedCount: 1, status: 'error' });
    act(() => result.current.retry());
    await waitFor(() => expect(result.current.reviews).toEqual([r]));
    expect(list).toHaveBeenCalledTimes(2);
  });

  it('запоздавший список, начатый до новой сводки, не показывается и перечитывается один раз', async () => {
    const old = deferred<{ data: typeof r[] }>();
    const current = deferred<{ data: typeof r[] }>();
    list.mockReturnValueOnce(old.promise).mockReturnValueOnce(current.promise);
    const { result, rerender } = renderHook(({ count, order }) => useProductReviews(7, count, order),
      { wrapper, initialProps: { count: 2, order: nextReviewReadOrder() } });
    await waitFor(() => expect(list).toHaveBeenCalledTimes(1));
    rerender({ count: 1, order: nextReviewReadOrder() });
    await act(async () => old.resolve({ data: [removed, r] }));
    expect(result.current).toMatchObject({ reviews: [], confirmedCount: 1, status: 'loading' });
    await waitFor(() => expect(list).toHaveBeenCalledTimes(2));
    await act(async () => current.resolve({ data: [r] }));
    expect(result.current).toMatchObject({ reviews: [r], confirmedCount: 1, status: 'ready' });
    expect(list).toHaveBeenCalledTimes(2);
  });

  it.each([0, 2])('новый полный список из %i записей подтверждает число и не зацикливает запросы', async latest => {
    ssr = { productReviews: { productId: 7, data: [removed, r] } };
    const newList = latest === 0 ? [] : [r, { ...r, id: 3, comment: 'Новый отзыв' }];
    list.mockResolvedValueOnce({ data: newList });
    const { result, rerender } = renderHook(({ count, order }) => useProductReviews(7, count, order),
      { wrapper, initialProps: { count: 2 as number | null, order: 0 } });
    rerender({ count: 1, order: nextReviewReadOrder() });
    await waitFor(() => expect(result.current.status).toBe('ready'));
    expect(result.current).toMatchObject({ reviews: newList, confirmedCount: latest, status: 'ready' });
    expect(list).toHaveBeenCalledTimes(1);
    // An unknown aggregate does not displace the newer list confirmation.
    rerender({ count: null, order: nextReviewReadOrder() });
    expect(result.current).toMatchObject({ reviews: newList, confirmedCount: latest, status: 'ready' });
    expect(list).toHaveBeenCalledTimes(1);
    // A genuinely newer contradictory aggregate invalidates the list once.
    list.mockRejectedValueOnce(new Error('synthetic unavailable'));
    rerender({ count: 1, order: nextReviewReadOrder() });
    await waitFor(() => expect(result.current.status).toBe('error'));
    expect(result.current).toMatchObject({ reviews: [], confirmedCount: 1, status: 'error' });
    expect(list).toHaveBeenCalledTimes(2);
    list.mockResolvedValueOnce({ data: [r] });
    act(() => result.current.retry());
    await waitFor(() => expect(result.current).toMatchObject({ reviews: [r], confirmedCount: 1, status: 'ready' }));
    expect(list).toHaveBeenCalledTimes(3);
  });

  it('первая SSR сводка и список могут разойтись; лишние записи не отображаются', async () => {
    ssr = { productReviews: { productId: 7, data: [removed, r] } };
    const pending = deferred<{ data: typeof r[] }>();
    list.mockReturnValueOnce(pending.promise);
    const { result } = renderHook(() => useProductReviews(7, 1, 0), { wrapper });
    expect(result.current).toMatchObject({ reviews: [], status: 'loading' });
    await waitFor(() => expect(list).toHaveBeenCalledTimes(1));
    await act(async () => pending.resolve({ data: [r] }));
    expect(result.current.reviews).toEqual([r]);
  });

  it('подтвержденный 0 не запрашивает, новый ненулевой счёт не воскрешает SSR', async () => {
    ssr = { productReviews: { productId: 7, data: [r] } };
    const pending = deferred<{ data: typeof r[] }>();
    list.mockReturnValueOnce(pending.promise);
    const { result, rerender } = renderHook(({ count, order }) => useProductReviews(7, count, order),
      { wrapper, initialProps: { count: 1, order: 0 } });
    rerender({ count: 0, order: nextReviewReadOrder() });
    expect(result.current).toMatchObject({ reviews: [], confirmedCount: 0, status: 'ready' });
    expect(list).not.toHaveBeenCalled();
    rerender({ count: 1, order: nextReviewReadOrder() });
    expect(result.current.reviews).toEqual([]);
    await waitFor(() => expect(list).toHaveBeenCalledTimes(1));
    await act(async () => pending.resolve({ data: [removed] }));
    expect(result.current.reviews).toEqual([removed]);
  });

  it('неизвестный счёт не является нулём, список подтверждает число и не переносится между SKU/регионами', async () => {
    const old = deferred<{ data: typeof r[] }>();
    const next = deferred<{ data: typeof r[] }>();
    regionId = 1;
    list.mockReturnValueOnce(old.promise).mockReturnValueOnce(next.promise);
    const { result, rerender } = renderHook(({ id, count, order }) => useProductReviews(id, count, order),
      { wrapper, initialProps: { id: 7, count: null as number | null, order: nextReviewReadOrder() } });
    expect(result.current).toMatchObject({ confirmedCount: null, status: 'loading' });
    await waitFor(() => expect(list).toHaveBeenCalledExactlyOnceWith(7));
    regionId = 2;
    rerender({ id: 8, count: null, order: nextReviewReadOrder() });
    await waitFor(() => expect(list).toHaveBeenCalledTimes(2));
    await act(async () => old.resolve({ data: [removed, r] }));
    expect(result.current).toMatchObject({ reviews: [], confirmedCount: null, status: 'loading' });
    await act(async () => next.resolve({ data: [r] }));
    expect(result.current).toMatchObject({ reviews: [r], confirmedCount: 1, status: 'ready' });
    // Region-only change is a distinct scope even when SKU remains the same.
    regionId = 3;
    list.mockResolvedValueOnce({ data: [removed] });
    rerender({ id: 8, count: 1, order: nextReviewReadOrder() });
    expect(result.current.reviews).toEqual([]);
    await waitFor(() => expect(result.current.reviews).toEqual([removed]));
    expect(list).toHaveBeenCalledTimes(3);
  });

});
