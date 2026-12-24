import { useEffect, useId, useRef, useState } from 'react';
import useSWR from 'swr';
import { Link, useNavigate } from 'react-router-dom';
import { ArrowLeft, ChevronRight, User } from 'lucide-react';
import { Button, Popover } from '../../../ui/primitives';
import type { AuthMode } from '../../../auth/AuthSheet';
import { useAuth } from '../../../../hooks/useAuth';
import { useMediaQuery } from '../../../../hooks/useMediaQuery';
import { useOrderSummary } from '../../../../hooks/useOrderSummary';

import CounterBadge from './CounterBadge';
import AccountNotificationInbox from '../../../../pages/account/AccountNotificationInbox';
import { api } from '../../../../lib/api';
import { runSessionRead } from '../../../../lib/session-queue';
import { usePublicAuthSettings } from '../../../../hooks/usePublicAuthSettings';

const accountLinks = [
  { to: '/account', label: 'Профиль' },
  { to: '/orders', label: 'Мои заказы' },
  { to: '/account?section=addresses', label: 'Адреса доставки' },
  { to: '/account?section=settings', label: 'Настройки профиля' },
];

const MENU_ITEM =
  'flex min-h-10 w-full items-center justify-between gap-3 rounded-field px-3 text-left text-14 text-ink outline-none hover:bg-surface-grey focus-visible:bg-surface-grey focus-visible:text-brand-green';

export type AccountMenuLevel = 'menu' | 'notifications' | null;

export function AccountMenuContent({ level, onLevel, onClose, ownerId }: { level: Exclude<AccountMenuLevel, null>; onLevel: (level: AccountMenuLevel) => void; onClose: () => void; ownerId: number }) {
  const { logout } = useAuth();
  const navigate = useNavigate();
  const { loginEnabled } = usePublicAuthSettings();
  const [isLoggingOut, setIsLoggingOut] = useState(false);
  const { data: summary } = useOrderSummary(ownerId, level === 'menu');
  const notifications = useSWR(['customer-notifications-summary', ownerId], () => runSessionRead(() => api.customerNotifications.summary()), {
    keepPreviousData: false, shouldRetryOnError: false, focusThrottleInterval: 10000, dedupingInterval: 10000,
  });
  const backRef = useRef<HTMLButtonElement>(null);
  const notificationRef = useRef<HTMLButtonElement>(null);
  const previous = useRef(level);
  useEffect(() => {
    if (level === 'notifications') backRef.current?.focus({ preventScroll: true });
    else if (previous.current === 'notifications') notificationRef.current?.focus({ preventScroll: true });
    previous.current = level;
  }, [level]);

  const handleLogout = async () => {
    if (isLoggingOut) return;
    setIsLoggingOut(true);
    try {
      await logout();
      onClose();
      navigate(loginEnabled ? '/login' : '/', { replace: true });
    } finally { setIsLoggingOut(false); }
  };

  if (level === 'notifications') return <div key="notifications" className="space-y-3 motion-safe:animate-fadeIn-subtle">
    <div className="sticky top-0 z-10 flex items-center gap-2 border-b border-surface-border bg-surface pb-2">
      <button ref={backRef} type="button" aria-label="Назад в кабинет" title="Назад в кабинет" className="inline-flex size-10 shrink-0 items-center justify-center rounded-full bg-surface-grey outline-none focus-visible:ring-2 focus-visible:ring-brand-green" onClick={() => onLevel('menu')}><ArrowLeft className="size-5" /></button>
      <h2 className="font-display text-20 font-semibold">Уведомления</h2>
    </div>
    <AccountNotificationInbox compact ownerId={ownerId} unreadCount={notifications.data?.unread_count} onReadCount={unread_count => void notifications.mutate({ unread_count }, { revalidate: false })} onNavigate={onClose} onRefreshCount={() => notifications.mutate(() => runSessionRead(() => api.customerNotifications.summary()), { revalidate: false, throwOnError: true })} />
  </div>;

  return <div key="menu" className="motion-safe:animate-fadeIn-subtle">
    {accountLinks.map(({ to, label }) => <Link key={to} to={to} onClick={onClose} className={MENU_ITEM}>
      {label}
      {to === '/orders' && summary && <span className="rounded-pill bg-surface-grey px-2 py-1 text-12 text-ink-secondary"><span className="sr-only">Активных заказов: </span>{summary.active}</span>}
    </Link>)}
    <button ref={notificationRef} type="button" className={MENU_ITEM} onClick={() => onLevel('notifications')}>
      Уведомления
      <span className="flex items-center gap-2">{notifications.data && <span className="rounded-pill bg-brand-yellow px-2 py-1 text-12 font-medium text-ink"><span className="sr-only">Непрочитанных: </span>{notifications.data.unread_count > 99 ? '99+' : notifications.data.unread_count}</span>}<ChevronRight className="size-4 text-ink-secondary" aria-hidden="true" /></span>
    </button>
    <button type="button" onClick={handleLogout} disabled={isLoggingOut} className={MENU_ITEM}>{isLoggingOut ? 'Выходим…' : 'Выйти'}</button>
  </div>;
}

export default function ProfileMenu({ onAuth, level: controlledLevel, onLevel, unreadCount }: { onAuth: (mode: AuthMode) => void; level?: AccountMenuLevel; onLevel?: (level: AccountMenuLevel) => void; unreadCount?: number }) {
  const { user, isLoading } = useAuth();
  const [localLevel, setLocalLevel] = useState<AccountMenuLevel>(null);
  const [guestOpen, setGuestOpen] = useState(false);
  const level = controlledLevel === undefined ? localLevel : controlledLevel;
  const setLevel = onLevel ?? setLocalLevel;
  const open = user ? level !== null : guestOpen;
  const anchorRef = useRef<HTMLButtonElement>(null);
  const menuId = useId();
  const isPhone = useMediaQuery('(max-width: 549.98px)');
  const { loginEnabled, registrationEnabled } = usePublicAuthSettings();
  const label = user ? 'Кабинет' : loginEnabled ? 'Войти' : 'Регистрация';
  const close = () => { if (user) setLevel(null); else setGuestOpen(false); };
  const openAuth = (mode: AuthMode) => {
    anchorRef.current?.focus({ preventScroll: true });
    close();
    onAuth(mode);
  };
  if (isPhone && guestOpen) setGuestOpen(false);
  if (!user && !loginEnabled && !registrationEnabled) return null;

  return (
    <>
      <button
        ref={anchorRef}
        type="button"
        aria-label={label}
        aria-description={user && unreadCount !== undefined ? `Непрочитанных уведомлений: ${unreadCount}` : undefined}
        aria-haspopup="dialog"
        aria-expanded={open}
        aria-controls={open ? menuId : undefined}
        disabled={isLoading}
        onClick={() => user ? setLevel(level ? null : 'menu') : setGuestOpen(current => !current)}
        className="inline-flex flex-col items-center gap-0.5 rounded-field text-14 text-ink outline-none transition-colors hover:text-ink-secondary focus-visible:ring-2 focus-visible:ring-brand-green"
      >
        <span className="relative inline-flex"><User className="size-6" aria-hidden="true" />{user && unreadCount !== undefined && <CounterBadge count={unreadCount} />}</span>
        <span className="whitespace-nowrap max-md:hidden">{label}</span>
      </button>
      <Popover
        open={open && !isPhone}
        onClose={close}
        anchorRef={anchorRef}
        id={menuId}
        label="Меню профиля"
        className={
          user
            ? (level === 'notifications' ? 'w-[440px] max-h-[min(650px,calc(100dvh-120px))] max-vsm:hidden transition-[width,max-height,opacity,transform] motion-reduce:transition-none' : 'w-[272px] max-h-[min(320px,calc(100dvh-120px))] max-vsm:hidden transition-[width,max-height,opacity,transform] motion-reduce:transition-none')
            : 'mt-1 w-[340px] border border-surface-border max-md:w-[296px] max-vsm:hidden md:translate-x-[42px]'
        }
        align="end"
        contentClassName={user ? undefined : '[scrollbar-gutter:auto]'}
        flip
      >
        <div
          onBlur={(event) => {
            const next = event.relatedTarget;
            if (next && next !== anchorRef.current && !event.currentTarget.contains(next)) close();
          }}
        >
          {!user && (
            <div className="space-y-4">
              <div>
                <h2 className="text-16 font-semibold">
                  {loginEnabled ? 'Войдите в кабинет' : 'Создайте аккаунт'}
                </h2>
                <p className="mt-1.5 text-14 text-ink-secondary">
                  Чтобы следить за заказами
                  <br />и не вводить адрес каждый раз
                </p>
              </div>
              <div className="flex flex-col items-center gap-3">
                {loginEnabled && (
                  <Button
                    onClick={() => openAuth('login')}
                    size="lg"
                    shape="rounded"
                    fullWidth
                    className="shadow-card"
                  >
                    Войти
                  </Button>
                )}
                {registrationEnabled && (
                  <button
                    type="button"
                    onClick={() => openAuth('register')}
                    className="rounded-field text-16 font-medium text-ink-secondary outline-none hover:text-brand-green focus-visible:ring-2 focus-visible:ring-brand-green"
                  >
                    Зарегистрироваться
                  </button>
                )}
              </div>
            </div>
          )}
          {user && level && <AccountMenuContent key={user.id} ownerId={user.id} level={level} onLevel={setLevel} onClose={close} />}
        </div>
      </Popover>
    </>
  );
}
