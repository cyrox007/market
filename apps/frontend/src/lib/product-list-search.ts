import type { LocationParams, ProductListParams } from './api';
import { writeElementColors } from './catalog-query/lists';
import { SORT_TO_API } from './catalog-query/sort';
import { DEFAULT_SORT } from './catalog-query/types';

const SCALARS = [
  'category_id',
  'category_slug',
  'room_slug',
  'price_min',
  'price_max',
  'search',
  'sort_by',
  'sort_order',
  'per_page',
  'page',
] as const;

const LISTS = ['colors', 'sizes'] as const;

const AFTER_ATTRIBUTES = [
  'manufacturer_slug',
  'manufacturers',
  'category_slugs',
  'on_sale',
  'width_min',
  'width_max',
  'depth_min',
  'depth_max',
  'height_min',
  'height_max',
  'region_id',
  'directory_external_id',
] as const;

function append(query: URLSearchParams, name: string, value: unknown) {
  if (value === undefined || value === null || value === '' || value === false) return;
  if (Array.isArray(value)) {
    if (value.length) query.append(name, value.join(','));
    return;
  }
  query.append(name, value === true ? '1' : String(value));
}

/** Строка запроса GET /products — общая для браузера и серверного рендеринга */
export function toProductListSearch(params: ProductListParams = {}): string {
  const query = new URLSearchParams();
  for (const name of SCALARS) append(query, name, params[name]);
  if (params.include_filters === false) query.set('include_filters', '0');
  else if (params.include_filters === true) query.set('include_filters', '1');
  for (const name of LISTS) append(query, name, params[name]);
  if (params.element_colors) writeElementColors(query, params.element_colors);
  for (const [slug, values] of Object.entries(params.attributes ?? {})) {
    for (const value of values) query.append(`attributes[${slug}][]`, value);
  }
  for (const [slug, term] of Object.entries(params.attribute_search ?? {})) {
    query.append(`attribute_search[${slug}]`, term);
  }
  for (const name of AFTER_ATTRIBUTES) append(query, name, params[name]);
  return query.toString();
}

export function isDirectoryUnavailable(error: unknown): boolean {
  const failure = error as { status?: number; data?: { code?: string; message?: string } } | null;
  return failure?.status === 503 &&
    (failure.data?.code === 'address_directory_unavailable' ||
      failure.data?.message === 'Адресный справочник временно недоступен.');
}

/**
 * Справочник адресов пока пилотный и отвечает 503 — тогда список без пункта,
 * а «по расстоянию» без него невозможно: по популярности
 */
export const retryWithoutDirectory =
  <T, P extends Pick<ProductListParams, 'directory_external_id' | 'sort_by'> = ProductListParams>(
    fetch: (params: P) => Promise<T>,
    markFallback: (response: T) => T = (response) => response,
  ) =>
  async (params: P): Promise<T> => {
    try {
      return await fetch(params);
    } catch (error) {
      if (!params.directory_external_id || !isDirectoryUnavailable(error)) throw error;
      const { directory_external_id: _, ...rest } = params;
      return markFallback(await fetch((rest.sort_by === 'distance' ? { ...rest, ...SORT_TO_API[DEFAULT_SORT] } : rest) as P));
    }
  };

/** Optional editorial lists are not part of the detail view's critical product response. */
export const PRODUCT_CORE_PARAMS = { include_related: false, include_bundle: false } as const;

export interface ProductDetailReadParams extends LocationParams {
  color?: string;
  size?: string;
  include_related?: boolean;
  include_bundle?: boolean;
}

export function toProductDetailSearch(params?: ProductDetailReadParams): string {
  const query = new URLSearchParams();
  if (params?.color) query.append('color', params.color);
  if (params?.size) query.append('size', params.size);
  if (params?.region_id) query.append('region_id', params.region_id.toString());
  if (params?.directory_external_id) query.append('directory_external_id', params.directory_external_id);
  if (params?.include_related === false) query.append('include_related', '0');
  if (params?.include_bundle === false) query.append('include_bundle', '0');
  const serialized = query.toString();
  return serialized ? `?${serialized}` : '';
}
