import { useId, useState } from 'react';
import { Link } from 'react-router-dom';
import { useAuth } from '../../hooks/useAuth';
import { usePublicAuthSettings } from '../../hooks/usePublicAuthSettings';
import PhoneInput from '../ui/PhoneInput';
import { Button } from '../ui/primitives';
import PublicAuthNotice from './PublicAuthNotice';
import RegistrationFlow from './RegistrationFlow';

export default function RegisterForm({
  onSuccess,
  onSwitch,
  switchTo,
}: {
  onSuccess: () => void;
  onSwitch?: () => void;
  switchTo?: string;
}) {
  const { register } = useAuth();
  const access = usePublicAuthSettings();
  const fieldId = useId();
  const [registrationComplete, setRegistrationComplete] = useState(false);
  const [formData, setFormData] = useState({
    first_name: '',
    last_name: '',
    patronymic: '',
    email: '',
    password: '',
    password_confirmation: '',
    phone: '',
  });
  const [error, setError] = useState<string | null>(null);
  const [isLoading, setIsLoading] = useState(false);

  const handleChange = (e: React.ChangeEvent<HTMLInputElement>) => {
    setFormData({
      ...formData,
      [e.target.name]: e.target.value,
    });
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (isLoading || !access.ready || !access.registrationEnabled) return;
    setError(null);

    // Валидация на клиенте
    if (formData.password !== formData.password_confirmation) {
      setError('Пароли не совпадают');
      return;
    }

    if (formData.password.length < 8) {
      setError('Пароль должен содержать минимум 8 символов');
      return;
    }

    // Телефон обязателен и служит идентификатором пользователя.
    if (formData.phone.replace(/\D/g, '').length !== 11) {
      setError('Укажите корректный номер телефона');
      return;
    }

    setIsLoading(true);

    try {
      const registerData = {
        first_name: formData.first_name.trim(),
        last_name: formData.last_name.trim(),
        patronymic: formData.patronymic.trim() || null,
        email: formData.email,
        password: formData.password,
        password_confirmation: formData.password_confirmation,
        phone: formData.phone,
      };

      const authenticated = await register(registerData);
      if (authenticated !== false && access.loginEnabled) onSuccess();
      else setRegistrationComplete(true);
    } catch (err: any) {
      const errorMessage =
        err?.data?.message ||
        (err?.data?.errors
          ? Object.values(err.data.errors).flat().join(', ')
          : err?.message || 'Ошибка регистрации. Попробуйте еще раз.');
      setError(errorMessage);
    } finally {
      setIsLoading(false);
    }
  };

  if (registrationComplete)
    return (
      <PublicAuthNotice
        embedded={Boolean(onSwitch)}
        title="Аккаунт создан. Вход на сайт временно отключён — войти можно будет после его включения."
      />
    );
  if (access.error)
    return (
      <PublicAuthNotice
        embedded={Boolean(onSwitch)}
        title="Не удалось проверить доступность регистрации. Попробуйте ещё раз."
        retry={access.reload}
      />
    );
  if (!access.ready)
    return (
      <PublicAuthNotice embedded={Boolean(onSwitch)} title="Проверяем доступность регистрации…" />
    );
  if (!access.registrationEnabled)
    return (
      <PublicAuthNotice embedded={Boolean(onSwitch)} title="Регистрация временно отключена." />
    );

  if (import.meta.env.VITE_REGISTRATION_FLOW_ENABLED === 'true') {
    return <RegistrationFlow onSuccess={onSuccess} onSwitch={onSwitch} switchTo={switchTo} loginEnabled={access.loginEnabled} />;
  }

  return (
    <>
      {error && (
        <div role="alert" className="mb-4 text-14 text-brand-red">
          {error}
        </div>
      )}

      <form onSubmit={handleSubmit} className="space-y-4">
        <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <div>
            <label htmlFor={`${fieldId}-first_name`} className="block text-sm font-medium mb-2">
              Имя *
            </label>
            <input
              id={`${fieldId}-first_name`}
              name="first_name"
              type="text"
              autoComplete="given-name"
              value={formData.first_name}
              onChange={handleChange}
              required
              maxLength={255}
              className="w-full rounded-btn border border-surface-border px-4 py-3 text-14 outline-none focus:border-brand-green"
              placeholder="Иван"
            />
          </div>
          <div>
            <label htmlFor={`${fieldId}-last_name`} className="block text-sm font-medium mb-2">
              Фамилия *
            </label>
            <input
              id={`${fieldId}-last_name`}
              name="last_name"
              type="text"
              autoComplete="family-name"
              value={formData.last_name}
              onChange={handleChange}
              required
              maxLength={255}
              className="w-full rounded-btn border border-surface-border px-4 py-3 text-14 outline-none focus:border-brand-green"
              placeholder="Петров"
            />
          </div>
        </div>
        <div>
          <label htmlFor={`${fieldId}-patronymic`} className="block text-sm font-medium mb-2">
            Отчество (необязательно)
          </label>
          <input
            id={`${fieldId}-patronymic`}
            name="patronymic"
            type="text"
            value={formData.patronymic}
            onChange={handleChange}
            maxLength={255}
            className="w-full rounded-btn border border-surface-border px-4 py-3 text-14 outline-none focus:border-brand-green"
            placeholder="Иванович"
          />
        </div>
        <div>
          <label htmlFor={`${fieldId}-email`} className="block text-sm font-medium mb-2">
            Email *
          </label>
          <input
            id={`${fieldId}-email`}
            name="email"
            type="email"
            value={formData.email}
            onChange={handleChange}
            required
            className="w-full rounded-btn border border-surface-border px-4 py-3 text-14 outline-none focus:border-brand-green"
            placeholder="your@email.com"
          />
        </div>

        <div>
          <label htmlFor={`${fieldId}-phone`} className="block text-sm font-medium mb-2">
            Телефон *
          </label>
          <PhoneInput
            id={`${fieldId}-phone`}
            name="phone"
            type="tel"
            value={formData.phone}
            onChange={handleChange}
            className="w-full rounded-btn border border-surface-border px-4 py-3 text-14 outline-none focus:border-brand-green"
            placeholder="+7 (999) 123-45-67"
          />
        </div>

        <div>
          <label htmlFor={`${fieldId}-password`} className="block text-sm font-medium mb-2">
            Пароль *
          </label>
          <input
            id={`${fieldId}-password`}
            name="password"
            type="password"
            value={formData.password}
            onChange={handleChange}
            required
            minLength={8}
            className="w-full rounded-btn border border-surface-border px-4 py-3 text-14 outline-none focus:border-brand-green"
            placeholder="Минимум 8 символов"
          />
        </div>

        <div>
          <label
            htmlFor={`${fieldId}-password_confirmation`}
            className="block text-sm font-medium mb-2"
          >
            Подтвердите пароль *
          </label>
          <input
            id={`${fieldId}-password_confirmation`}
            name="password_confirmation"
            type="password"
            value={formData.password_confirmation}
            onChange={handleChange}
            required
            minLength={8}
            className="w-full rounded-btn border border-surface-border px-4 py-3 text-14 outline-none focus:border-brand-green"
            placeholder="Повторите пароль"
          />
        </div>

        <Button
          type="submit"
          isLoading={isLoading}
          size="lg"
          shape="rounded"
          fullWidth
          className="shadow-card"
        >
          {isLoading ? 'Регистрация…' : 'Зарегистрироваться'}
        </Button>
      </form>

      {access.loginEnabled && (
        <p className="mt-4 text-center text-14 text-ink-secondary">
          Уже есть аккаунт?{' '}
          {onSwitch ? (
            <button
              type="button"
              onClick={onSwitch}
              disabled={isLoading}
              className="text-brand-green underline"
            >
              Войти
            </button>
          ) : (
            switchTo && (
              <Link to={switchTo} className="text-brand-green underline">
                Войти
              </Link>
            )
          )}
        </p>
      )}
    </>
  );
}
