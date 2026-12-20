import { renderHook } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { useListingPricingContext } from './useListingPricingContext';

const state = vi.hoisted(() => ({
  offer: null as string | null,
  auth: { user: { id: 1 } as { id: number } | null, isLoading: false, sessionRevision: 0 },
  ssr: { authChecked: true, user: { id: 1 }, privateOfferContext: null as string | null },
}));

vi.mock('react-router-dom', () => ({
  useSearchParams: () => [{ get: () => state.offer }],
}));
vi.mock('./useAuth', () => ({ useAuth: () => state.auth }));
vi.mock('../contexts/ssr-context', () => ({ useSSR: () => state.ssr }));

beforeEach(() => {
  state.offer = null;
  state.auth = { user: { id: 1 }, isLoading: false, sessionRevision: 0 };
  state.ssr = { authChecked: true, user: { id: 1 }, privateOfferContext: null };
});

describe('listing pricing identity', () => {
  it('refuses an authenticated SSR snapshot after logout, account swap or relogin', () => {
    const { result, rerender } = renderHook(useListingPricingContext);
    const original = result.current.key;
    expect(result.current.canUseSsr).toBe(true);
    for (const [user, sessionRevision] of [[null, 1], [{ id: 2 }, 2], [{ id: 1 }, 3]] as const) {
      state.auth = { user, sessionRevision, isLoading: false };
      rerender();
      expect(result.current.canUseSsr).toBe(false);
      expect(result.current.key).not.toBe(original);
    }
  });

  it('waits for verified auth and binds the private offer without including arbitrary URL text', () => {
    state.auth.isLoading = true;
    const { result, rerender } = renderHook(useListingPricingContext);
    expect(result.current.canUseSsr).toBe(false);
    state.auth.isLoading = false;
    state.offer = '42';
    rerender();
    expect(result.current.canUseSsr).toBe(false);
    state.ssr.privateOfferContext = '42';
    rerender();
    expect(result.current.canUseSsr).toBe(true);
    state.offer = 'untrusted-text';
    rerender();
    expect(result.current.canUseSsr).toBe(false);
    expect(result.current.key).not.toContain('untrusted-text');
  });
});
