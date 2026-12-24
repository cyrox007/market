import BottomBar from './BottomBar';
import { useCounters } from '../../../hooks/useCounters';
import { useAuth } from '../../../hooks/useAuth';
import type { AuthMode } from '../../auth/AuthSheet';

import { usePublicAuthSettings } from '../../../hooks/usePublicAuthSettings';

export default function BottomBarConnected({ onAuth }: { onAuth: (mode: AuthMode) => void }) {
  const { cartCount, wishlistCount, compareCount } = useCounters();
  const { isAuthenticated, isLoading } = useAuth();

  const { loginEnabled, registrationEnabled } = usePublicAuthSettings();

  return (
    <BottomBar
      compareCount={compareCount}
      wishlistCount={wishlistCount}
      cartCount={cartCount}
      isAuthenticated={isAuthenticated}
      showProfile={isAuthenticated || loginEnabled || registrationEnabled}
      onGuestProfileClick={() => onAuth(loginEnabled ? 'login' : 'register')}
      profileLoading={isLoading}
    />
  );
}
