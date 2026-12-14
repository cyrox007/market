import { useState, useEffect, useCallback, useMemo, useRef, type ReactNode } from 'react';
import { api } from '../lib/api';
import { runSessionRead, STOREFRONT_SESSION_CHANGED } from '../lib/session-queue';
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
  const inFlightRef = useRef(false);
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

  const refreshCartCount = useCallback(async () => {
    try {
      const data = await runSessionRead(() => api.cart.count());
      setCartCountValue(data.count || 0);
    } catch {
      setCartCountValue(0);
    }
  }, [setCartCountValue]);

  const refreshWishlistCount = useCallback(async () => {
    try {
      const data = await runSessionRead(() => api.wishlist.count());
      const newCount = data.count || 0;
      setWishlistCount(newCount);
    } catch {
      setWishlistCount(0);
    }
  }, []);

  const refreshCompareCount = useCallback(async () => {
    try {
      const data = await runSessionRead(() => api.compare.count());
      const newCount = data.count || 0;
      setCompareCount(newCount);
    } catch {
      setCompareCount(0);
    }
  }, []);

  const refreshAllCounts = useCallback(async (initial = false) => {
    const now = Date.now();
    if (inFlightRef.current) return;
    // Защита от частых повторных вызовов (focus/visibility/interval).
    if (now - lastRefreshAtRef.current < 10_000) return;

    try {
      inFlightRef.current = true;
      lastRefreshAtRef.current = now;
      setIsLoading(!hasLoaded);
      // Один запрос вместо трёх: корзина + избранное + сравнение.
      const fallback = () => runSessionRead(() => api.counters.all());
      const data = await (initial && storefrontRead ? storefrontRead('counters', (value) => value, fallback) : fallback());
      setError(null);
      setHasLoaded(true);
      setCartCountValue(data.cart || 0);
      setWishlistCount(data.wishlist || 0);
      setCompareCount(data.compare || 0);
    } catch (error) {
      setError(error);
      // A failed first request must not block the user's immediate retry.
      lastRefreshAtRef.current = 0;
    } finally {
      inFlightRef.current = false;
      setIsLoading(false);
    }
  }, [setCartCountValue, hasLoaded, storefrontRead]);

  // Загружаем счетчики при монтировании только если нет initialCounters
  useEffect(() => {
    if (initialCounters) {
      setIsLoading(false);
      return;
    }
    refreshAllCounts(true);
  }, [refreshAllCounts, initialCounters]);

  // Обновляем счетчики при возвращении на вкладку
  useEffect(() => {
    const handleVisibility = () => {
      if (document.visibilityState === 'visible') {
        refreshAllCounts();
      }
    };
    const handleSessionChanged = () => {
      lastRefreshAtRef.current = 0;
      void refreshAllCounts();
    };
    document.addEventListener('visibilitychange', handleVisibility);
    window.addEventListener(STOREFRONT_SESSION_CHANGED, handleSessionChanged);
    return () => {
      document.removeEventListener('visibilitychange', handleVisibility);
      window.removeEventListener(STOREFRONT_SESSION_CHANGED, handleSessionChanged);
    };
  }, [refreshAllCounts]);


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
