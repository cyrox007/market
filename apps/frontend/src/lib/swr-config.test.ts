import { afterEach, describe, expect, it, vi } from 'vitest';
import { swrConfig, swrRetryDelay } from './swr-config';

describe('SWR Retry-After', () => {
  afterEach(() => vi.useRealTimers());

  it('использует серверное время ожидания для 429', () => {
    expect(swrRetryDelay({ status: 429, retryAfter: 45 }, 8_000)).toBe(45_000);
    expect(swrRetryDelay({ status: 429, retryAfterMs: 12_500 }, 8_000)).toBe(12_500);
    expect(swrRetryDelay({ status: 429 }, 8_000)).toBe(60_000);
  });

  it('не запускает повтор SWR раньше Retry-After', async () => {
    vi.useFakeTimers();
    const revalidate = vi.fn();
    const onErrorRetry = swrConfig.onErrorRetry as any;

    onErrorRetry(
      { status: 429, retryAfterMs: 45_000 },
      '/api/products',
      swrConfig,
      revalidate,
      { retryCount: 0 },
    );

    await vi.advanceTimersByTimeAsync(44_999);
    expect(revalidate).not.toHaveBeenCalled();

    await vi.advanceTimersByTimeAsync(1);
    expect(revalidate).toHaveBeenCalledTimes(1);
    expect(revalidate).toHaveBeenCalledWith({ retryCount: 0 });
  });
});
