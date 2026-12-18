/**
 * SSR API Client - обертка для работы API на сервере
 * Передает cookies из Express request в Laravel API
 */

import type { ContactInfo, DocumentsPageResponse, HomeSliders, ProductListParams, ProductListResponse, Review, StorefrontSummary } from './api';
import { toProductListSearch } from './product-list-search';
import {
  createApiHttpError,
  createInvalidApiResponseError,
  isJsonContentType,
  retryAfterMsFromResponse,
} from './api-error';
import type { IncomingMessage } from 'http';

/** Браузер использует относительный /api/v1; SSR ходит на upstream напрямую с cookies клиента */
function resolveSsrApiBaseUrl(): string {
  const configured =
    process.env.API_SSR_BASE_URL ||
    import.meta.env.VITE_API_BASE_URL ||
    process.env.VITE_API_BASE_URL ||
    'http://localhost:8000/api/v1';

  if (configured.startsWith('http')) {
    return configured.endsWith('/') ? configured.slice(0, -1) : configured;
  }

  const upstream = process.env.API_SSR_BASE_URL || 'https://demo1.site.zone/api/v1';
  return upstream.endsWith('/') ? upstream.slice(0, -1) : upstream;
}

const API_BASE_URL = resolveSsrApiBaseUrl();

// Таймаут запросов к API при SSR (мс).
// В деве держим короткий таймаут, чтобы фронтенд не «висел», если API не запущен.
const SSR_API_TIMEOUT_MS = process.env.SSR_API_TIMEOUT_MS
  ? Number(process.env.SSR_API_TIMEOUT_MS)
  : 5000;

/**
 * Создает fetch функцию для SSR, которая передает cookies из запроса
 */
export function createSSRFetch(req: IncomingMessage, onRequest?: () => void) {
  return async function fetchAPI<T>(endpoint: string, options?: RequestInit): Promise<T> {
    const cleanEndpoint = endpoint.startsWith('/') ? endpoint : `/${endpoint}`;
    const cleanBaseUrl = API_BASE_URL.endsWith('/') ? API_BASE_URL.slice(0, -1) : API_BASE_URL;
    const url = endpoint.startsWith('http') ? endpoint : `${cleanBaseUrl}${cleanEndpoint}`;

    // Получаем cookies из запроса
    const cookieHeader = req.headers.cookie || '';

    const controller = new AbortController();
    const timeoutId = setTimeout(() => controller.abort(), SSR_API_TIMEOUT_MS);

    let response: Response;
    try {
      onRequest?.();
      response = await fetch(url, {
        ...options,
        headers: {
          'Content-Type': 'application/json',
          Accept: 'application/json',
          Cookie: cookieHeader, // Передаем cookies в Laravel API
          ...(/^\d+$/.test(new URL(req.url || '/', 'http://ssr.local').searchParams.get('offer') || '')
            ? { 'X-Private-Price-Context': new URL(req.url || '/', 'http://ssr.local').searchParams.get('offer')! } : {}),
          ...options?.headers,
        },
        signal: controller.signal,
      });
    } catch (err: any) {
      clearTimeout(timeoutId);

      // Явно помечаем таймауты, чтобы сервер мог их логировать.
      if (err?.name === 'AbortError') {
        const timeoutError = new Error(
          `API Timeout after ${SSR_API_TIMEOUT_MS}ms for ${url}`,
        ) as any;
        timeoutError.status = 504;
        throw timeoutError;
      }

      throw err;
    } finally {
      clearTimeout(timeoutId);
    }

    const responseHeaders = { get: (name: string) => response.headers?.get?.(name) ?? null };

    if (!response.ok) {
      let errorData: any = null;
      const contentType = responseHeaders.get('content-type');
      if (isJsonContentType(contentType)) {
        try {
          errorData = await response.json();
        } catch {
          // Сохраняем HTTP-статус, даже если JSON-тело повреждено.
        }
      }

      const retryAfterMs =
        response.status === 429
          ? retryAfterMsFromResponse(responseHeaders, errorData)
          : undefined;
      throw createApiHttpError(
        response.status,
        response.statusText,
        errorData,
        retryAfterMs,
      );
    }

    const contentType = responseHeaders.get('content-type');
    if (contentType && !isJsonContentType(contentType)) {
      throw createInvalidApiResponseError();
    }

    try {
      return await response.json();
    } catch {
      throw createInvalidApiResponseError();
    }
  };
}

/**
 * Создает API клиент для SSR с передачей cookies
 * Использует тот же интерфейс, что и обычный api.ts
 */
export function createSSRApi(req: IncomingMessage, onRequest?: () => void) {
  const fetchAPI = createSSRFetch(req, onRequest);

  return {
    storefront: { summary: () => fetchAPI<StorefrontSummary>('/storefront/bootstrap?summary=1') },
    documents: { get: () => fetchAPI<DocumentsPageResponse>('/documents') },
    contact: {
      get: () => fetchAPI<{ contact: ContactInfo }>('/contact'),
    },
    auth: {
      me: () => fetchAPI<{ user: any }>('/auth/me'),
    },
    cart: {
      count: () => fetchAPI<{ count: number }>('/cart/count'),
    },
    reviews: {
      list: (productId: number) => fetchAPI<{ data: Review[] }>(`/products/${productId}/reviews`),
    },
    wishlist: {
      count: () => fetchAPI<{ count: number }>('/wishlist/count'),
    },
    compare: {
      count: () => fetchAPI<{ count: number }>('/compare/count'),
    },
    products: {
      get: (slug: string, params?: { color?: string; size?: string; region_id?: number }) => {
        const query = new URLSearchParams();
        if (params?.color) query.append('color', params.color);
        if (params?.size) query.append('size', params.size);
        if (params?.region_id) query.append('region_id', params.region_id.toString());
        const suffix = query.toString() ? `?${query.toString()}` : '';
        return fetchAPI<{ product: any; variant_info?: any }>(`/products/${slug}${suffix}`);
      },
      list: (params?: ProductListParams) =>
        fetchAPI<ProductListResponse>(`/products?${toProductListSearch({ ...params, include_filters: false })}`),
      featured: (params?: { region_id?: number }) => {
        const query = new URLSearchParams();
        if (params?.region_id) query.append('region_id', params.region_id.toString());
        const suffix = query.toString() ? `?${query.toString()}` : '';
        return fetchAPI<{ data: any[] }>(`/products/featured${suffix}`);
      },
      new: (params?: { region_id?: number }) => {
        const query = new URLSearchParams();
        if (params?.region_id) query.append('region_id', params.region_id.toString());
        const suffix = query.toString() ? `?${query.toString()}` : '';
        return fetchAPI<{ data: any[] }>(`/products/new${suffix}`);
      },
      sale: (params?: { region_id?: number }) => {
        const query = new URLSearchParams();
        if (params?.region_id) query.append('region_id', params.region_id.toString());
        const suffix = query.toString() ? `?${query.toString()}` : '';
        return fetchAPI<{ data: any[] }>(`/products/sale${suffix}`);
      },
      search: (
        query: string,
        params?: {
          page?: number;
          per_page?: number;
          sort_by?: string;
          sort_order?: 'asc' | 'desc';
          region_id?: number;
        },
      ) => {
        const searchParams = new URLSearchParams();
        searchParams.append('q', query);
        if (params?.page) searchParams.append('page', params.page.toString());
        if (params?.per_page) searchParams.append('per_page', params.per_page.toString());
        if (params?.sort_by) searchParams.append('sort_by', params.sort_by);
        if (params?.sort_order) searchParams.append('sort_order', params.sort_order);
        if (params?.region_id) searchParams.append('region_id', params.region_id.toString());
        return fetchAPI<{ data: any[]; meta: any }>(`/products/search?${searchParams.toString()}`);
      },
      related: (productId: number, params?: { region_id?: number }) => {
        const query = new URLSearchParams();
        if (params?.region_id) query.append('region_id', params.region_id.toString());
        const suffix = query.toString() ? `?${query.toString()}` : '';
        return fetchAPI<{ data: any[] }>(`/products/${productId}/related${suffix}`);
      },
      bundle: (productId: number, params?: { region_id?: number }) => {
        const query = new URLSearchParams();
        if (params?.region_id) query.append('region_id', params.region_id.toString());
        const suffix = query.toString() ? `?${query.toString()}` : '';
        return fetchAPI<{ data: any[] }>(`/products/${productId}/bundle${suffix}`);
      },
    },
    categories: {
      list: () => fetchAPI<{ data: any[] }>('/categories'),
      get: (slug: string) => fetchAPI<{ category: any }>(`/categories/${slug}`),
      tree: () => fetchAPI<{ tree: any[] }>('/categories/tree'),
      menuTree: () => fetchAPI<{ tree: any[] }>('/categories/tree?view=menu'),
    },
    // Комнаты — вторая таксономия; формат совпадает с categories.
    rooms: {
      list: () => fetchAPI<{ data: any[] }>('/rooms'),
      get: (slug: string) => fetchAPI<{ category: any }>(`/rooms/${slug}`),
      tree: () => fetchAPI<{ tree: any[] }>('/rooms/tree'),
      menuTree: () => fetchAPI<{ tree: any[] }>('/rooms/tree?view=menu'),
    },
    sliders: {
      list: () => fetchAPI<{ data: any[] }>('/sliders'),
      get: (slug: string) => fetchAPI<{ slider: any }>(`/sliders/${slug}`),
      home: () => fetchAPI<{ data: HomeSliders }>('/sliders/home'),
    },
    sets: {
      list: (params?: { page?: number; per_page?: number }) => {
        const query = new URLSearchParams();
        if (params?.page) query.append('page', params.page.toString());
        if (params?.per_page) query.append('per_page', params.per_page.toString());
        return fetchAPI<{ data: any[]; meta: any }>(`/sets?${query.toString()}`);
      },
      get: (id: number) => fetchAPI<{ set: any }>(`/sets/${id}`),
    },
    interiorIdeas: {
      list: (params?: { page?: number; per_page?: number }) => {
        const query = new URLSearchParams();
        if (params?.page) query.append('page', params.page.toString());
        if (params?.per_page) query.append('per_page', params.per_page.toString());
        return fetchAPI<{ data: any[]; meta: any }>(`/interior-ideas?${query.toString()}`);
      },
    },
  };
}
