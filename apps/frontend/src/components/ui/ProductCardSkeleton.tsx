import { cn } from '../../lib/cn';
import { PRODUCT_CARD_LAYOUT } from './product-card-layout';

const BAR = 'max-w-full rounded-badge';

/** Заглушка использует те же квадрат фото, строку названия и первый ряд цены. */
export default function ProductCardSkeleton() {
  return (
    <div
      className={cn(PRODUCT_CARD_LAYOUT.stack, 'animate-pulse motion-reduce:animate-none')}
      aria-hidden
    >
      <div className={cn(PRODUCT_CARD_LAYOUT.media, 'border-transparent bg-surface-grey')}>
        <span className="flex items-center gap-2 self-end">
          <span className="size-10 rounded-full bg-surface" />
          <span className="size-10 rounded-full bg-surface" />
        </span>
        <span className="size-10 self-end rounded-full bg-surface" />
      </div>
      <div className={PRODUCT_CARD_LAYOUT.body}>
        <div className={cn(PRODUCT_CARD_LAYOUT.title, 'flex h-[1lh] items-center')}>
          <div className={cn(BAR, 'h-[0.8em] w-4/5 bg-surface-grey')} />
        </div>
        <div className={PRODUCT_CARD_LAYOUT.pricing}>
          <div className={cn(BAR, 'h-[0.9em] w-24 self-center bg-surface-border')} />
        </div>
      </div>
    </div>
  );
}
