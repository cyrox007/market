import { createContext } from 'react';
import type { User, RegistrationData, VerifiedRegistrationData, ProfileUpdateData } from '../lib/api';

export interface AuthContextType {
  user: User | null;
  isLoading: boolean;
  /** Zero identifies the initial auth snapshot; changes persist across storefront routes. */
  sessionRevision: number;
  isAuthenticated: boolean;
  login: (email: string, password: string) => Promise<void>;
  register: (data: RegistrationData | VerifiedRegistrationData) => Promise<boolean | void>;
  logout: () => Promise<void>;
  updateProfile: (data: ProfileUpdateData) => Promise<void>;
  refreshUser: (force?: boolean) => Promise<void>;
}

export const AuthContext = createContext<AuthContextType | undefined>(undefined);
