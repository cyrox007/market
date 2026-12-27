import { clearOwnPushDevice } from '../lib/customer-push';
import { useState, useEffect, useCallback, useRef, useMemo, type ReactNode } from 'react';
import { api, type User, type RegistrationData, type VerifiedRegistrationData, type ProfileUpdateData } from '../lib/api';
import { AuthContext, type AuthContextType } from './auth-context';
import { useStorefrontReader } from './ssr-context';
import { runSessionRead, runSessionTask, STOREFRONT_SESSION_CHANGED, STOREFRONT_DATA_CHANGED, subscribeSessionChanges } from '../lib/session-queue';
import { useSWRConfig } from 'swr';

interface AuthProviderProps {
  children: ReactNode;
  initialUser?: User | null;
  /** Сервер уже определил состояние авторизации (в т.ч. что гость не авторизован) — не дёргаем /auth/me на монтировании. */
  authChecked?: boolean;
}

export function AuthProvider({
  children,
  initialUser = null,
  authChecked = false,
}: AuthProviderProps) {
  const storefrontRead = useStorefrontReader();
  const { mutate } = useSWRConfig();
  const [sessionRevision, setSessionRevision] = useState(0);
  const [user, setUser] = useState<User | null>(initialUser);
  const [isLoading, setIsLoading] = useState(!initialUser && !authChecked);
  const isRefreshingRef = useRef(false);
  const authReadRevision = useRef(0);

  const refreshUser = useCallback(async (force = false, initial = false) => {
    // Предотвращаем параллельные запросы
    if (isRefreshingRef.current && !force) {
      return;
    }

    isRefreshingRef.current = true;
    const revision = ++authReadRevision.current;
    try {
      const fallback = () => runSessionRead(() => api.auth.me(), '/api/auth/me').then((response) => response.user);
      const current = await (initial && storefrontRead ? storefrontRead('user', (value) => value, fallback) : fallback());
      if (revision === authReadRevision.current) setUser(current);
    } catch (error: any) {
      if (revision === authReadRevision.current && error?.status === 401) {
        setUser(null);
      }
    } finally {
      if (revision === authReadRevision.current) isRefreshingRef.current = false;
    }
  }, [storefrontRead]);

  useEffect(() => {
    // Если есть initialUser или сервер уже проверил авторизацию (в т.ч. гость) — не загружаем повторно
    if (initialUser || authChecked) {
      setIsLoading(false);
      return;
    }

    // Загружаем пользователя при монтировании только если нет initialUser
    let mounted = true;

    refreshUser(false, true)
      .then(() => {
        if (mounted) {
          setIsLoading(false);
        }
      })
      .catch(() => {
        if (mounted) {
          setIsLoading(false);
        }
      });

    return () => {
      mounted = false;
    };
  }, [refreshUser, initialUser, authChecked]);

  const refreshSessionData = useCallback(() => {
    // Session-changing operations supersede any read started for the previous buyer.
    setSessionRevision((revision) => revision + 1);
    authReadRevision.current += 1;
    isRefreshingRef.current = false;
    storefrontRead?.restart();
    void mutate((key) => typeof key === 'string' &&
      (key === '/api/wishlist' || key === '/api/compare' || key === '/api/cart' || key.startsWith('/api/cart?')),
      undefined, { revalidate: true }).catch(() => {});
    window.dispatchEvent(new Event(STOREFRONT_SESSION_CHANGED));
  }, [mutate, storefrontRead]);

  useEffect(() => subscribeSessionChanges((changed) => {
    if (changed.has('auth')) {
      // Clear previous-account data before requesting the new snapshot.
      setUser(null);
      setIsLoading(true);
      refreshSessionData();
      const refresh = refreshUser(true, true);
      const revision = authReadRevision.current;
      void refresh.finally(() => {
        if (revision === authReadRevision.current) setIsLoading(false);
      });
      return;
    }
    void mutate((key) => typeof key === 'string' && (
      (changed.has('cart') && (key === '/api/cart' || key.startsWith('/api/cart?'))) ||
      (changed.has('wishlist') && key === '/api/wishlist') ||
      (changed.has('compare') && key === '/api/compare')
    )).catch(() => {});
    window.dispatchEvent(new Event(STOREFRONT_DATA_CHANGED));
  }), [mutate, refreshSessionData, refreshUser]);

  const login = useCallback(async (email: string, password: string) => {
    const response = await runSessionTask(() => api.auth.login(email, password));
    await clearOwnPushDevice();
    // Устанавливаем пользователя сразу после успешного логина
    setUser(response.user);
    setIsLoading(false);
    refreshSessionData();
  }, [refreshSessionData]);

  const register = useCallback(
    async (data: RegistrationData | VerifiedRegistrationData) => {
      const response = await runSessionTask(() => api.auth.register(data));
      await clearOwnPushDevice();
      const authenticated = response.authenticated !== false;
      setUser(authenticated ? response.user : null);
      setIsLoading(false);
      refreshSessionData();
      return authenticated;
    },
    [refreshSessionData],
  );

  const logout = useCallback(async () => {
    try {
      await runSessionTask(() => api.auth.logout());
      setIsLoading(false);
      refreshSessionData();
    } catch (error) {
      // Игнорируем ошибки при выходе
    } finally {
      await clearOwnPushDevice();
      setUser(null);
    }
  }, [refreshSessionData]);

  const updateProfile = useCallback(async (data: ProfileUpdateData) => {
    const response = await api.auth.updateProfile(data);
    setUser(response.user);
  }, []);

  // Мемоизируем value, чтобы избежать лишних ререндеров
  const value: AuthContextType = useMemo(
    () => ({
      user,
      isLoading,
      sessionRevision,
      isAuthenticated: !!user,
      login,
      register,
      logout,
      updateProfile,
      refreshUser,
    }),
    [user, isLoading, sessionRevision, login, register, logout, updateProfile, refreshUser],
  );

  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>;
}
