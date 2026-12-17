import { afterEach, describe, expect, it } from 'vitest';
import {
  apiErrorMessage,
  assertApiCooldown,
  parseApiResponse,
  parseRetryAfter,
  rateLimitGroupForUrl,
  registerApiCooldown,
  resetApiCooldowns,
} from './api-error';

describe('текст ошибки API', () => {
  it('сообщение бэка — в первую очередь', () => {
    expect(apiErrorMessage({ data: { message: 'Нет на складе' } }, 'Ошибка')).toBe('Нет на складе');
  });

  it('без сообщения бэка — запасной; технический текст Error («API Error: 500») не показываем', () => {
    expect(apiErrorMessage(new Error('API Error: 500 Server Error'), 'Ошибка')).toBe('Ошибка');
    expect(apiErrorMessage(undefined, 'Ошибка')).toBe('Ошибка');
    expect(apiErrorMessage({ data: {} }, 'Ошибка')).toBe('Ошибка');
  });

  it('не строка вместо сообщения — запасной текст', () => {
    expect(apiErrorMessage({ data: { message: { a: 1 } } }, 'Ошибка')).toBe('Ошибка');
  });
});


describe('Retry-After', () => {
  const now = Date.UTC(2026, 11, 17, 10, 0, 0);

  it('parses delta-seconds and HTTP-date', () => {
    expect(parseRetryAfter('45', undefined, now)).toBe(45);
    expect(parseRetryAfter(new Date(now + 45_000).toUTCString(), undefined, now)).toBe(45);
  });

  it('uses retry_after JSON value and safe fallback', () => {
    expect(parseRetryAfter(null, 25, now)).toBe(25);
    expect(parseRetryAfter('invalid', '30', now)).toBe(30);
    expect(parseRetryAfter(null, undefined, now)).toBe(60);
  });
});

describe('API response normalization', () => {
  it('preserves Retry-After on 429 without exposing an HTML gateway body', async () => {
    const response = new Response('<html>gateway failure</html>', {
      status: 429,
      headers: { 'content-type': 'text/html', 'Retry-After': '45' },
    });
    const error = await parseApiResponse(response, 'https://api.example.test/api/v1/address-directory/localities')
      .catch((value: unknown) => value as Error & { status: number; retryAfter: number });

    expect(error).toMatchObject({ status: 429, retryAfter: 45 });
    expect(error.message).not.toContain('<html>');
    expect(error.message).not.toContain('gateway failure');
  });

  it('normalizes HTTP 200 HTML into a controlled upstream error', async () => {
    const error = await parseApiResponse(
      new Response('<html>Beget gateway page</html>', {
        status: 200,
        headers: { 'content-type': 'text/html' },
      }),
    ).catch((value: unknown) => value as Error & { status: number; code: string });

    expect(error).toMatchObject({ status: 502, code: 'UPSTREAM_INVALID_RESPONSE' });
    expect(error.message).not.toContain('<html>');
  });
});

describe('client rate-limit cooldown', () => {
  afterEach(() => resetApiCooldowns());

  it('shares cooldown between routes in the same rate-limit group only', () => {
    const directoryUrl = 'https://api.example.test/api/v1/address-directory/localities?q=Липецк';
    const regionsUrl = 'https://api.example.test/api/v1/localities/regions';
    const unrelatedUrl = 'https://api.example.test/api/v1/products';

    expect(rateLimitGroupForUrl(directoryUrl)).toBe('address-directory');
    registerApiCooldown(directoryUrl, 45, 1_000, true);

    let cooldownError: unknown;
    try {
      assertApiCooldown(regionsUrl, 2_000, true);
    } catch (error) {
      cooldownError = error;
    }
    expect(cooldownError).toMatchObject({ status: 429, retryAfter: 44 });
    expect(() => assertApiCooldown(unrelatedUrl, 2_000, true)).not.toThrow();
    expect(() => assertApiCooldown(regionsUrl, 46_000, true)).not.toThrow();
  });
});
