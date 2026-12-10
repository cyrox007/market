import { fireEvent, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { expect, it, vi } from 'vitest';
import { api } from '../../lib/api';
import ResetPassword from './page';

vi.mock('../../lib/api', () => ({ api: { auth: { resetPassword: vi.fn() } } }));
vi.mock('../../hooks/usePublicAuthSettings', () => ({
  usePublicAuthSettings: () => ({ ready: true, loginEnabled: false }),
}));

it('opens an email link and lets a buyer return home after resetting with login disabled', async () => {
  render(
    <MemoryRouter initialEntries={['/reset-password?token=email-token&email=buyer%40example.com']}>
      <ResetPassword />
    </MemoryRouter>,
  );
  for (const name of ['Новый пароль', 'Подтверждение пароля']) {
    fireEvent.change(screen.getByLabelText(name, { exact: true }), { target: { value: 'new-password' } });
  }
  fireEvent.click(screen.getByRole('button', { name: 'Сохранить новый пароль' }));
  expect(await screen.findByRole('status')).toHaveTextContent('Пароль успешно изменён');
  expect(screen.getByRole('link', { name: 'На главную' })).toHaveAttribute('href', '/');
  expect(api.auth.resetPassword).toHaveBeenCalledWith({
    email: 'buyer@example.com',
    token: 'email-token',
    password: 'new-password',
    password_confirmation: 'new-password',
  });
});
