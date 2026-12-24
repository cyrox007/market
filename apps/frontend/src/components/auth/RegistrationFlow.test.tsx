import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, expect, it, vi } from 'vitest';
import RegisterForm from './RegisterForm';

const mocks = vi.hoisted(() => ({
  startRegistration: vi.fn(),
  verifyRegistration: vi.fn(),
  resendRegistrationCode: vi.fn(),
  register: vi.fn(),
}));
vi.mock('../../lib/api', () => ({ api: { auth: mocks } }));
vi.mock('../../hooks/useAuth', () => ({ useAuth: () => ({ register: mocks.register }) }));
vi.mock('../../hooks/usePublicAuthSettings', () => ({
  usePublicAuthSettings: () => ({ ready: true, registrationEnabled: true, loginEnabled: true }),
}));

afterEach(() => {
  cleanup();
  vi.unstubAllEnvs();
  vi.resetAllMocks();
});

function fill(label: string, value: string) {
  fireEvent.change(screen.getByLabelText(label, { exact: true }), { target: { value } });
}

it('moves from email through a four-digit code to a result without signing in', async () => {
  vi.stubEnv('VITE_REGISTRATION_FLOW_ENABLED', 'true');
  mocks.startRegistration.mockResolvedValue({ registration_id: 'draft', expires_in: 300, resend_after: 30 });
  mocks.verifyRegistration
    .mockRejectedValueOnce({ data: { errors: { code: ['Неверный код подтверждения.'] } } })
    .mockResolvedValueOnce({ verified: true, expires_in: 300 });
  mocks.register.mockResolvedValue(false);
  const onSuccess = vi.fn();
  render(<MemoryRouter><RegisterForm onSuccess={onSuccess} /></MemoryRouter>);

  fill('Email', 'buyer@example.com');
  fill('Пароль', 'secure-password');
  fill('Подтвердите пароль', 'secure-password');
  for (const checkbox of screen.getAllByRole('checkbox')) fireEvent.click(checkbox);
  fireEvent.click(screen.getByRole('button', { name: 'Отправить код' }));
  expect(await screen.findByRole('button', { name: /Отправить повторно/ })).toBeDisabled();

  fill('Код из письма', '0012');
  fireEvent.click(screen.getByRole('button', { name: 'Подтвердить код' }));
  expect(await screen.findByRole('alert')).toHaveTextContent('Неверный код');

  fill('Код из письма', '0123');
  fireEvent.click(screen.getByRole('button', { name: 'Подтвердить код' }));
  await screen.findByLabelText('Имя');
  expect(screen.getByRole('checkbox', { name: /Хочу получать акции/ })).not.toBeChecked();
  fill('Имя', 'Иван');
  fill('Фамилия', 'Петров');
  fill('Телефон', '+79991234567');
  fireEvent.click(screen.getByRole('button', { name: 'Зарегистрироваться' }));
  expect(await screen.findByText(/Аккаунт создан/)).toBeVisible();
  expect(mocks.verifyRegistration).toHaveBeenLastCalledWith('draft', '0123');
  expect(mocks.register).toHaveBeenCalledWith(expect.objectContaining({ registration_id: 'draft', first_name: 'Иван', email_promotions: false }));
  expect(onSuccess).not.toHaveBeenCalled();
});

it('resends a fresh code and offers a restart when the draft expires on the server', async () => {
  vi.stubEnv('VITE_REGISTRATION_FLOW_ENABLED', 'true');
  mocks.startRegistration.mockResolvedValue({ registration_id: 'draft', expires_in: 300, resend_after: 0 });
  mocks.resendRegistrationCode.mockResolvedValue({ expires_in: 300, resend_after: 30 });
  mocks.verifyRegistration.mockRejectedValue({
    status: 422,
    data: { errors: { registration_id: ['Срок истёк.'] } },
  });
  render(<MemoryRouter><RegisterForm onSuccess={vi.fn()} /></MemoryRouter>);

  fill('Email', 'buyer@example.com');
  fill('Пароль', 'secure-password');
  fill('Подтвердите пароль', 'secure-password');
  for (const checkbox of screen.getAllByRole('checkbox')) fireEvent.click(checkbox);
  fireEvent.click(screen.getByRole('button', { name: 'Отправить код' }));
  fireEvent.click(await screen.findByRole('button', { name: 'Отправить повторно' }));
  expect(await screen.findByRole('status')).toHaveTextContent('Новый код отправлен');
  expect(screen.getByRole('button', { name: /Отправить повторно/ })).toBeDisabled();
  expect(mocks.resendRegistrationCode).toHaveBeenCalledExactlyOnceWith('draft');

  fill('Код из письма', '0034');
  fireEvent.click(screen.getByRole('button', { name: 'Подтвердить код' }));
  expect(await screen.findByRole('alert')).toHaveTextContent('Срок действия регистрации истёк');
  fireEvent.click(screen.getByRole('button', { name: 'Начать заново' }));
  expect(screen.getByLabelText('Email', { exact: true })).toHaveValue('buyer@example.com');
});

it('passes explicit marketing consent only on the verified final form', async () => {
  vi.stubEnv('VITE_REGISTRATION_FLOW_ENABLED', 'true');
  mocks.startRegistration.mockResolvedValue({ registration_id: 'draft', expires_in: 300, resend_after: 30 });
  mocks.verifyRegistration.mockResolvedValue({ verified: true, expires_in: 300 }); mocks.register.mockResolvedValue(true);
  const success = vi.fn();
  render(<MemoryRouter><RegisterForm onSuccess={success} /></MemoryRouter>);
  fill('Email','buyer@example.com'); fill('Пароль','secure-password'); fill('Подтвердите пароль','secure-password');
  for (const checkbox of screen.getAllByRole('checkbox')) fireEvent.click(checkbox);
  expect(screen.queryByRole('checkbox', { name: /Хочу получать акции/ })).not.toBeInTheDocument();
  fireEvent.click(screen.getByRole('button',{ name:'Отправить код' }));
  await screen.findByLabelText('Код из письма'); fill('Код из письма','0123'); fireEvent.click(screen.getByRole('button',{ name:'Подтвердить код' }));
  const choice=await screen.findByRole('checkbox',{ name:/Хочу получать акции/ }); expect(choice).not.toBeChecked(); fireEvent.click(choice);
  fill('Имя','Иван'); fill('Фамилия','Петров'); fill('Телефон','+79991234567'); fireEvent.click(screen.getByRole('button',{name:'Зарегистрироваться'}));
  await waitFor(() => expect(success).toHaveBeenCalled());
  expect(mocks.register).toHaveBeenCalledWith(expect.objectContaining({ email_promotions: true }));
});
