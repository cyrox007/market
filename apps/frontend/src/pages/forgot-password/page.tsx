import { type FormEvent, useState } from 'react';
import { api } from '../../lib/api';
import { apiErrorMessage } from '../../lib/api-error';
import RecoveryPage from '../../components/auth/RecoveryPage';
import { Button, Input } from '../../components/ui/primitives';

export default function ForgotPasswordPage() {
  const [email, setEmail] = useState('');
  const [isLoading, setIsLoading] = useState(false);
  const [error, setError] = useState('');
  const [sent, setSent] = useState(false);

  async function submit(event: FormEvent) {
    event.preventDefault();
    if (isLoading) return;
    setError('');
    setIsLoading(true);
    try {
      await api.auth.forgotPassword(email.trim());
      setSent(true);
    } catch (problem) {
      setError(apiErrorMessage(problem, 'Не удалось отправить письмо. Попробуйте ещё раз.'));
    } finally {
      setIsLoading(false);
    }
  }

  return (
    <RecoveryPage title="Восстановление пароля">
      {sent ? (
        <p role="status" className="text-14 text-ink-secondary">
          Если этот адрес привязан к аккаунту, на него придёт письмо со ссылкой для восстановления пароля.
        </p>
      ) : (
        <form onSubmit={submit} className="space-y-4">
          <p className="text-14 text-ink-secondary">Укажите email, который использовали при регистрации.</p>
          {error && <p role="alert" className="text-14 text-brand-red">{error}</p>}
          <div className="space-y-2">
            <label htmlFor="recovery-email" className="text-14 font-medium">Email</label>
            <Input id="recovery-email" type="email" autoComplete="email" value={email}
              onChange={(event) => setEmail(event.target.value)} required tone="outline" shape="rounded" />
          </div>
          <Button type="submit" isLoading={isLoading} size="lg" shape="rounded" fullWidth className="shadow-card">
            Отправить ссылку
          </Button>
        </form>
      )}
    </RecoveryPage>
  );
}
