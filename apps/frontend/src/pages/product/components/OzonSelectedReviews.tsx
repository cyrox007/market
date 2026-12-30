import { useState } from 'react';
import useSWR from 'swr';
import { api } from '../../../lib/api';
import { useLocationParams } from '../../../hooks/useLocationParams';
import Button from '../../../components/ui/primitives/Button';
import RatingStars from './RatingStars';
import { formatReviewDate } from '../lib/reviewDate';
import { plural } from '../../../lib/plural';
import ReviewCard from './ReviewCard';

function useSelectedPage(productId: number | null, page: number, kind: 'text' | 'rating_only') {
  const { params, ready } = useLocationParams();
  return useSWR(
    ready && productId !== null ? ['ozon-selected-reviews', productId, page, kind, params] : null,
    () => api.ozonSelectedReviews(productId!, page, params, kind),
  );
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

/** One request per exact SKU supplies tab count and the review list. */
export function useSelectedReviews(productId: number | null) {
  const [state, setState] = useState({ productId, page: 1, showRatings: false });
  const current = state.productId === productId ? state : { productId, page: 1, showRatings: false };
  if (state.productId !== productId) setState(current);
  const { page, showRatings } = current;
  const { data, error, mutate } = useSelectedPage(productId, page, 'text');
  return {
    data, error, mutate, page, showRatings,
    setPage: (value: number) => setState({ ...current, page: value }),
    setShowRatings: (value: boolean) => setState({ ...current, showRatings: value }),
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
