import { afterEach, describe, expect, it, vi } from 'vitest';
import { clearRateLimitCooldowns } from './api-error';
import { swrFetcher } from './swr-fetcher';

afterEach(() => {
  clearRateLimitCooldowns();
  vi.unstubAllGlobals();
});

describe('swrFetcher API errors', () => {
  it('uses the shared Retry-After error contract', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue(
        new Response(JSON.stringify({ message: 'Too Many Requests', retry_after: 30 }), {
          status: 429,
          headers: { 'content-type': 'application/json', 'Retry-After': '45' },
        }),
      ),
    );

    await expect(swrFetcher('https://api.example.test/api/v1/orders'))
      .rejects.toMatchObject({ status: 429, retryAfter: 45 });
  });

  it('normalizes HTTP 200 HTML instead of throwing a raw JSON SyntaxError', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue(
        new Response('<html>gateway</html>', {
          status: 200,
          headers: { 'content-type': 'text/html' },
        }),
      ),
    );

    await expect(swrFetcher('https://api.example.test/api/v1/products'))
      .rejects.toMatchObject({ status: 502, code: 'invalid_api_response' });
  });
});
