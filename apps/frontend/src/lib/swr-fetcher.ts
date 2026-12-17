import {
  createApiHttpError,
  createInvalidApiResponseError,
  createRateLimitCooldownError,
  getRateLimitCooldownMs,
  isJsonContentType,
  rememberRateLimitCooldown,
  retryAfterMsFromResponse,
} from './api-error';

/**
 * SWR Fetcher - кастомный fetcher для SWR с поддержкой API клиента
 *
 * SWR ключи должны быть в формате, который можно распарсить для вызова правильного API метода
 * Это будет обрабатываться в конкретных компонентах через кастомные fetcher функции
 */

/**
 * Базовый fetcher для SWR (используется как fallback)
 * В большинстве случаев компоненты будут использовать кастомные fetcher функции
 */
export async function swrFetcher<T>(key: string): Promise<T> {
  // Для прямых URL запросов
  if (key.startsWith('http://') || key.startsWith('https://')) {
    const cooldownMs =
      typeof window !== 'undefined' ? getRateLimitCooldownMs(key, 'GET') : 0;
    if (cooldownMs > 0) throw createRateLimitCooldownError(cooldownMs);

    const response = await fetch(key, {
      credentials: 'include',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
      },
    });
    const responseHeaders = { get: (name: string) => response.headers?.get?.(name) ?? null };

    if (!response.ok) {
      let data: unknown = null;
      if (isJsonContentType(responseHeaders.get('content-type'))) {
        try {
          data = await response.json();
        } catch {
          // Не подменяем HTTP-статус ошибкой парсинга.
        }
      }

      const retryAfterMs =
        response.status === 429 ? retryAfterMsFromResponse(responseHeaders, data) : undefined;
      const error = createApiHttpError(
        response.status,
        response.statusText,
        data,
        retryAfterMs,
      );
      if (response.status === 429 && typeof window !== 'undefined') {
        rememberRateLimitCooldown(key, 'GET', error.retryAfterMs ?? 60_000);
      }
      throw error;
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
  }
  // Для ключей вида /api/* - это должно обрабатываться в компонентах
  // с кастомными fetcher функциями
  throw new Error(`Unsupported SWR key format: ${key}. Use custom fetcher in components.`);
}
