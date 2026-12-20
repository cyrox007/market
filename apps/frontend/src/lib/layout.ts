/** Контейнер контента: одинаков у шапки, блоков главной и подвала. Замеры — market-docs/13-header.md */
export const PAGE_CONTAINER = 'mx-auto w-full max-w-[1440px] px-[100px] max-md:px-6 max-vsm:px-4';

/** Общая полезная ширина витрины. У текстовых страниц и форм остаётся PAGE_CONTAINER. */
export const STOREFRONT_CONTAINER = PAGE_CONTAINER + ' storefront-container';
export const STOREFRONT_BLEED = 'mx-auto w-full max-w-[1440px] storefront-bleed';
export const STOREFRONT_GRID =
  'storefront-grid grid grid-cols-1 gap-x-3 gap-y-6 vsm:grid-cols-2 sm:grid-cols-3 md:gap-y-8';

/** Одинаковая геометрия рендера товара и его скелетона. */
export const PRODUCT_CONTAINER = 'mx-auto max-w-[1280px] px-4 storefront-container';
export const PRODUCT_LAYOUT_GRID = 'storefront-product-grid grid grid-cols-1 gap-6';
export const PRODUCT_GALLERY_TRACKS = 'storefront-gallery-tracks';
export const PRODUCT_MAIN_PHOTO = 'aspect-square storefront-main-photo';

/** Ниже 980 (`max-md:`) — для хука useMediaQuery, где классом не обойтись */
export const BELOW_MD = '(max-width: 979.98px)';
