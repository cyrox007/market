import { useId, useRef, useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { User } from 'lucide-react';
import { Button, Popover } from '../../../ui/primitives';
import type { AuthMode } from '../../../auth/AuthSheet';
import { useAuth } from '../../../../hooks/useAuth';
import { useMediaQuery } from '../../../../hooks/useMediaQuery';
import { useOrderSummary } from '../../../../hooks/useOrderSummary';
import { runSessionTask } from '../../../../lib/session-queue';

import { usePublicAuthSettings } from '../../../../hooks/usePublicAuthSettings';

const accountLinks = [
  { to: '/account', label: 'Профиль' },
  { to: '/orders', label: 'Мои заказы' },
  { to: '/account?section=addresses', label: 'Адреса доставки' },
  { to: '/account?section=settings', label: 'Настройки профиля' },
];

const MENU_ITEM =
  'flex min-h-10 w-full items-center justify-between gap-3 rounded-field px-3 text-left text-14 text-ink outline-none hover:bg-surface-grey focus-visible:bg-surface-grey focus-visible:text-brand-green';

export default function ProfileMenu({ onAuth }: { onAuth: (mode: AuthMode) => void }) {
  const { user, isLoading, logout } = useAuth();
  const [open, setOpen] = useState(false);
  const [isLoggingOut, setIsLoggingOut] = useState(false);
  const anchorRef = useRef<HTMLButtonElement>(null);
  const menuId = useId();
  const navigate = useNavigate();
  const isPhone = useMediaQuery('(max-width: 549.98px)');
  const { data: summary } = useOrderSummary(user?.id, open && !isPhone);
  const { loginEnabled, registrationEnabled } = usePublicAuthSettings();
  const label = user ? 'Кабинет' : loginEnabled ? 'Войти' : 'Регистрация';
  const close = () => setOpen(false);
  const openAuth = (mode: AuthMode) => {
    anchorRef.current?.focus({ preventScroll: true });
    close();
    onAuth(mode);
  };

  if (isPhone && open) setOpen(false);

  const handleLogout = async () => {
    if (isLoggingOut) return;
    setIsLoggingOut(true);
    try {
      await runSessionTask(logout);
      close();
      navigate(loginEnabled ? '/login' : '/', { replace: true });
    } finally {
      setIsLoggingOut(false);
    }
  };

  if (!user && !loginEnabled && !registrationEnabled) return null;

  return (
    <>
      <button
        ref={anchorRef}
        type="button"
        aria-label={label}
        aria-haspopup="dialog"
        aria-expanded={open}
        aria-controls={open ? menuId : undefined}
        disabled={isLoading}
        onClick={() => setOpen((current) => !current)}
        className="inline-flex flex-col items-center gap-0.5 rounded-field text-14 text-ink outline-none transition-colors hover:text-ink-secondary focus-visible:ring-2 focus-visible:ring-brand-green"
      >
        <User className="size-6" aria-hidden="true" />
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
            ? 'w-[272px] max-vsm:hidden'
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
          {user &&
            accountLinks.map(({ to, label }) => (
              <Link key={to} to={to} onClick={close} className={MENU_ITEM}>
                {label}
                {to === '/orders' && summary && (
                  <span className="rounded-pill bg-surface-grey px-2 py-1 text-12 text-ink-secondary">
                    <span className="sr-only">Активных заказов: </span>
                    {summary.active}
                  </span>
                )}
              </Link>
            ))}
          {user && (
            <button
              type="button"
              onClick={handleLogout}
              disabled={isLoggingOut}
              className={MENU_ITEM}
            >
              {isLoggingOut ? 'Выходим…' : 'Выйти'}
            </button>
          )}
        </div>
      </Popover>
    </>
  );
}
