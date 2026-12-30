import RatingStars from './RatingStars';
import { formatReviewDate } from '../lib/reviewDate';

interface Props {
  name?: string;
  rating: number;
  date: string;
  comment: string;
}

/** Common presentation; no invented author for imported feedback. */
export default function ReviewCard({ name, rating, date, comment }: Props) {
  const author = name?.trim();
  return (
    <article className="flex flex-col gap-3 rounded-[12px] border border-surface-border bg-white p-5 motion-safe:animate-photoIn">
      <div className="flex items-center justify-between gap-3">
        <div className="flex min-w-0 items-center gap-3">
          {name !== undefined && <span
            aria-hidden
            className="flex size-10 shrink-0 items-center justify-center rounded-full bg-surface-grey text-16 font-semibold text-ink"
          >{author?.charAt(0).toUpperCase() || '?'}</span>}
          <div className="flex min-w-0 flex-col gap-1">
            {name !== undefined && <span className="truncate text-16 font-semibold text-ink">{author}</span>}
            {name === undefined ? <time className="text-14 text-ink-secondary" dateTime={date}>{formatReviewDate(date)}</time> : <span className="text-14 text-ink-secondary">{formatReviewDate(date)}</span>}
          </div>
        </div>
        <RatingStars value={rating} />
      </div>
      <p className="whitespace-pre-wrap break-words text-14 text-ink">{comment}</p>
    </article>
  );
}
