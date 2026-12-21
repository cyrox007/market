import type { ProductListParams } from '../api';
import { SORT_TO_API } from './sort';
import {
  CATALOG_PER_PAGE,
  DEFAULT_SORT,
  MANUFACTURER_ATTRIBUTE,
  RANGE_KEYS,
  type CatalogQuery,
} from './types';

export interface CatalogScope {
  scope: 'category' | 'room';
  slug: string;
  regionId?: number;
  /** externalId выбранного пункта справочника: бэк фильтрует по покрытию складов */
  localityId?: string;
  /** У пункта есть точка — бэк может сортировать по расстоянию (hasSettlementPoint) */
  nearby?: boolean;
  pricingKey?: string;
  offer?: string | null;
}

/** Подкатегория — параметрами, которые API уже понимает (market-docs/46); производители — характеристикой */
export function toApiParams(query: CatalogQuery, scope: CatalogScope): ProductListParams {
  const params: ProductListParams = {
    ...(scope.scope === 'room' ? { room_slug: scope.slug } : { category_slug: scope.slug }),
    page: query.page,
    per_page: CATALOG_PER_PAGE,
    ...SORT_TO_API[query.sort === 'nearest' && !(scope.localityId && scope.nearby) ? DEFAULT_SORT : query.sort],
  };
  if (scope.regionId) params.region_id = scope.regionId;
  if (scope.localityId) params.directory_external_id = scope.localityId;

  for (const key of RANGE_KEYS) {
    const { min, max } = query[key];
    if (min !== undefined) params[`${key}_min`] = min;
    if (max !== undefined) params[`${key}_max`] = max;
  }

  if (query.categories.length === 1 && scope.scope === 'category') {
    params.category_slug = query.categories[0];
  } else if (query.categories.length) {
    params.category_slugs = query.categories;
  }

  if (query.colors.length) params.colors = query.colors;
  if (Object.keys(query.elementColors).length) params.element_colors = query.elementColors;
  if (query.sizes.length) params.sizes = query.sizes;
  const attributes = query.manufacturers.length
    ? { ...query.attributes, [MANUFACTURER_ATTRIBUTE]: query.manufacturers }
    : query.attributes;
  if (Object.keys(attributes).length) params.attributes = attributes;
  if (Object.keys(query.attributeSearch).length) params.attribute_search = query.attributeSearch;
  if (query.onSale) params.on_sale = true;
  return params;
}
