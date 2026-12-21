import { afterEach, describe, expect, it, vi } from 'vitest';
import { snapshotTime } from './viewFreshness';
import { listingCacheIsFresh } from './pageKey';

afterEach(() => {
  vi.useRealTimers();
  vi.unstubAllGlobals();
});

describe('listing document freshness', () => {
  it('only ages the browser copy across client navigation', () => {
    vi.useFakeTimers();
    vi.setSystemTime(20_000);
    const response = {};
    expect(snapshotTime(response)).toBe(20_000);
    vi.setSystemTime(36_000);
    expect(listingCacheIsFresh({ loadedAt: snapshotTime(response) })).toBe(false);
  });

  it('rendering a reused SSR payload never produces different HTML merely because another request used the same object', () => {
    vi.stubGlobal('window', undefined);
    vi.useFakeTimers();
    vi.setSystemTime(20_000);
    const response = {};
    expect(snapshotTime(response)).toBe(20_000);
    vi.setSystemTime(36_000);
    expect(listingCacheIsFresh({ loadedAt: snapshotTime(response) })).toBe(true);
  });
});
