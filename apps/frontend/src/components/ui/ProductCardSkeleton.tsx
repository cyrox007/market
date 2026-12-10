const BAR = 'max-w-full rounded-badge';

/** Размеры фото, строки названия и цены соответствуют карточке в сетке. */
export default function ProductCardSkeleton() {
  return (
    <div className="flex animate-pulse flex-col gap-3 motion-reduce:animate-none" aria-hidden>
      <div className="relative aspect-square rounded-btn bg-surface-grey">
        <span className="absolute right-3 top-3 size-8 rounded-full bg-surface" />
      </div>
      <div className={`${BAR} h-5 w-4/5 bg-surface-grey`} />
      <div className={`${BAR} h-6 w-24 bg-surface-border`} />
    </div>
  );
}
