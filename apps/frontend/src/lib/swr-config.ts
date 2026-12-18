import type { SWRConfiguration } from 'swr';
import { swrFetcher } from './swr-fetcher';
import { ssrToSwrFallback } from '../utils/ssr-to-swr';

/** Кэш из SSR: при гидрации данные уже есть, не дергаем API каждые 1.5 сек */
function getSSRFallback(): Record<string, any> {
  if (typeof window === 'undefined') return {};

  const initialState = (window as any).__INITIAL_STATE__;
  if (!initialState) return {};

  const fallback = ssrToSwrFallback(initialState);

  if (initialState.home) {
    if (initialState.home.newProducts) {
      fallback['/api/products/new'] = { data: initialState.home.newProducts };
    }
    if (initialState.home.featuredProducts) {
      fallback['/api/products/featured'] = { data: initialState.home.featuredProducts };
    }
    if (initialState.home.saleProducts) {
      fallback['/api/products/sale'] = { data: initialState.home.saleProducts };
    }
  }

  return fallback;
}

/** 429 повторяем только после срока, указанного сервером. */
export function swrRetryDelay(error: any, fallbackIntervalMs = 8000): number {
  if (error?.status !== 429) return fallbackIntervalMs;

  const retryAfterMs = Number(error.retryAfterMs);
  if (Number.isFinite(retryAfterMs) && retryAfterMs > 0) {
    return Math.max(1000, Math.ceil(retryAfterMs));
  }

  const retryAfterSeconds = Number(error.retryAfter);
  if (Number.isFinite(retryAfterSeconds) && retryAfterSeconds > 0) {
    return Math.max(1000, Math.ceil(retryAfterSeconds * 1000));
  }

  return 60_000;
}

export const swrConfig: SWRConfiguration = {
  fetcher: swrFetcher,
  fallback: typeof window !== 'undefined' ? getSSRFallback() : {},
  revalidateOnFocus: false,
  revalidateOnReconnect: true,
  revalidateIfStale: true,
  refreshInterval: 0, // Poll only where the business workflow explicitly requires it.
  dedupingInterval: 15_000, // 15 сек дедуп — не дергать один и тот же ключ при переходах
  focusThrottleInterval: 10_000,
  errorRetryCount: 2,
  errorRetryInterval: 8000,
  shouldRetryOnError: (error: any) => {
    if (error?.status >= 400 && error?.status < 500) {
      return error?.status === 408 || error?.status === 429;
    }
    return true;
  },
  onErrorRetry: (error, _key, config, revalidate, { retryCount }) => {
    const maxRetries = typeof config.errorRetryCount === 'number' ? config.errorRetryCount : 0;
    if (retryCount >= maxRetries) return;

    const fallbackInterval =
      typeof config.errorRetryInterval === 'number' ? config.errorRetryInterval : 8000;
    const delay = swrRetryDelay(error, fallbackInterval);
    setTimeout(() => revalidate({ retryCount }), delay);
  },
};

export function createSwrConfig(customFallback?: Record<string, any>): SWRConfiguration {
  const ssrFallback = getSSRFallback();
  return {
    ...swrConfig,
    fallback: {
      ...ssrFallback,
      ...customFallback,
    },
  };
}
