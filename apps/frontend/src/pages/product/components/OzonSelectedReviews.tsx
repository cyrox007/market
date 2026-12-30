import { useState, type ReactNode } from 'react';
import useSWR from 'swr';
import { api } from '../../../lib/api';
import { useLocationParams } from '../../../hooks/useLocationParams';
import Button from '../../../components/ui/primitives/Button';
import RatingStars from './RatingStars';
import { formatReviewDate } from '../lib/reviewDate';
import { plural } from '../../../lib/plural';

function useSelectedPage(productId: number, page: number, kind: 'text' | 'rating_only') {
  const { params, ready } = useLocationParams();
  return useSWR(
    ready ? ['ozon-selected-reviews', productId, page, kind, params] : null,
    () => api.ozonSelectedReviews(productId, page, params, kind),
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

interface Props {
  productId: number;
  /** Only render the former native empty state when neither source contains reviews. */
  nativeEmpty?: ReactNode;
  onWriteNative?: () => void;
}

export default function OzonSelectedReviews({ productId, nativeEmpty, onWriteNative }: Props) {
  const [page, setPage] = useState(1);
  const [showRatings, setShowRatings] = useState(false);
  const { data, error, mutate } = useSelectedPage(productId, page, 'text');
  const nativeWrite = onWriteNative && <div className="flex flex-wrap items-center gap-3 pt-3">
    <Button variant="muted" size="lg" shape="rounded" onClick={onWriteNative}>Написать отзыв</Button>
    <p className="text-14 text-ink-secondary">Отзыв появится на сайте после проверки</p>
  </div>;

  if (error) return <>{nativeWrite}<p role="alert" className="mt-4 text-14 text-ink-secondary">
    Не удалось загрузить отзывы.{' '}
    <Button variant="outline" size="sm" onClick={() => void mutate()}>Повторить</Button>
  </p></>;
  if (!data) return <>{nativeWrite}<p role="status" className="mt-3 text-14 text-ink-secondary">Загрузка подборки…</p></>;
  if (!data.total) return <>{nativeEmpty}</>;

  return (
    <>
      {nativeWrite}
      <section className="mt-6 space-y-3" aria-label="Отзывы покупателей с маркетплейса">
        <h3 className="text-20 font-semibold text-ink">Отзывы</h3>
        <p className="text-14 text-ink-secondary">
          {data.total} {plural(data.total, ['выбранная оценка', 'выбранные оценки', 'выбранных оценок'])} с маркетплейса, из них {data.text_count} с текстом.
          {' '}Все оценки 5 из 5. Не учитываются в рейтинге магазина.
        </p>
        {data.data.map((review) => (
          <article key={review.id} className="space-y-2 rounded-[12px] border border-surface-border bg-white p-5">
            <div className="flex items-center justify-between gap-3">
              <time className="text-14 text-ink-secondary" dateTime={review.source_published_at}>{formatReviewDate(review.source_published_at)}</time>
              <RatingStars value={review.rating} />
            </div>
            <p className="whitespace-pre-wrap break-words text-14 text-ink">{review.comment}</p>
          </article>
        ))}
        <Pagination page={page} lastPage={data.last_page} onPage={setPage} />
        {data.rating_only_count > 0 && (
          <details onToggle={(event) => setShowRatings(event.currentTarget.open)} className="rounded-[12px] border border-surface-border p-3">
            <summary className="cursor-pointer">Оценки без текста ({data.rating_only_count})</summary>
            {showRatings && <RatingOnly productId={productId} />}
          </details>
        )}
      </section>
    </>
  );
}
