import type { ProductListParams, ProductListResponse } from '../api';
import type { CatalogScope } from '../catalog-query';

/** Раздел — в ключе отдельно от параметров: одна подкатегория в фильтре меняет category_slug */
export type PageKey = readonly ['catalog-products', string, ProductListParams, string | null];

/** Ответ с пометкой раздела: прежние данные держим на экране только в том же разделе */
export interface LoadedPage {
  section: string;
  response: ProductListResponse;
  loadedAt?: number;
}

export const sectionOf = (scope: CatalogScope) =>
  JSON.stringify([scope.scope, scope.slug, scope.regionId ?? null, scope.localityId ?? null, scope.nearby ?? false,
    scope.pricingKey ?? null, scope.offer ?? null]);

export const pageKey = (scope: CatalogScope, params: ProductListParams): PageKey => [
  'catalog-products',
  sectionOf(scope),
  params,
  scope.offer ?? null,
];

/** Only timestamps live alongside the existing SWR data, not a second response cache. */
export function listingCacheIsFresh(value: { loadedAt?: number } | undefined, now = Date.now()) {
  const age = value?.loadedAt === undefined ? Infinity : now - value.loadedAt;
  return age >= 0 && age < 15_000;
}
