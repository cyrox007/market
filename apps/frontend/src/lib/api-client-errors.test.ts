import { afterEach, describe, expect, it, vi } from 'vitest';
import { clearRateLimitCooldowns } from './api-error';
import { api } from './api';

afterEach(() => {
  clearRateLimitCooldowns();
  vi.unstubAllGlobals();
});

describe('browser API error normalization', () => {
  it('preserves Retry-After on 429 and hides HTML gateway content', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue(
        new Response('<html>gateway internals</html>', {
          status: 429,
          headers: { 'content-type': 'text/html', 'Retry-After': '45' },
        }),
      ),
    );

    const request = api.products.get('retry-after-test');
    const error = await request.catch((value: Error) => value);
    expect(error).toMatchObject({ status: 429, retryAfter: 45 });
    expect(error.message).not.toContain('<html>');
    expect(error.message).not.toContain('gateway internals');
  });

  it('normalizes a successful HTML response as an upstream error', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue(
        new Response('<html>gateway</html>', {
          status: 200,
          headers: { 'content-type': 'text/html' },
        }),
      ),
    );

    await expect(api.products.get('html-test'))
      .rejects.toMatchObject({ status: 502, code: 'invalid_api_response' });
  });
});
