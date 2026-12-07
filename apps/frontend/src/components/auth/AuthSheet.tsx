import { useRef } from 'react';
import { Link } from 'react-router-dom';
import { useMediaQuery } from '../../hooks/useMediaQuery';
import { BELOW_MD } from '../../lib/layout';
import { Sheet } from '../ui/primitives';
import LoginForm from './LoginForm';
import RegisterForm from './RegisterForm';
import closeIcon from './assets/x.svg';

export type AuthMode = 'login' | 'register';

export default function AuthSheet({
  open,
  mode,
  onMode,
  onClose,
}: {
  open: boolean;
  mode: AuthMode;
  onMode: (mode: AuthMode) => void;
  onClose: () => void;
}) {
  const bottom = useMediaQuery(BELOW_MD);
  const headingRef = useRef<HTMLHeadingElement>(null);
  const login = mode === 'login';
  const switchMode = () => {
    headingRef.current?.focus({ preventScroll: true });
    onMode(login ? 'register' : 'login');
  };

  return (
    <Sheet
      open={open}
      onClose={onClose}
      side={bottom ? 'bottom' : 'right'}
      title={
        <span className="text-20 font-semibold max-vsm:text-16">Авторизация / Регистрация</span>
      }
      className={bottom ? 'h-[78dvh] max-h-[90dvh]' : undefined}
      headerClassName="bg-surface-grey/[0.54] !py-4 md:min-h-[72px]"
      contentPadding={bottom ? 16 : 24}
      headerAction={
        <button
          type="button"
          aria-label="Закрыть"
          onClick={onClose}
          className="shrink-0 rounded-field outline-none focus-visible:ring-2 focus-visible:ring-brand-green"
        >
          <img src={closeIcon} alt="" />
        </button>
      }
    >
      <div
        className={
          login
            ? 'mx-auto grid min-h-full w-full max-w-[420px] grid-rows-[1fr_auto_1fr] pb-12 md:pb-[72px] md:pt-4'
            : 'mx-auto w-full max-w-[420px] py-6'
        }
      >
        <div className={login ? 'row-start-2 py-4' : undefined}>
          <h3
            ref={headingRef}
            tabIndex={-1}
            className="mb-6 text-center text-20 font-semibold outline-none"
          >
            {login ? 'Авторизация' : 'Регистрация'}
          </h3>
          {login ? (
            <LoginForm onSuccess={onClose} onSwitch={switchMode} />
          ) : (
            <RegisterForm onSuccess={onClose} onSwitch={switchMode} />
          )}
        </div>
        {login && (
          <Link
            to="/forgot-password"
            replace
            onClick={onClose}
            className="row-start-3 mt-4 justify-self-center self-end text-14 text-brand-green underline"
          >
            Забыли пароль?
          </Link>
        )}
      </div>
    </Sheet>
  );
}
