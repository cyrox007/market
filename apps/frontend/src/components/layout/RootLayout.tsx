import { memo, Suspense, useEffect, useState } from 'react';
import useSWR from 'swr';
import { api } from '../../lib/api';
import { runSessionRead } from '../../lib/session-queue';
import { usePublicAuthSettings } from '../../hooks/usePublicAuthSettings';
import { Outlet, useLocation, useNavigate } from 'react-router-dom';
import { useAuth } from '../../hooks/useAuth';
import { useMediaMatch } from '../../hooks/useMediaQuery';
import type { AccountMenuLevel } from './Header/menu/ProfileMenu';
import { useCartPanel } from '../../contexts/cart-panel-context';
import ErrorBoundary from '../ErrorBoundary';
import PageContentFallback from './PageContentFallback';
import { clearChunkReload } from '../../lib/chunk-reload';
import Header from './Header/HeaderConnected';
import Footer from './Footer';
import BottomBar from './BottomBar/BottomBarConnected';
import CookieConsentBanner from '../CookieConsentBanner';
import CartPanel from '../cart/CartPanel';
import AuthSheet, { type AuthMode } from '../auth/AuthSheet';
import { PwaUpdateNotice } from '../pwa/PwaControls';
import SupportChatPopup from '../support/SupportChatPopup';
import { SupportLauncherContext } from '../support/SupportLauncher';
import type { ServiceTopic } from '../support/service-topics';

function StorefrontPage() {
  const { pathname } = useLocation();

  // An effect within the hydrated content boundary, not the shell: a failed chunk
  // must not reset its reload guard just because the next document's header mounted.
  useEffect(() => {
    performance.mark('storefront-route-ready');
    clearChunkReload();
  }, [pathname]);
  return <Outlet />;
}

const StorefrontContent = memo(function StorefrontContent({ pathname }: { pathname: string }) {
  return (
    <ErrorBoundary resetKey={pathname} embedded>
      <Suspense fallback={<PageContentFallback />}>
        <StorefrontPage />
      </Suspense>
    </ErrorBoundary>
  );
});

/**
 * Общий layout: Header и Footer не размонтируются при навигации,
 * меняется только контент (Outlet). Убирает «прыжки» стилей и скелет всей страницы.
 * Ниже 550 снизу запас под закреплённое нижнее меню — иначе оно накроет подвал.
 */
export default function RootLayout() {
  const { pathname, search } = useLocation();
  const navigate = useNavigate();
  const { user } = useAuth();
  const notificationSummary = useSWR(user?.id ? ['customer-notifications-summary', user.id] : null, () => runSessionRead(() => api.customerNotifications.summary()), { keepPreviousData: false, shouldRetryOnError: false, focusThrottleInterval: 10000, dedupingInterval: 10000 });
  const cart = useCartPanel();
  const isPhone = useMediaMatch('(max-width: 549.98px)');
  const [accountLevel, setAccountLevel] = useState<AccountMenuLevel>(null);
  useEffect(() => { setAccountLevel(null); }, [pathname, user?.id, isPhone]);
  useEffect(() => {
    const params = new URLSearchParams(search);
    if (isPhone !== null && user?.id && pathname === '/account' && params.get('section') === 'notifications') {
      params.delete('section');
      navigate({ pathname, search: params.toString() }, { replace: true });
      setAccountLevel('notifications');
    }
  }, [pathname, search, user?.id, navigate, isPhone]);
  const { loginEnabled, registrationEnabled } = usePublicAuthSettings();
  const [supportOpen, setSupportOpen] = useState(false);
  const [supportRequest, setSupportRequest] = useState<{ topic: ServiceTopic; key: number } | null>(null);
  const closeSupport = () => { setSupportOpen(false); setSupportRequest(null); };
  useEffect(() => { if (pathname === '/support') { setSupportOpen(false); setSupportRequest(null); } }, [pathname]);
  const [auth, setAuth] = useState<{ open: boolean; mode: AuthMode }>({
    open: false,
    mode: 'login',
  });
  const allowed = (requested: AuthMode) =>
    requested === 'login' ? loginEnabled : registrationEnabled;
  const openAuth = (requested: AuthMode) => {
    if (allowed(requested)) { setAccountLevel(null); closeSupport(); setAuth({ open: true, mode: requested }); }
  };
  const closeAuth = () => setAuth((current) => ({ ...current, open: false }));
  useEffect(() => { if (cart.isOpen) setAccountLevel(null); }, [cart.isOpen]);
  const changeAccountLevel = (level: AccountMenuLevel) => {
    if (level) {
      if (supportOpen) closeSupport();
      if (auth.open) closeAuth();
      if (cart.isOpen) cart.closeCart();
    }
    setAccountLevel(level);
  };
  if (auth.open && !allowed(auth.mode)) closeAuth();

  return (
    <SupportLauncherContext.Provider value={topic => {
      if (pathname === '/support') { document.getElementById('support-message')?.focus(); return; }
      closeAuth(); setAccountLevel(null);
      setSupportRequest(previous => topic ? { topic, key: (previous?.key ?? 0) + 1 } : null);
      setSupportOpen(true);
    }}>
    <div className="min-h-screen bg-white flex flex-col max-vsm:pb-[calc(68px+env(safe-area-inset-bottom))]">
      <Header onAuth={openAuth} accountLevel={accountLevel} onAccountLevel={changeAccountLevel} unreadCount={notificationSummary.data?.unread_count} />
      <PwaUpdateNotice />
      <main className="flex-1">
        <StorefrontContent pathname={pathname} />
      </main>
      <Footer />
      <BottomBar onAuth={openAuth} accountLevel={accountLevel} onAccountLevel={changeAccountLevel} unreadCount={notificationSummary.data?.unread_count} />
      <CookieConsentBanner />
      <CartPanel />
      <AuthSheet open={auth.open} mode={auth.mode} onMode={openAuth} onClose={closeAuth} />
      <SupportChatPopup open={supportOpen} onClose={closeSupport} topicRequest={supportRequest} />
    </div>
    </SupportLauncherContext.Provider>
  );
}
