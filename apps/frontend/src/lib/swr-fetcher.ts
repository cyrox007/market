/**
 * SWR Fetcher - кастомный fetcher для SWR с общей обработкой ошибок API.
 */
import { assertApiCooldown, parseApiResponse } from './api-error';

/** Базовый fetcher для прямых URL запросов. */
export async function swrFetcher<T>(key: string): Promise<T> {
  if (key.startsWith('http://') || key.startsWith('https://')) {
    assertApiCooldown(key);
    const response = await fetch(key, {
      credentials: 'include',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
      },
    });
    return parseApiResponse<T>(response, key);
  }

  throw new Error('Unsupported SWR key format: ' + key + '. Use custom fetcher in components.');
}
