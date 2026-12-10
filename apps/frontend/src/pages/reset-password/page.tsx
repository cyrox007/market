import { type FormEvent, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { api } from '../../lib/api';
import { apiErrorMessage } from '../../lib/api-error';
import RecoveryPage from '../../components/auth/RecoveryPage';
import { Button, Input } from '../../components/ui/primitives';

const invalidLink = 'Ссылка для восстановления недействительна или устарела.';

export default function ResetPasswordPage() {
  const [params] = useSearchParams();
  const token = params.get('token') || '';
  const [email, setEmail] = useState(params.get('email') || '');
  const [password, setPassword] = useState('');
  const [confirmation, setConfirmation] = useState('');
  const [isLoading, setIsLoading] = useState(false);
  const [error, setError] = useState('');
  const [expired, setExpired] = useState(false);
  const [complete, setComplete] = useState(false);

  async function submit(event: FormEvent) {
    event.preventDefault();
    if (!token || isLoading) return;
    if (password !== confirmation) {
      setError('Пароли не совпадают.');
      return;
    }
    setError('');
    setIsLoading(true);
    try {
      await api.auth.resetPassword({ email: email.trim(), token, password, password_confirmation: confirmation });
      setComplete(true);
    } catch (problem) {
      const issue = problem as { status?: number; data?: { errors?: object } };
      if (issue?.status === 422 && !issue.data?.errors) setExpired(true);
      else setError(apiErrorMessage(problem, 'Не удалось изменить пароль. Проверьте данные и попробуйте ещё раз.'));
    } finally {
      setIsLoading(false);
    }
  }

  return (
    <RecoveryPage title="Установка нового пароля">
      {complete ? (
        <p role="status" className="text-14 text-ink-secondary">Пароль успешно изменён.</p>
      ) : !token || expired ? (
        <div className="space-y-4">
          <p role="alert" className="text-14 text-brand-red">{invalidLink}</p>
          <Button to="/forgot-password" shape="rounded" fullWidth>Запросить новую ссылку</Button>
        </div>
      ) : (
        <form onSubmit={submit} className="space-y-4">
          {error && (
            <div className="space-y-2">
              <p role="alert" className="text-14 text-brand-red">{error}</p>
              <Button to="/forgot-password" variant="ghost" size="sm">Запросить новую ссылку</Button>
            </div>
          )}
          <div className="space-y-2">
            <label htmlFor="reset-email" className="text-14 font-medium">Email</label>
            <Input id="reset-email" type="email" autoComplete="email" value={email}
              onChange={(event) => setEmail(event.target.value)} required tone="outline" shape="rounded" />
          </div>
          <div className="space-y-2">
            <label htmlFor="reset-password" className="text-14 font-medium">Новый пароль</label>
            <Input id="reset-password" type="password" autoComplete="new-password" value={password}
              onChange={(event) => setPassword(event.target.value)} required minLength={8} tone="outline" shape="rounded" />
          </div>
          <div className="space-y-2">
            <label htmlFor="reset-confirm" className="text-14 font-medium">Подтверждение пароля</label>
            <Input id="reset-confirm" type="password" autoComplete="new-password" value={confirmation}
              onChange={(event) => setConfirmation(event.target.value)} required minLength={8} tone="outline" shape="rounded" />
          </div>
          <Button type="submit" isLoading={isLoading} size="lg" shape="rounded" fullWidth className="shadow-card">
            Сохранить новый пароль
          </Button>
        </form>
      )}
    </RecoveryPage>
  );
}
