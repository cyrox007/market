import { useState } from 'react';
import Button from '../../../components/ui/primitives/Button';
import type { Review, StorefrontReviewSummary } from '../../../lib/api';
import { plural } from '../../../lib/plural';
import type { ReviewsStatus } from '../hooks/useProductReviews';
import { formatRating } from '../lib/productText';
import ReviewCard from './ReviewCard';
import OzonSelectedReviews, { type useSelectedReviews } from './OzonSelectedReviews';
import { ReviewsEmpty } from './ProductEmptyState';
import RatingStars from './RatingStars';

const PAGE = 5;
const REVIEW_FORMS = ['отзыв', 'отзыва', 'отзывов'] as const;

interface Props {
  rating: number | null;
  count: number | null;
  incompleteReviewsCount?: boolean;
  reviews: Review[];
  status: ReviewsStatus;
  onWriteReview: () => void;
  onRetry: () => void;
  externalProductId?: number | null;
  selection?: ReturnType<typeof useSelectedReviews>;
  unifiedSummary?: StorefrontReviewSummary | null;
}

/** Вкладка «Отзывы»: сводка справа на 1440, над списком ниже 980 (Figma 919:75766, 919:76240, 919:76748) */
export default function ReviewsSection({
  rating,
  count,
  incompleteReviewsCount = false,
  reviews,
  status,
  onWriteReview,
  onRetry,
  externalProductId = null,
  selection,
  unifiedSummary,
}: Props) {
  const [shown, setShown] = useState(PAGE);
  const unified = unifiedSummary !== undefined;
  const hasCount = count !== null && count > 0;
  const visibleReviews = unified || count !== 0 ? reviews : [];
  const rest = Math.min(PAGE, visibleReviews.length - shown);
  if (!unified && count === 0 && (externalProductId === null || !selection || (selection.total === 0 && !selection.error))) {
    return <ReviewsEmpty onWriteReview={onWriteReview} />;
  }

  return (
    <div className="flex flex-row-reverse items-start gap-6 pt-3 max-md:flex-col">
      <section
        aria-label={hasCount && rating !== null ? "Оценка товара" : "Написать отзыв"}
        className="flex w-[442px] shrink-0 flex-col gap-5 rounded-[12px] bg-surface-grey p-6 max-md:w-full max-md:flex-row max-md:items-center max-md:justify-between max-vsm:flex-col max-vsm:items-stretch max-vsm:gap-4 max-vsm:p-4"
      >
        {hasCount && rating !== null && <div className="flex items-center gap-3">
          <span className="text-24 font-bold text-ink">{formatRating(rating)}</span>
          <div className="flex flex-col gap-1">
            <RatingStars value={rating} />
            <span className="text-14 text-ink-secondary">
              {count} {plural(count, unified ? ['оценка', 'оценки', 'оценок'] : REVIEW_FORMS)}{!unified && ' на сайте'}
            </span>
          </div>
        </div>}
        {incompleteReviewsCount && <p className="text-14 text-ink-secondary">{hasCount ? `${count} ${plural(count!, ['доступная оценка', 'доступные оценки', 'доступных оценок'])}. ` : ''}Общая оценка пока не подтверждена.</p>}
        {unifiedSummary && (unifiedSummary.source_count ?? 0) > 0 && <p className="text-12 text-ink-secondary">
          Средняя по всем доступным оценкам покупателей. Показаны опубликованные отзывы с текстом, а не все оценки.
        </p>}
        <div className="flex w-full flex-col gap-3 max-md:w-[280px] max-vsm:w-full">
          <Button
            variant="muted"
            size="lg"
            shape="rounded"
            fullWidth
            className="max-vsm:h-[41px] max-vsm:text-14"
            onClick={onWriteReview}
          >
            Написать отзыв
          </Button>
          <p className="text-center text-12 text-ink-secondary max-vsm:text-left">
            Отзыв появится на сайте после проверки
          </p>
        </div>
      </section>

      <section aria-label="Список отзывов" className="flex w-full min-w-0 flex-1 flex-col gap-3">
        {(unified || count !== 0) && status === 'loading' && (
          <div aria-label="Отзывы загружаются" aria-busy="true" className="flex flex-col gap-3">
            {[0, 1, 2].map((i) => (
              <div key={i} className="h-[128px] animate-pulse rounded-[12px] bg-surface-grey" />
            ))}
          </div>
        )}
        {(unified || count !== 0) && status === 'error' && (
          <div className="flex flex-col items-center gap-3 rounded-[12px] border border-surface-border p-6 text-center">
            <p className="text-14 text-ink-secondary">Не удалось загрузить отзывы</p>
            <Button variant="outline" size="sm" shape="rounded" onClick={onRetry}>
              Повторить
            </Button>
          </div>
        )}
        {unified && status === 'ready' && !visibleReviews.length && <p className="text-14 text-ink-secondary">Опубликованных отзывов с текстом пока нет.</p>}
        {visibleReviews.slice(0, shown).map((review) => (
          <ReviewCard key={review.id} name={review.name} rating={review.rating} date={review.created_at} comment={review.comment} />
        ))}
        {rest > 0 && (
          <div className="flex justify-center pt-3">
            <Button
              variant="outline"
              size="lg"
              shape="rounded"
              className="px-7 max-vsm:h-[47px]"
              onClick={() => setShown((n) => n + PAGE)}
            >
              Показать ещё {rest} {plural(rest, REVIEW_FORMS)}
            </Button>
          </div>
        )}
        {externalProductId !== null && selection && <OzonSelectedReviews key={externalProductId} selection={selection} />}
      </section>
    </div>
  );
}
