import { memo, Suspense, useEffect, useState } from 'react';
import { usePublicAuthSettings } from '../../hooks/usePublicAuthSettings';
import { Outlet, useLocation } from 'react-router-dom';
import ErrorBoundary from '../ErrorBoundary';
import PageContentFallback from './PageContentFallback';
import { clearChunkReload } from '../../lib/chunk-reload';
import Header from './Header/HeaderConnected';
import Footer from './Footer';
import BottomBar from './BottomBar/BottomBarConnected';
import CookieConsentBanner from '../CookieConsentBanner';
import CartPanel from '../cart/CartPanel';
import AuthSheet, { type AuthMode } from '../auth/AuthSheet';
import SupportChatPopup from '../support/SupportChatPopup';
import { SupportLauncherContext } from '../support/SupportLauncher';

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
  const { pathname } = useLocation();
  const { loginEnabled, registrationEnabled } = usePublicAuthSettings();
  const [supportOpen, setSupportOpen] = useState(false);
  useEffect(() => { if (pathname === '/support') setSupportOpen(false); }, [pathname]);
  const [auth, setAuth] = useState<{ open: boolean; mode: AuthMode }>({
    open: false,
    mode: 'login',
  });
  const allowed = (requested: AuthMode) =>
    requested === 'login' ? loginEnabled : registrationEnabled;
  const openAuth = (requested: AuthMode) => {
    if (allowed(requested)) { setSupportOpen(false); setAuth({ open: true, mode: requested }); }
  };
  const closeAuth = () => setAuth((current) => ({ ...current, open: false }));
  if (auth.open && !allowed(auth.mode)) closeAuth();

  return (
    <SupportLauncherContext.Provider value={() => { if (pathname === '/support') { document.getElementById('support-message')?.focus(); return; } closeAuth(); setSupportOpen(true); }}>
    <div className="min-h-screen bg-white flex flex-col max-vsm:pb-[calc(68px+env(safe-area-inset-bottom))]">
      <Header onAuth={openAuth} />
      <main className="flex-1">
        <StorefrontContent pathname={pathname} />
      </main>
      <Footer />
      <BottomBar onAuth={openAuth} />
      <CookieConsentBanner />
      <CartPanel />
      <AuthSheet open={auth.open} mode={auth.mode} onMode={openAuth} onClose={closeAuth} />
      <SupportChatPopup open={supportOpen} onClose={() => setSupportOpen(false)} />
    </div>
    </SupportLauncherContext.Provider>
  );
}
