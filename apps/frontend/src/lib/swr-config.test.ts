import { afterEach, describe, expect, it, vi } from 'vitest';
import { swrConfig } from './swr-config';

afterEach(() => {
  vi.useRealTimers();
});

describe('SWR Retry-After scheduling', () => {
  it('does not retry a 429 before the server Retry-After expires', async () => {
    vi.useFakeTimers();
    const revalidate = vi.fn();
    const onErrorRetry = swrConfig.onErrorRetry!;

    onErrorRetry(
      Object.assign(new Error('rate limited'), { status: 429, retryAfter: 45 }),
      '/api/orders',
      swrConfig,
      revalidate,
      { retryCount: 0, dedupe: true },
    );

    await vi.advanceTimersByTimeAsync(45_099);
    expect(revalidate).not.toHaveBeenCalled();

    await vi.advanceTimersByTimeAsync(1);
    expect(revalidate).toHaveBeenCalledWith({ retryCount: 1, dedupe: true });
  });

  it('keeps the existing retry interval for non-429 errors', async () => {
    vi.useFakeTimers();
    const revalidate = vi.fn();
    const onErrorRetry = swrConfig.onErrorRetry!;

    onErrorRetry(
      Object.assign(new Error('server error'), { status: 500 }),
      '/api/products',
      swrConfig,
      revalidate,
      { retryCount: 0, dedupe: true },
    );

    await vi.advanceTimersByTimeAsync(7_999);
    expect(revalidate).not.toHaveBeenCalled();

    await vi.advanceTimersByTimeAsync(1);
    expect(revalidate).toHaveBeenCalledTimes(1);
  });
});
