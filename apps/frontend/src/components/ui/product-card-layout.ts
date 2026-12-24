/** Геометрия карточки и её заглушки; оформление и данные остаются у компонентов. */
export const PRODUCT_CARD_LAYOUT = {
  stack: 'flex flex-col gap-3',
  media:
    'storefront-card-photo relative flex aspect-square flex-col justify-between overflow-hidden rounded-btn border p-3',
  body: 'flex flex-col gap-1.5 px-0.5',
  title: 'text-18 font-medium',
  // Резерв первой строки цены и образцов 24×24. При переносе строки высота растёт
  // естественно: не обрезаем длинные цены, скидки или текст об отсутствии цены.
  pricing:
    'storefront-card-pricing flex min-h-[max(1.5rem,1lh)] items-end justify-between gap-2 text-20 min-[980px]:max-[1319.98px]:text-18',
} as const;
