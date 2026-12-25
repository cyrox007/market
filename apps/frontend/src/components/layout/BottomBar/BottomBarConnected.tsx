import BottomBar from './BottomBar';
import { X } from 'lucide-react';
import { Sheet, IconButton } from '../../ui/primitives';
import { AccountMenuContent, type AccountMenuLevel } from '../Header/menu/ProfileMenu';
import { useMediaQuery } from '../../../hooks/useMediaQuery';
import { useCounters } from '../../../hooks/useCounters';
import { useAuth } from '../../../hooks/useAuth';
import type { AuthMode } from '../../auth/AuthSheet';

import { usePublicAuthSettings } from '../../../hooks/usePublicAuthSettings';

export default function BottomBarConnected({ onAuth, accountLevel, onAccountLevel, unreadCount }: { onAuth: (mode: AuthMode) => void; accountLevel?: AccountMenuLevel; onAccountLevel?: (level: AccountMenuLevel) => void; unreadCount?: number }) {
  const { cartCount, wishlistCount, compareCount } = useCounters();
  const { isAuthenticated, isLoading, user } = useAuth();
  const isPhone = useMediaQuery('(max-width: 549.98px)');
  const open = isPhone && !!user && !!accountLevel;

  const { loginEnabled, registrationEnabled } = usePublicAuthSettings();

  return <>
    <BottomBar
      compareCount={compareCount}
      wishlistCount={wishlistCount}
      cartCount={cartCount}
      isAuthenticated={isAuthenticated}
      showProfile={isAuthenticated || loginEnabled || registrationEnabled}
      onGuestProfileClick={() => onAuth(loginEnabled ? 'login' : 'register')}
      profileLoading={isLoading}
      onProfileClick={onAccountLevel ? () => onAccountLevel(accountLevel ? null : 'menu') : undefined}
      profileOpen={open}
      profileUnreadCount={user ? unreadCount : undefined}
    />
    <Sheet open={open} onClose={() => onAccountLevel?.(null)} side="bottom" title="Кабинет" contentPadding={16} className="max-h-[min(90dvh,calc(100dvh-env(safe-area-inset-top)-16px))] pb-[env(safe-area-inset-bottom)]" headerAction={<IconButton label="Закрыть кабинет" title="Закрыть кабинет" variant="grey" onClick={() => onAccountLevel?.(null)}><X className="size-5" /></IconButton>}>
      {user && accountLevel && onAccountLevel && <AccountMenuContent key={user.id} ownerId={user.id} level={accountLevel} onLevel={onAccountLevel} onClose={() => onAccountLevel(null)} />}
    </Sheet>
  </>;
}
