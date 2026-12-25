import { useEffect, useRef, useState, type FormEvent } from 'react';
import { Link } from 'react-router-dom';
import { api } from '../../lib/api';
import { useAuth } from '../../hooks/useAuth';
import { apiErrorMessage } from '../../lib/api-error';
import { Button, Input } from '../ui/primitives';
import PublicAuthNotice from './PublicAuthNotice';

interface Draft {
  id: string;
  expiresAt: number;
  resendAt: number;
  verified: boolean;
}

interface Props {
  onSuccess: () => void;
  onSwitch?: () => void;
  switchTo?: string;
  loginEnabled: boolean;
}

const expiredMessage = 'Срок действия регистрации истёк. Запросите новый код.';

function fieldValue(fields: FormData, name: string) {
  return String(fields.get(name) ?? '').trim();
}

export default function RegistrationFlow({ onSuccess, onSwitch, switchTo, loginEnabled }: Props) {
  const { register } = useAuth();
  const [email, setEmail] = useState('');
  const [code, setCode] = useState('');
  const [draft, setDraft] = useState<Draft | null>(null);
  const [now, setNow] = useState(0);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [message, setMessage] = useState('');
  const [complete, setComplete] = useState(false);
  const [loginDisabledAtCompletion, setLoginDisabledAtCompletion] = useState(false);
  const pending = useRef(false);
  const step = draft ? (draft.verified ? 'profile' : 'code') : 'email';
  const heading = useRef<HTMLHeadingElement>(null);

  useEffect(() => {
    if (step !== 'email') heading.current?.focus();
  }, [step]);

  useEffect(() => {
    if (!draft || complete) return;
    const timer = window.setInterval(() => setNow(Date.now()), 1000);
    return () => window.clearInterval(timer);
  }, [draft, complete]);

  const expired = !!draft && now >= draft.expiresAt;
  const resendSeconds = draft ? Math.max(0, Math.ceil((draft.resendAt - now) / 1000)) : 0;

  async function run(action: () => Promise<void>) {
    if (pending.current) return;
    pending.current = true;
    setBusy(true);
    setError('');
    setMessage('');
    try {
      await action();
    } catch (problem) {
      const issue = problem as { status?: number; retryAfter?: number; data?: { errors?: Record<string, string[]> } };
      const errors = issue?.data?.errors;
      if (draft && errors?.registration_id?.length) {
        setDraft({ ...draft, expiresAt: 0 });
      } else {
        const firstError = Object.values(errors ?? {}).flat()[0];
        setError(firstError || apiErrorMessage(problem, 'Не удалось продолжить регистрацию. Попробуйте ещё раз.'));
        if (draft && issue?.status === 429 && issue.retryAfter) {
          const time = Date.now();
          setNow(time);
          setDraft({ ...draft, resendAt: time + issue.retryAfter * 1000 });
        }
      }
    } finally {
      pending.current = false;
      setBusy(false);
    }
  }

  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const fields = new FormData(event.currentTarget);

    if (!draft) {
      const password = String(fields.get('password') ?? '');
      const passwordConfirmation = String(fields.get('password_confirmation') ?? '');
      if (password !== passwordConfirmation) {
        setError('Пароли не совпадают.');
        return;
      }
      void run(async () => {
        const response = await api.auth.startRegistration({
          email: email.trim(),
          password,
          password_confirmation: passwordConfirmation,
          accept_privacy: fields.has('accept_privacy'),
          accept_terms: fields.has('accept_terms'),
        });
        const time = Date.now();
        setNow(time);
        setDraft({
          id: response.registration_id,
          expiresAt: time + response.expires_in * 1000,
          resendAt: time + response.resend_after * 1000,
          verified: false,
        });
      });
      return;
    }

    if (Date.now() >= draft.expiresAt) {
      setNow(Date.now());
      return;
    }
    if (!draft.verified) {
      void run(async () => {
        const response = await api.auth.verifyRegistration(draft.id, code);
        if (!response.verified) {
          setError('Не удалось подтвердить код. Попробуйте ещё раз.');
          return;
        }
        const time = Date.now();
        setNow(time);
        setCode('');
        setDraft({ ...draft, verified: true, expiresAt: time + response.expires_in * 1000 });
      });
      return;
    }

    void run(async () => {
      const phone = fieldValue(fields, 'phone').replace(/\D/g, '');
      if (!/^[78]\d{10}$/.test(phone)) {
        setError('Укажите корректный номер телефона.');
        return;
      }
      const authenticated = await register({
        registration_id: draft.id,
        first_name: fieldValue(fields, 'first_name'),
        last_name: fieldValue(fields, 'last_name'),
        patronymic: fieldValue(fields, 'patronymic') || null,
        phone: `+7${phone.slice(1)}`,
        email_promotions: fields.has('email_promotions'),
      });
      if (authenticated === false || !loginEnabled) {
        setLoginDisabledAtCompletion(true);
        setComplete(true);
      }
      else onSuccess();
    });
  }

  function resend() {
    if (!draft || Date.now() >= draft.expiresAt || Date.now() < draft.resendAt) return;
    void run(async () => {
      const response = await api.auth.resendRegistrationCode(draft.id);
      const time = Date.now();
      setNow(time);
      setCode('');
      setDraft({
        ...draft,
        expiresAt: time + response.expires_in * 1000,
        resendAt: time + response.resend_after * 1000,
      });
      setMessage('Новый код отправлен.');
    });
  }

  function restart() {
    setDraft(null);
    setCode('');
    setError('');
    setMessage('');
  }

  if (complete) {
    return <PublicAuthNotice embedded={Boolean(onSwitch)} title={
      loginEnabled
        ? 'Аккаунт создан. Для продолжения войдите в личный кабинет.'
        : 'Аккаунт создан. Вход на сайт временно отключён.'
    } />;
  }

  return (
    <>
      {step !== 'email' && (
        <h4 ref={heading} tabIndex={-1} className="mb-4 text-16 font-semibold outline-none">
          {step === 'code' ? 'Подтверждение почты' : 'Данные покупателя'}
        </h4>
      )}
      {(expired || error) && <p role="alert" className="mb-4 text-14 text-brand-red">{expired ? expiredMessage : error}</p>}
      {message && <p role="status" className="mb-4 text-14 text-ink-secondary">{message}</p>}
      {expired ? (
        <Button onClick={restart} shape="rounded" fullWidth>Начать заново</Button>
      ) : (
        <form key={step} onSubmit={submit} className="space-y-4">
          {step === 'email' && (
            <>
              <label className="block space-y-2 text-14 font-medium">
                <span>Email</span>
                <Input type="email" autoComplete="email" value={email} required maxLength={255}
                  onChange={(event) => setEmail(event.target.value)} tone="outline" shape="rounded" />
              </label>
              <RegistrationField label="Пароль" name="password" type="password" autoComplete="new-password" minLength={8} maxLength={72} />
              <RegistrationField label="Подтвердите пароль" name="password_confirmation" type="password" autoComplete="new-password" minLength={8} maxLength={72} />
              <label className="flex items-start gap-2 text-14">
                <input name="accept_privacy" type="checkbox" className="mt-1 accent-brand-green" required />
                <span>Принимаю <Link to="/privacy" target="_blank" rel="noopener" className="text-brand-green underline">политику конфиденциальности</Link></span>
              </label>
              <label className="flex items-start gap-2 text-14">
                <input name="accept_terms" type="checkbox" className="mt-1 accent-brand-green" required />
                <span>Принимаю условия <Link to="/oferta" target="_blank" rel="noopener" className="text-brand-green underline">публичной оферты</Link></span>
              </label>
            </>
          )}
          {step === 'code' && (
            <>
              <p className="break-all text-14 text-ink-secondary">Введите код, отправленный на {email.trim()}.</p>
              <label className="block space-y-2 text-14 font-medium">
                <span>Код из письма</span>
                <Input name="code" inputMode="numeric" autoComplete="one-time-code" value={code}
                  onChange={(event) => setCode(event.target.value.replace(/\D/g, '').slice(0, 4))}
                  pattern="[0-9]{4}" required tone="outline" shape="rounded" />
              </label>
            </>
          )}
          {step === 'profile' && (
            <>
              <RegistrationField label="Фамилия" name="last_name" autoComplete="family-name" />
              <RegistrationField label="Имя" name="first_name" autoComplete="given-name" />
              <RegistrationField label="Отчество (необязательно)" name="patronymic" required={false} />
              <RegistrationField label="Телефон" name="phone" type="tel" autoComplete="tel" />
              <label className="flex items-start gap-2 text-14">
                <input name="email_promotions" type="checkbox" className="mt-1 accent-brand-green" />
                <span>Хочу получать акции и предложения на подтверждённый email. Можно отказаться в любой момент.</span>
              </label>
            </>
          )}
          <Button type="submit" isLoading={busy} size="lg" shape="rounded" fullWidth>
            {step === 'email' ? 'Отправить код' : step === 'code' ? 'Подтвердить код' : 'Зарегистрироваться'}
          </Button>
          {step === 'code' && (
            <div className="flex flex-wrap gap-2">
              <Button variant="outline" size="sm" shape="rounded" disabled={busy || resendSeconds > 0} onClick={resend}>
                {resendSeconds ? `Отправить повторно через ${resendSeconds} с` : 'Отправить повторно'}
              </Button>
              <Button variant="ghost" size="sm" disabled={busy} onClick={restart}>Изменить email</Button>
            </div>
          )}
        </form>
      )}
      {step === 'email' && loginEnabled && (onSwitch || switchTo) && (
        <p className="mt-4 text-center text-14">
          Уже есть аккаунт?{' '}
          {onSwitch ? (
            <button type="button" className="text-brand-green underline" disabled={busy} onClick={onSwitch}>Войти</button>
          ) : <Link to={switchTo!} className="text-brand-green underline">Войти</Link>}
        </p>
      )}
    </>
  );
}

function RegistrationField({
  label,
  required = true,
  maxLength = 255,
  ...props
}: React.ComponentProps<typeof Input> & { label: string }) {
  return (
    <label className="block space-y-2 text-14 font-medium">
      <span>{label}</span>
      <Input required={required} maxLength={maxLength} tone="outline" shape="rounded" {...props} />
    </label>
  );
}
