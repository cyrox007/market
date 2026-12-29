import { useState } from 'react';
import useSWR from 'swr';
import { api } from '../../../lib/api';
import { useLocationParams } from '../../../hooks/useLocationParams';
import Button from '../../../components/ui/primitives/Button';
import RatingStars from './RatingStars';
import { formatReviewDate } from '../lib/reviewDate';

export default function OzonSelectedReviews({ productId }: { productId: number }) {
  const { params, ready } = useLocationParams();
  const [page, setPage] = useState(1);
  const { data, error, mutate } = useSWR(
    ready ? ['ozon-selected-reviews', productId, page, params] : null,
    () => api.ozonSelectedReviews(productId, page, params),
  );

  if (error) {
    return <p className="mt-4 text-14 text-ink-secondary">Не удалось загрузить отзывы с Ozon.{' '}
      <Button variant="outline" size="sm" onClick={() => void mutate()}>Повторить</Button>
    </p>;
  }
  if (!data) return page > 1 ? <p role="status">Загрузка подборки…</p> : null;
  if (!data.total) return null;

  return (
    <section className="mt-8 space-y-3" aria-label="Отзывы с Ozon">
      <h3 className="text-20 font-semibold text-ink">Отзывы с Ozon</h3>
      <p className="text-14 text-ink-secondary">
        Подборка оценок 5 из 5 ({data.total}). Не учитывается в рейтинге магазина.
      </p>
      {data.data.map((review) => (
        <article key={review.id} className="space-y-2 rounded-[12px] border border-surface-border bg-white p-5">
          <div className="flex items-center justify-between gap-3">
            <time className="text-14 text-ink-secondary" dateTime={review.source_published_at}>
              {formatReviewDate(review.source_published_at)}
            </time>
            <RatingStars value={review.rating} />
          </div>
          {review.comment.trim() && <p className="whitespace-pre-wrap break-words text-14 text-ink">{review.comment}</p>}
        </article>
      ))}
      {data.last_page > 1 && <div className="flex items-center gap-2">
        <Button variant="outline" size="sm" disabled={page === 1} onClick={() => setPage((value) => value - 1)}>Назад</Button>
        <span className="text-14">{page} / {data.last_page}</span>
        <Button variant="outline" size="sm" disabled={page >= data.last_page} onClick={() => setPage((value) => value + 1)}>Далее</Button>
      </div>}
    </section>
  );
}
