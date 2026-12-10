import { useState, useEffect, useCallback, useRef, useMemo, type ReactNode } from 'react';
import { api, type User, type RegistrationData, type VerifiedRegistrationData, type ProfileUpdateData } from '../lib/api';
import { AuthContext, type AuthContextType } from './auth-context';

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
  const [user, setUser] = useState<User | null>(initialUser);
  const [isLoading, setIsLoading] = useState(!initialUser && !authChecked);
  const isRefreshingRef = useRef(false);

  const refreshUser = useCallback(async (force = false) => {
    // Предотвращаем параллельные запросы
    if (isRefreshingRef.current && !force) {
      return;
    }

    isRefreshingRef.current = true;
    try {
      const response = await api.auth.me();
      setUser(response.user);
    } catch (error: any) {
      if (error?.status === 401) {
        setUser(null);
      }
    } finally {
      isRefreshingRef.current = false;
    }
  }, []);

  useEffect(() => {
    // Если есть initialUser или сервер уже проверил авторизацию (в т.ч. гость) — не загружаем повторно
    if (initialUser || authChecked) {
      setIsLoading(false);
      return;
    }

    // Загружаем пользователя при монтировании только если нет initialUser
    let mounted = true;

    refreshUser()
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

  const login = useCallback(async (email: string, password: string) => {
    const response = await api.auth.login(email, password);
    // Устанавливаем пользователя сразу после успешного логина
    setUser(response.user);
    setIsLoading(false);
  }, []);

  const register = useCallback(
    async (data: RegistrationData | VerifiedRegistrationData) => {
      const response = await api.auth.register(data);
      const authenticated = response.authenticated !== false;
      setUser(authenticated ? response.user : null);
      return authenticated;
    },
    [],
  );

  const logout = useCallback(async () => {
    try {
      await api.auth.logout();
    } catch (error) {
      // Игнорируем ошибки при выходе
    } finally {
      setUser(null);
    }
  }, []);

  const updateProfile = useCallback(async (data: ProfileUpdateData) => {
    const response = await api.auth.updateProfile(data);
    setUser(response.user);
  }, []);

  // Мемоизируем value, чтобы избежать лишних ререндеров
  const value: AuthContextType = useMemo(
    () => ({
      user,
      isLoading,
      isAuthenticated: !!user,
      login,
      register,
      logout,
      updateProfile,
      refreshUser,
    }),
    [user, isLoading, login, register, logout, updateProfile, refreshUser],
  );

  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>;
}
