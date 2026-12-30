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

function RatingOnly({ productId }: { productId: number }) {
  const [page, setPage] = useState(1);
  const { data, error, mutate } = useSelectedPage(productId, page, 'rating_only');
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
  type ConfirmedCount = { total: number; readOrder: number };
  const initial = { scope, page: 1, showRatings: false, confirmed: null as ConfirmedCount | null };
  const [state, setState] = useState(initial);
  const current = state.scope === scope ? state : initial;
  const { page, showRatings } = current;
  const { data: response, readOrder, error, isValidating, mutate } = useSelectedPage(productId, page, 'text', enabled);
  let confirmed = current.confirmed;
  // Unknown is not a new count. Both confirmed sources (including zero)
  // are ordered by request, not by whether the reviews tab happens to be open.
  if (summary !== null && (!confirmed || summaryReadOrder > confirmed.readOrder)) {
    confirmed = { total: summary, readOrder: summaryReadOrder };
  }
  if (response && readOrder !== undefined && (!confirmed || readOrder > confirmed.readOrder)) {
    confirmed = { total: response.total, readOrder };
  }
  const total = confirmed?.total ?? null;
  if (state.scope !== scope || confirmed !== current.confirmed) {
    setState({ ...current, confirmed });
  }
  // Old cached/late page responses must not contradict a newer count.
  const stalePage = Boolean(response && total !== null && response.total !== total);
  useEffect(() => {
    if (enabled && stalePage && !isValidating && !error) {
      void mutate().catch(() => {});
    }
  }, [enabled, stalePage, isValidating, error, mutate]);
  const data = stalePage ? undefined : response;
  return {
    data, error, mutate, total, page, showRatings,
    setPage: (value: number) => setState({ ...current, confirmed, page: value }),
    setShowRatings: (value: boolean) => setState({ ...current, confirmed, showRatings: value }),
  };
}

/** Continuation of the same review list, not a second reviews section. */
export default function OzonSelectedReviews({ productId, selection }: {
  productId: number;
  selection: ReturnType<typeof useSelectedReviews>;
}) {
  const { data, error, mutate, page, setPage, showRatings, setShowRatings } = selection;
  if (error) return <p role="alert" className="text-14 text-ink-secondary">
    Не удалось загрузить оценки с маркетплейса.{' '}
    <Button variant="outline" size="sm" onClick={() => void mutate()}>Повторить</Button>
  </p>;
  if (!data) return <p role="status" className="text-14 text-ink-secondary">Загрузка отзывов…</p>;
  if (!data.total) return null;

  return (
    <>
      <p className="text-14 text-ink-secondary">
        {data.total} {plural(data.total, ['выбранная оценка', 'выбранные оценки', 'выбранных оценок'])} с маркетплейса, из них {data.text_count} с текстом.
        {' '}Все оценки 5 из 5. Не учитываются в рейтинге магазина.
      </p>
      {data.data.map((review) => (
        <ReviewCard key={review.id} rating={review.rating} date={review.source_published_at} comment={review.comment} />
      ))}
      <Pagination page={page} lastPage={data.last_page} onPage={setPage} />
      {data.rating_only_count > 0 && (
        <details open={showRatings} onToggle={(event) => setShowRatings(event.currentTarget.open)} className="rounded-[12px] border border-surface-border p-3">
          <summary className="cursor-pointer">Оценки без текста ({data.rating_only_count})</summary>
          {showRatings && <RatingOnly productId={productId} />}
        </details>
      )}
    </>
  );
}
