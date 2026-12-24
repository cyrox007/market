import { useState, useEffect, useRef } from 'react';
import { useNavigate, Link, Navigate } from 'react-router-dom';
import { useAuth } from '../../hooks/useAuth';
import { useCounters } from '../../hooks/useCounters';
import useSWR from 'swr';
import { api } from '../../lib/api';
import { runSessionRead, runSessionTask } from '../../lib/session-queue';

import { usePageSeo } from '../../hooks/usePageSeo';
import { buildTitle } from '../../constants/seo';
import Icon from '../../components/ui/icons/Icon';

import { useAccountSection, type AccountSection } from './useAccountSection';
import { useAccountData } from './useAccountData';
import { AccountDataError } from './AccountDataError';
import AccountProfileCard from './AccountProfileCard';
import AccountNavigation from './AccountNavigation';
import AccountLastOrder from './AccountLastOrder';
import AccountSettings from './AccountSettings';
import AccountAddresses from './AccountAddresses';
import AccountNotificationInbox from './AccountNotificationInbox';
import addressChevron from './assets/address-chevron.svg';
import {
  Bell,
  ChevronRight,
  Heart,
  LogOut,
  MapPin,
  Settings,
  ShoppingBag,
  User,
} from 'lucide-react';

const menuItems = [
  { id: 'profile', label: 'Профиль', icon: User },
  { id: 'orders', label: 'Заказы', icon: ShoppingBag },
  { id: 'favorites', label: 'Избранное', icon: Heart },
  { id: 'addresses', label: 'Адреса доставки', icon: MapPin },
  { id: 'settings', label: 'Настройки', icon: Settings },
  { id: 'notifications', label: 'Уведомления', icon: Bell },
];


export default function Account() {

  const navigate = useNavigate();
  const { user, logout, updateProfile } = useAuth();
  const { wishlistCount, compareCount, isLoading: isLoadingCounters, error: countersError, hasLoaded: hasCounters, refreshAllCounts } = useCounters();
  const { section: activeSection, selectSection: setActiveSection } = useAccountSection();
  const headingRef = useRef<HTMLHeadingElement>(null);
  const authenticatedUserId = user?.id;
  const notificationSummary = useSWR(user?.id ? ['customer-notifications-summary', user.id] : null,
    () => runSessionRead(() => api.customerNotifications.summary()),
    { keepPreviousData: false, shouldRetryOnError: false, dedupingInterval: 10000, focusThrottleInterval: 10000 });
  useEffect(() => {
    if ((activeSection === 'settings' || activeSection === 'notifications') && authenticatedUserId) headingRef.current?.focus();
  }, [activeSection, authenticatedUserId]);
  const {
    orderSummary, hasOrders, isLoadingOrders, ordersError, reloadOrders,
    addresses, hasAddresses, isLoadingAddresses, addressesError, reloadAddresses: loadAddresses,
    notificationSettings, isLoadingNotifications, notificationsError, reloadNotifications,
    saveNotifications,
  } = useAccountData(user?.id, activeSection);

  const [isLoggingOut, setIsLoggingOut] = useState(false);

  usePageSeo({
    title: buildTitle('Личный кабинет'),
    description: 'Личный кабинет покупателя в интернет-магазине Светофор-Мебель.',
    image: '/logo.png',
    robots: 'noindex, follow',
    open_graph_title: buildTitle('Личный кабинет'),
    locale: 'ru_RU',
  });

  const handleLogout = async () => {
    if (isLoggingOut) return;
    setIsLoggingOut(true);
    let didNavigate = false;
    try {
      await runSessionTask(() => logout());
      navigate('/login');
      didNavigate = true;
    } catch (error) {
      console.error('Failed to logout:', error);
      navigate('/login');
      didNavigate = true;
    } finally {
      if (!didNavigate) setIsLoggingOut(false);
    }
  };

  if (!user) {
    return null;
  }

  if (activeSection === 'favorites') return <Navigate to="/favorites" replace />;
  if (activeSection === 'orders') return <Navigate to="/orders" replace />;

  const userInitial = user.name.charAt(0).toUpperCase();
  const fullWidth = activeSection === 'profile' || activeSection === 'addresses' || activeSection === 'settings' || activeSection === 'notifications';

  return (
    <div className="min-h-screen bg-white">
      <div className={fullWidth
        ? 'mx-auto w-full max-w-[1440px] px-[100px] pb-16 pt-6 max-md:px-6 max-vsm:px-4'
        : 'max-w-7xl mx-auto px-4 py-6'}>
        {/* Breadcrumbs */}
        <nav aria-label="Хлебные крошки" className={fullWidth ? 'mb-6 flex items-center gap-2 text-14 text-ink' : 'flex items-center gap-2 text-sm mb-2'}>
          <Link to="/" className={fullWidth ? 'hover:text-brand-green' : 'text-gray-600 hover:text-red-600'}>
            Главная
          </Link>
          {activeSection === 'addresses' || activeSection === 'settings' || activeSection === 'notifications' ? <img src={addressChevron} alt="" width={16} height={16} /> : <ChevronRight className="size-[1em] text-gray-400" />}
          {activeSection === 'addresses' || activeSection === 'settings' || activeSection === 'notifications' ? <><button type="button" onClick={()=>setActiveSection('profile')} className="hover:text-brand-green">Профиль</button><img src={addressChevron} alt="" width={16} height={16} /><span className="text-ink/50" aria-current="page">{activeSection === 'addresses' ? 'Адреса доставки' : activeSection === 'notifications' ? 'Уведомления' : 'Настройки профиля'}</span></> : activeSection === 'profile' ? <>
            <Link to="/account" className="hover:text-brand-green max-md:hidden">Личный кабинет</Link>
            <ChevronRight className="size-4 max-md:hidden" aria-hidden="true" />
            <span className="text-ink/50" aria-current="page">Профиль</span>
          </> : <span className="text-gray-900">Личный кабинет</span>}
        </nav>

        {activeSection !== 'addresses' && <h1 ref={headingRef} tabIndex={-1} className={fullWidth ? 'mb-6 font-display text-36 font-bold tracking-[-0.02em] text-ink max-vsm:text-28' : 'text-4xl font-bold mb-8'}>
          <span className={activeSection === 'profile' ? 'max-md:hidden' : undefined}>{activeSection === 'settings' ? 'Настройки профиля' : activeSection === 'notifications' ? 'Уведомления' : 'Личный кабинет'}</span>
          {activeSection === 'profile' && <span className="md:hidden">Профиль</span>}
        </h1>}

        {activeSection === 'profile' && addressesError && (
          <AccountDataError label="Не удалось загрузить адреса" onRetry={loadAddresses} />
        )}
        {activeSection === 'profile' && countersError && (
          <AccountDataError label="Не удалось загрузить счетчики избранного и сравнения" onRetry={refreshAllCounts} />
        )}

        {activeSection === 'profile' && (
          <div className="mb-6">
            <AccountProfileCard user={user}
              newsletter={{ enabled: notificationSettings?.email_promotions, isLoading: isLoadingNotifications, error: notificationsError, onRetry: reloadNotifications }}
              onEdit={() => setActiveSection('settings')} />
          </div>
        )}

        {activeSection === 'profile' && <>
          <AccountNavigation
            orders={{ total: orderSummary?.total ?? 0, active: orderSummary?.active ?? 0, hasData: hasOrders, isLoading: isLoadingOrders, error: ordersError }}
            addresses={{ count: addresses.length, hasData: hasAddresses, isLoading: isLoadingAddresses, error: addressesError }}
            counters={{ wishlistCount, compareCount, hasData: hasCounters, isLoading: isLoadingCounters, error: countersError }}
            notifications={notificationSummary.data}
            />
          <AccountLastOrder order={orderSummary?.last_order} isLoading={isLoadingOrders} error={ordersError} onRetry={reloadOrders} />
        </>}

        <div className={fullWidth ? 'space-y-6' : 'grid grid-cols-1 lg:grid-cols-4 gap-8'}>
          {/* Sidebar */}
          {!fullWidth && <div className="lg:col-span-1">
            <div className="bg-white border border-gray-200 rounded-2xl p-6 sticky top-4">
              {/* User Info */}
              <div className="text-center mb-6 pb-6 border-b border-gray-200">
                <div className="w-20 h-20 bg-gradient-to-r from-red-600 to-yellow-500 rounded-full flex items-center justify-center mx-auto mb-3">
                  <span className="text-3xl font-bold text-white">{userInitial}</span>
                </div>
                <h3 className="font-bold text-lg">{user.name.toUpperCase()}</h3>
                <p className="text-sm text-gray-600">{user.email}</p>
              </div>
                {orderSummary?.last_order && (
                  <div className="mb-4 pt-4 border-t border-gray-200">
                    <div className="text-xs text-gray-500 mb-1">Последний заказ</div>
                    <Link
                      to={`/orders/${orderSummary.last_order.id}`}
                      className="text-sm text-red-600 hover:text-red-700 font-medium"
                    >
                      Заказ {orderSummary.last_order.number || `#${orderSummary.last_order.id}`} →
                    </Link>
                  </div>
                )}
              {/* Menu */}
              <nav className="space-y-2">
                {menuItems.map((item) => (
                  <button
                    key={item.id}
                    onClick={() => item.id === 'favorites' ? navigate('/favorites') : setActiveSection(item.id as AccountSection)}
                    className={`w-full flex items-center gap-3 px-4 py-3 rounded-lg font-medium transition-colors cursor-pointer whitespace-nowrap ${
                      activeSection === item.id
                        ? 'bg-red-50 text-red-600'
                        : 'text-gray-700 hover:bg-gray-50'
                    }`}
                  >
                    <Icon name={item.icon} className="size-[1em] text-xl" />
                    {item.label}
                  </button>
                ))}
                <button
                  type="button"
                  onClick={handleLogout}
                  disabled={isLoggingOut}
                  className="w-full flex items-center gap-3 px-4 py-3 rounded-lg font-medium text-gray-700 hover:bg-gray-50 transition-colors cursor-pointer whitespace-nowrap disabled:opacity-60 disabled:cursor-not-allowed"
                >
                  {isLoggingOut ? (
                    <>
                      <div className="w-5 h-5 border-2 border-gray-300 border-t-red-600 rounded-full animate-spin" />
                      Выход...
                    </>
                  ) : (
                    <>
                      <LogOut className="size-[1em] text-xl" />
                      Выйти
                    </>
                  )}
                </button>
              </nav>
            </div>
          </div>}

          {/* Content */}
          <div className={fullWidth ? 'min-w-0' : 'lg:col-span-3'}>
            {activeSection === 'addresses' && <AccountAddresses addresses={addresses} isLoading={isLoadingAddresses} error={addressesError} onReload={loadAddresses} />}

            {activeSection === 'bonuses' && (
              <section className="space-y-3 rounded-card bg-surface-grey p-6">
                <h2 className="text-24 font-bold">Бонусная программа</h2>
                <p className="text-14 text-ink-secondary">Бонусная программа сейчас не действует.</p>
              </section>
            )}

            {activeSection === 'notifications' && <AccountNotificationInbox key={user.id} ownerId={user.id} unreadCount={notificationSummary.data?.unread_count} onReadCount={unread_count => void notificationSummary.mutate({ unread_count }, { revalidate: false })} />}
            {activeSection === 'settings' && <AccountSettings key={user.id} user={user} onSaveProfile={data=>runSessionTask(()=>updateProfile(data))} notifications={notificationSettings} isLoadingNotifications={isLoadingNotifications} notificationsError={notificationsError} onRetryNotifications={reloadNotifications} onSaveNotifications={saveNotifications} />}
          </div>
        </div>
      </div>

    </div>
  );
}
