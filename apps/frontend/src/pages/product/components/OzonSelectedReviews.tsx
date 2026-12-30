import { useEffect, useState } from 'react';
import useSWR from 'swr';
import { api } from '../../../lib/api';
import { useLocationParams } from '../../../hooks/useLocationParams';
import Button from '../../../components/ui/primitives/Button';
import RatingStars from './RatingStars';
import { formatReviewDate } from '../lib/reviewDate';
import { plural } from '../../../lib/plural';
import ReviewCard from './ReviewCard';
import { nextReviewReadOrder } from '../lib/reviewReadOrder';

function useSelectedPage(productId: number | null, page: number, kind: 'text' | 'rating_only', enabled = true) {
  const { params, ready } = useLocationParams();
  const swr = useSWR(
    enabled && ready && productId !== null ? ['ozon-selected-reviews', productId, page, kind, params] : null,
    async () => {
      const readOrder = nextReviewReadOrder();
      const response = await api.ozonSelectedReviews(productId!, page, params, kind);
      return { response, readOrder };
    },
    { keepPreviousData: false },
  );
  return { ...swr, data: swr.data?.response, readOrder: swr.data?.readOrder };
}

function Pagination({ page, lastPage, onPage }: { page: number; lastPage: number; onPage: (page: number) => void }) {
  if (lastPage <= 1) return null;
  return <div className="flex items-center gap-2">
    <Button variant="outline" size="sm" disabled={page === 1} onClick={() => onPage(page - 1)}>Назад</Button>
    <span className="text-14">{page} / {lastPage}</span>
    <Button variant="outline" size="sm" disabled={page >= lastPage} onClick={() => onPage(page + 1)}>Далее</Button>
  </div>;
}

type SelectedPage = ReturnType<typeof useSelectedPage>;

function RatingOnly({ data, error, mutate, page, setPage }: Pick<SelectedPage, 'data' | 'error' | 'mutate'> & {
  page: number;
  setPage: (value: number) => void;
}) {
  if (error) return <p role="alert">Не удалось загрузить оценки.{' '}
    <Button variant="outline" size="sm" onClick={() => void mutate()}>Повторить</Button></p>;
  if (!data) return <p role="status">Загрузка оценок…</p>;
  return <div className="space-y-2 pt-2">
    <ul className="divide-y divide-surface-border">
      {data.data.map((review) => <li key={review.id} className="flex items-center justify-between gap-3 py-2">
        <time dateTime={review.source_published_at}>{formatReviewDate(review.source_published_at)}</time>
        <RatingStars value={review.rating} />
      </li>)}
    </ul>
    <Pagination page={page} lastPage={data.last_page} onPage={setPage} />
  </div>;
}

type ConfirmedCount = {
  total: number;
  readOrder: number;
  breakdown?: { textCount: number; ratingOnlyCount: number };
};

function countFromPage(result: SelectedPage): ConfirmedCount | null {
  const { data, readOrder } = result;
  return data && readOrder !== undefined ? {
    total: data.total, readOrder,
    breakdown: { textCount: data.text_count, ratingOnlyCount: data.rating_only_count },
  } : null;
}

function isStalePage(result: SelectedPage, confirmed: ConfirmedCount | null) {
  const fresh = result.data;
  return Boolean(fresh && confirmed && (
    fresh.total !== confirmed.total ||
    (confirmed.breakdown && (
      fresh.text_count !== confirmed.breakdown.textCount ||
      fresh.rating_only_count !== confirmed.breakdown.ratingOnlyCount
    ))
  ));
}

function useRefreshStalePage(enabled: boolean, stale: boolean, result: SelectedPage) {
  const { isValidating, error, mutate } = result;
  useEffect(() => {
    if (enabled && stale && !isValidating && !error) {
      void mutate().catch(() => {});
    }
  }, [enabled, stale, isValidating, error, mutate]);
}

/** Counts come with the product. Fetch bodies only in the open reviews tab.
 * A successful page can refresh the count; preserve it when paging or retrying,
 * but never carry it across an offer/region change. */
export function useSelectedReviews(
  productId: number | null,
  enabled = true,
  summary: number | null = null,
  summaryReadOrder = 0,
) {
  const { params } = useLocationParams();
  const scope = JSON.stringify([productId, params.region_id ?? null, params.directory_external_id ?? null]);
  const initial = { scope, page: 1, ratingPage: 1, showRatings: false, confirmed: null as ConfirmedCount | null };
  const [state, setState] = useState(initial);
  const current = state.scope === scope ? state : initial;
  const { page, ratingPage, showRatings } = current;
  const textResult = useSelectedPage(productId, page, 'text', enabled);
  const ratingEnabled = enabled && showRatings;
  const ratingResult = useSelectedPage(productId, ratingPage, 'rating_only', ratingEnabled);
  let confirmed = current.confirmed;
  // Null is unknown. All successful sources, including rating-only pages,
  // share request order; cached or late pages cannot regress newer counts.
  if (summary !== null && (!confirmed || summaryReadOrder > confirmed.readOrder)) {
    const breakdown = confirmed?.total === summary ? confirmed.breakdown : undefined;
    confirmed = { total: summary, readOrder: summaryReadOrder, breakdown };
  }
  for (const candidate of [countFromPage(textResult), countFromPage(ratingResult)]) {
    if (candidate && (!confirmed || candidate.readOrder > confirmed.readOrder)) {
      confirmed = candidate;
    }
  }
  const total = confirmed?.total ?? null;
  const breakdown = confirmed?.breakdown;
  const staleText = isStalePage(textResult, confirmed);
  const staleRatings = isStalePage(ratingResult, confirmed);
  // Moderation can remove the last result on a page. Clamp to the last
  // available page (including zero results), then load that page normally.
  const nextPage = !staleText && textResult.data ? Math.min(page, Math.max(1, textResult.data.last_page)) : page;
  const ratingsRemain = total !== 0 && breakdown?.ratingOnlyCount !== 0;
  const nextShowRatings = showRatings && ratingsRemain;
  const nextRatingPage = !nextShowRatings ? 1 :
    !staleRatings && ratingResult.data ? Math.min(ratingPage, Math.max(1, ratingResult.data.last_page)) : ratingPage;
  if (state.scope !== scope || confirmed !== current.confirmed || nextPage !== page ||
      nextRatingPage !== ratingPage || nextShowRatings !== showRatings) {
    setState({ ...current, confirmed, page: nextPage, ratingPage: nextRatingPage, showRatings: nextShowRatings });
  }
  useRefreshStalePage(enabled, staleText, textResult);
  useRefreshStalePage(ratingEnabled && nextShowRatings, staleRatings, ratingResult);
  const data = staleText || nextPage !== page ? undefined : textResult.data;
  const ratingData = staleRatings || nextRatingPage !== ratingPage ? undefined : ratingResult.data;
  const change = (patch: Partial<typeof state>) => setState(previous =>
    previous.scope === scope ? { ...previous, ...patch } : { ...initial, ...patch });
  return {
    data, error: textResult.error, mutate: textResult.mutate, total, breakdown, page: nextPage, showRatings: nextShowRatings,
    setPage: (value: number) => change({ page: value }),
    setShowRatings: (value: boolean) => change({ showRatings: value, ...(!value ? { ratingPage: 1 } : {}) }),
    ratings: {
      data: ratingData, error: ratingResult.error, mutate: ratingResult.mutate, page: nextRatingPage,
      setPage: (value: number) => change({ ratingPage: value }),
    },
  };
}

/** Continuation of the same review list, not a second reviews section. */
export default function OzonSelectedReviews({ selection }: {
  selection: ReturnType<typeof useSelectedReviews>;
}) {
  const { data, error, mutate, page, setPage, showRatings, setShowRatings, total, breakdown, ratings } = selection;
  if (total === 0 && !error) return null;

  return (
    <>
      {breakdown && total !== null && total > 0 && <p className="text-14 text-ink-secondary">
        {total} {plural(total, ['выбранная оценка', 'выбранные оценки', 'выбранных оценок'])} с маркетплейса, из них {breakdown.textCount} с текстом.
        {' '}Все оценки 5 из 5. Не учитываются в рейтинге магазина.
      </p>}
      {error ? <p role="alert" className="text-14 text-ink-secondary">
        Не удалось загрузить оценки с маркетплейса.{' '}
        <Button variant="outline" size="sm" onClick={() => void mutate()}>Повторить</Button>
      </p> : !data ? <p role="status" className="text-14 text-ink-secondary">Загрузка отзывов…</p> : <>
        {data.data.map((review) => (
          <ReviewCard key={review.id} rating={review.rating} date={review.source_published_at} comment={review.comment} />
        ))}
        <Pagination page={page} lastPage={data.last_page} onPage={setPage} />
      </>}
      {breakdown && breakdown.ratingOnlyCount > 0 && (
        <details open={showRatings} onToggle={(event) => setShowRatings(event.currentTarget.open)} className="rounded-[12px] border border-surface-border p-3">
          <summary className="cursor-pointer">Оценки без текста ({breakdown.ratingOnlyCount})</summary>
          {showRatings && <RatingOnly {...ratings} />}
        </details>
      )}
    </>
  );
}
