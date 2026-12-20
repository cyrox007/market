/** Какие страницы сейчас на экране: «Показать ещё» дописывает, всё остальное — заменяет */
export interface PageRange {
  from: number;
  to: number;
  /** Подпись фильтров и раздела: сменились — список начинается заново */
  filters: string;
}

export function resolvePageRange(
  prev: PageRange,
  page: number,
  filters: string,
  appending: number | null,
): PageRange {
  if (prev.filters === filters && prev.to === page) return prev;
  if (prev.filters === filters && appending === page && page === prev.to + 1) {
    return { ...prev, to: page };
  }
  return { from: page, to: page, filters };
}

const MAX_FULL_RESTORE = 20;
const LOCAL_RESTORE_SIZE = 5;

/** Keep small accumulated lists intact. Beyond the cap, restore the card with
 * local context and never fetch distant, potentially expired pages just for scroll. */
export function rangeForHistoryPop(
  saved: Pick<PageRange, 'from' | 'to'>,
  anchorPage?: number,
): Pick<PageRange, 'from' | 'to'> {
  if (saved.to - saved.from + 1 <= MAX_FULL_RESTORE) return saved;
  const anchor =
    anchorPage !== undefined && anchorPage >= saved.from && anchorPage <= saved.to
      ? anchorPage
      : saved.to;
  const from = Math.max(
    saved.from,
    Math.min(anchor - Math.floor(LOCAL_RESTORE_SIZE / 2), saved.to - LOCAL_RESTORE_SIZE + 1),
  );
  return { from, to: from + LOCAL_RESTORE_SIZE - 1 };
}
