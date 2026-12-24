import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { api } from './api';
import { clearRateLimitCooldowns } from './api-error';
import { swrFetcher } from './swr-fetcher';

const tooManyRequests = (retryAfter: string, retryAfterBody: number) => ({
  ok: false,
  status: 429,
  statusText: 'Too Many Requests',
  headers: {
    get: (name: string) => {
      if (name.toLowerCase() === 'content-type') return 'application/json';
      if (name.toLowerCase() === 'retry-after') return retryAfter;
      return null;
    },
  },
  json: async () => ({
    message: 'Слишком много запросов.',
    retry_after: retryAfterBody,
  }),
});

const ok = (body: unknown) => ({
  ok: true,
  status: 200,
  statusText: 'OK',
  headers: {
    get: (name: string) =>
      name.toLowerCase() === 'content-type' ? 'application/json' : null,
  },
  json: async () => body,
});

describe('API rate-limit cooldown', () => {
  beforeEach(() => {
    clearRateLimitCooldowns();
    vi.useFakeTimers();
    vi.stubGlobal('window', { location: { search: '' } });
  });

  afterEach(() => {
    clearRateLimitCooldowns();
    vi.useRealTimers();
    vi.unstubAllGlobals();
  });

  it('не отправляет повторный запрос в ту же rate-limit группу до Retry-After', async () => {
    const fetchMock = vi.fn()
      .mockResolvedValueOnce(tooManyRequests('45', 45))
      .mockResolvedValueOnce(ok({ data: [] }));
    vi.stubGlobal('fetch', fetchMock);

    await expect(api.addressDirectory.regions()).rejects.toMatchObject({
      status: 429,
      retryAfter: 45,
      retryAfterMs: 45_000,
    });

    await expect(api.addressDirectory.localities({ q: 'Липецк' })).rejects.toMatchObject({
      status: 429,
      isRateLimitCooldown: true,
      retryAfter: 45,
    });
    expect(fetchMock).toHaveBeenCalledTimes(1);

    await vi.advanceTimersByTimeAsync(45_001);
    await expect(api.addressDirectory.localities({ q: 'Липецк' })).resolves.toEqual({ data: [] });
    expect(fetchMock).toHaveBeenCalledTimes(2);
  });

  it('не включает HTML-тело шлюза в сообщение ошибки', async () => {
    const fetchMock = vi.fn().mockResolvedValue({
      ok: false,
      status: 502,
      statusText: 'Bad Gateway',
      headers: { get: (name: string) => name.toLowerCase() === 'content-type' ? 'text/html' : null },
      text: async () => '<html>gateway error</html>',
    });
    vi.stubGlobal('fetch', fetchMock);

    const error = await api.products.get('test-product').catch((value) => value);
    expect(error).toMatchObject({ status: 502 });
    expect(error.message).not.toContain('<html>');
  });

  it('нормализует HTTP 200 с HTML вместо JSON', async () => {
    const fetchMock = vi.fn().mockResolvedValue({
      ok: true,
      status: 200,
      headers: { get: () => 'text/html' },
      json: async () => { throw new SyntaxError('Unexpected token < in JSON'); },
    });
    vi.stubGlobal('fetch', fetchMock);

    await expect(api.products.get('test-product')).rejects.toMatchObject({
      status: 502,
      code: 'invalid_api_response',
    });
  });

  it('прямой SWR fetcher сохраняет Retry-After', async () => {
    const fetchMock = vi.fn().mockResolvedValue(tooManyRequests('30', 30));
    vi.stubGlobal('fetch', fetchMock);

    await expect(swrFetcher('https://example.test/api/v1/localities/regions')).rejects.toMatchObject({
      status: 429,
      retryAfter: 30,
      retryAfterMs: 30_000,
    });
  });
});
