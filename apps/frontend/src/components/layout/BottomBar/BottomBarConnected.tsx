import BottomBar from './BottomBar';
import { useCounters } from '../../../hooks/useCounters';
import { useAuth } from '../../../hooks/useAuth';
import type { AuthMode } from '../../auth/AuthSheet';

export default function BottomBarConnected({ onAuth }: { onAuth: (mode: AuthMode) => void }) {
  const { cartCount, wishlistCount, compareCount } = useCounters();
  const { isAuthenticated, isLoading } = useAuth();

  return (
    <BottomBar
      compareCount={compareCount}
      wishlistCount={wishlistCount}
      cartCount={cartCount}
      isAuthenticated={isAuthenticated}
      onGuestProfileClick={() => onAuth('login')}
      profileLoading={isLoading}
    />
  );
}
