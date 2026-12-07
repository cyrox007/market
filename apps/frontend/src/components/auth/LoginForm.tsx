import { useState, type FormEvent } from 'react';
import { Link } from 'react-router-dom';
import { useAuth } from '../../hooks/useAuth';
import { usePublicAuthSettings } from '../../hooks/usePublicAuthSettings';
import { apiErrorMessage } from '../../lib/api-error';
import { Button, Input } from '../ui/primitives';
import PublicAuthNotice from './PublicAuthNotice';
import userIcon from './assets/user.svg';
import lockIcon from './assets/lock.svg';
import eyeIcon from './assets/eye.svg';

export default function LoginForm({
  onSuccess,
  onSwitch,
  switchTo,
}: {
  onSuccess: () => void;
  onSwitch?: () => void;
  switchTo?: string;
}) {
  const { login } = useAuth();
  const access = usePublicAuthSettings();
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [showPassword, setShowPassword] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [isLoading, setIsLoading] = useState(false);
  const embedded = Boolean(onSwitch);

  const submit = async (event: FormEvent) => {
    event.preventDefault();
    if (isLoading || !access.ready || !access.loginEnabled) return;
    setError(null);
    setIsLoading(true);
    try {
      await login(email, password);
      onSuccess();
    } catch (err) {
      setError(apiErrorMessage(err, 'Ошибка входа. Проверьте email и пароль.'));
    } finally {
      setIsLoading(false);
    }
  };

  if (access.error)
    return (
      <PublicAuthNotice
        embedded={embedded}
        title="Не удалось проверить доступность входа. Попробуйте ещё раз."
        retry={access.reload}
      />
    );
  if (!access.ready)
    return <PublicAuthNotice embedded={embedded} title="Проверяем доступность входа…" />;
  if (!access.loginEnabled)
    return <PublicAuthNotice embedded={embedded} title="Вход на сайт временно отключён." />;

  return (
    <>
      {error && (
        <p role="alert" className="mb-4 text-14 text-brand-red">
          {error}
        </p>
      )}
      <form onSubmit={submit} className="flex flex-col gap-4">
        <Input
          aria-label="Email"
          name="email"
          type="email"
          autoComplete="username"
          value={email}
          onChange={(event) => setEmail(event.target.value)}
          required
          placeholder="Логин"
          tone="outline"
          shape="rounded"
          inputSize="field"
          wrapperClassName="!h-12 max-vsm:!h-10"
          className="!pl-[15px] max-vsm:!pl-3"
          leftIcon={<img src={userIcon} alt="" />}
        />
        <Input
          aria-label="Пароль"
          name="password"
          type={showPassword ? 'text' : 'password'}
          autoComplete="current-password"
          value={password}
          onChange={(event) => setPassword(event.target.value)}
          required
          placeholder="Пароль"
          tone="outline"
          shape="rounded"
          inputSize="field"
          wrapperClassName="!h-12 max-vsm:!h-10"
          className="!pl-[15px] max-vsm:!pl-3"
          leftIcon={<img src={lockIcon} alt="" />}
          rightSlot={
            <button
              type="button"
              aria-label="Показывать пароль"
              aria-pressed={showPassword}
              className="mr-2 grid size-9 place-items-center rounded-field outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-brand-green max-vsm:mr-1"
              onClick={() => setShowPassword((value) => !value)}
            >
              <img src={eyeIcon} alt="" />
            </button>
          }
        />
        <Button
          type="submit"
          isLoading={isLoading}
          size="lg"
          shape="rounded"
          fullWidth
          className="mt-2 shadow-card max-vsm:h-11 max-vsm:text-14"
        >
          {isLoading ? 'Вход…' : 'Войти'}
        </Button>
      </form>
      {access.registrationEnabled && (
        <p className="mt-3 text-center text-14 text-ink-secondary">
          Еще нет аккаунта?{' '}
          {onSwitch ? (
            <button
              type="button"
              onClick={onSwitch}
              disabled={isLoading}
              className="text-brand-green underline"
            >
              Зарегистрируйтесь!
            </button>
          ) : (
            switchTo && (
              <Link to={switchTo} className="text-brand-green underline">
                Зарегистрироваться
              </Link>
            )
          )}
        </p>
      )}
      {!embedded && (
        <p className="mt-4 text-center text-14">
          <Link to="/forgot-password" className="text-brand-green underline">
            Забыли пароль?
          </Link>
        </p>
      )}
    </>
  );
}
