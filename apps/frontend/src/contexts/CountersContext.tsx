import { startTransition, useState, useEffect, useCallback, useMemo, useRef, type ReactNode } from 'react';
import { api } from '../lib/api';
import { runSessionRead, sessionWriteVersion, STOREFRONT_SESSION_CHANGED, STOREFRONT_DATA_CHANGED } from '../lib/session-queue';
import { useStorefrontReader } from './ssr-context';
import { CountersContext, type CountersContextType } from './counters-context';

interface CountersProviderProps {
  children: ReactNode;
  initialCounters?: {
    cartCount: number;
    wishlistCount: number;
    compareCount: number;
  };
}

export function CountersProvider({ children, initialCounters }: CountersProviderProps) {
  const storefrontRead = useStorefrontReader();
  const [cartCount, setCartCount] = useState(initialCounters?.cartCount || 0);
  const [wishlistCount, setWishlistCount] = useState(initialCounters?.wishlistCount || 0);
  const [compareCount, setCompareCount] = useState(initialCounters?.compareCount || 0);
  const [isLoading, setIsLoading] = useState(!initialCounters);
  const [error, setError] = useState<unknown>(null);
  const [hasLoaded, setHasLoaded] = useState(Boolean(initialCounters));
  const inFlightRef = useRef<Promise<void> | null>(null);
  const loadedRef = useRef(Boolean(initialCounters));
  const refreshVersionRef = useRef(-1);
  const lastRefreshAtRef = useRef(0);

  const setCartCountValue = useCallback((count: number) => {
    setCartCount(Math.max(0, count));
  }, []);

  const bumpCartCount = useCallback((delta: number) => {
    if (delta === 0) return;
    setCartCount((prev) => Math.max(0, prev + delta));
  }, []);

  const bumpWishlistCount = useCallback((delta: number) => {
    setWishlistCount((prev) => Math.max(0, prev + delta));
  }, []);

  const bumpCompareCount = useCallback((delta: number) => {
    setCompareCount((prev) => Math.max(0, prev + delta));
  }, []);

  const refreshAllCounts = useCallback((initial = false, force = false): Promise<void> => {
    if (inFlightRef.current) {
      // A new session may arrive during a request. Queue a fresh read rather
      // than applying the old account's counters or dropping the signal.
      return force && refreshVersionRef.current !== sessionWriteVersion()
        ? inFlightRef.current.then(() => refreshAllCounts(initial, false))
        : inFlightRef.current;
    }
    if (!force && Date.now() - lastRefreshAtRef.current < 10_000) return Promise.resolve();
    const version = sessionWriteVersion();
    refreshVersionRef.current = version;
    lastRefreshAtRef.current = Date.now();
    const publish = (commit: () => void) => initial ? startTransition(commit) : commit();
    const load = async () => {
      publish(() => setIsLoading(!loadedRef.current));
      try {
        const fallback = () => runSessionRead(() => api.counters.all(), '/api/counters');
        const data = await (initial && storefrontRead ? storefrontRead('counters', (value) => value, fallback) : fallback());
        if (version !== sessionWriteVersion()) {
          lastRefreshAtRef.current = 0;
          // Reconcile after queued changes if this was the first read; known
          // optimistic counters stay visible until the next refresh.
          if (!loadedRef.current) queueMicrotask(() => void refreshAllCounts(initial));
          return;
        }
        loadedRef.current = true;
        publish(() => {
          setHasLoaded(true);
          setError(null);
          setCartCountValue(data.cart || 0);
          setWishlistCount(data.wishlist || 0);
          setCompareCount(data.compare || 0);
        });
      } catch (problem) {
        publish(() => setError(problem));
        lastRefreshAtRef.current = 0;
      } finally {
        inFlightRef.current = null;
        publish(() => setIsLoading(false));
      }
    };
    inFlightRef.current = load();
    return inFlightRef.current;
  }, [setCartCountValue, storefrontRead]);

  // Legacy per-counter refresh callers now share the aggregate request.
  const refreshCartCount = useCallback(() => refreshAllCounts(false, true), [refreshAllCounts]);
  const refreshWishlistCount = refreshCartCount;
  const refreshCompareCount = refreshCartCount;

  useEffect(() => {
    if (!initialCounters) void refreshAllCounts(true);
  }, [refreshAllCounts, initialCounters]);

  useEffect(() => {
    const handleSessionChanged = () => {
      loadedRef.current = false;
      setHasLoaded(false);
      setIsLoading(true);
      setCartCountValue(0);
      setWishlistCount(0);
      setCompareCount(0);
      lastRefreshAtRef.current = 0;
      void refreshAllCounts(true, true);
    };
    const handleDataChanged = () => {
      lastRefreshAtRef.current = 0;
      void refreshAllCounts(false, true);
    };
    window.addEventListener(STOREFRONT_SESSION_CHANGED, handleSessionChanged);
    window.addEventListener(STOREFRONT_DATA_CHANGED, handleDataChanged);
    return () => {
      window.removeEventListener(STOREFRONT_SESSION_CHANGED, handleSessionChanged);
      window.removeEventListener(STOREFRONT_DATA_CHANGED, handleDataChanged);
    };
  }, [refreshAllCounts, setCartCountValue]);

  const value: CountersContextType = useMemo(
    () => ({
      cartCount,
      wishlistCount,
      compareCount,
      isLoading,
      error,
      hasLoaded,
      setCartCount: setCartCountValue,
      bumpCartCount,
      bumpWishlistCount,
      bumpCompareCount,
      refreshCartCount,
      refreshWishlistCount,
      refreshCompareCount,
      refreshAllCounts,
    }),
    [
      cartCount,
      wishlistCount,
      compareCount,
      isLoading,
      error,
      hasLoaded,
      setCartCountValue,
      bumpCartCount,
      bumpWishlistCount,
      bumpCompareCount,
      refreshCartCount,
      refreshWishlistCount,
      refreshCompareCount,
      refreshAllCounts,
    ],
  );

  return <CountersContext.Provider value={value}>{children}</CountersContext.Provider>;
}
