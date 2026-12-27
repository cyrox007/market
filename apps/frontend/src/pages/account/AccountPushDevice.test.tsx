import { cleanup, fireEvent, render, screen, waitFor, act } from '@testing-library/react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import AccountPushDevice from './AccountPushDevice';

const mocks = vi.hoisted(() => ({
  auth: { user: { id: 1 }, sessionRevision: 1 }, status: vi.fn(), subscribe: vi.fn(), revoke: vi.fn(),
  registration: vi.fn(), supported: vi.fn(() => true), decode: vi.fn(() => new ArrayBuffer(65)),
}));
vi.mock('../../lib/api', () => ({ api: { customerPush: { status: mocks.status, subscribe: mocks.subscribe, revoke: mocks.revoke } } }));
vi.mock('../../hooks/useAuth', () => ({ useAuth: () => mocks.auth }));
vi.mock('../../lib/customer-push', () => ({ ownPushRegistration: mocks.registration, pushSupported: mocks.supported, decodeVapidKey: mocks.decode }));
const available = { enabled: true, subscribed: false, account_enabled: false, public_key: 'synthetic', scope: 'scope-one' };
const unsubscribe = vi.fn(async () => true);
const json = { endpoint: 'https://fcm.googleapis.com/fcm/send/synthetic', keys: { p256dh: 'public', auth: 'auth' } };
const browserSubscribe = vi.fn(async () => ({ unsubscribe, toJSON: () => json }));
const getSubscription = vi.fn(async () => null as any);
const requestPermission = vi.fn(async () => 'granted');

beforeEach(() => {
  vi.clearAllMocks(); mocks.auth.user = { id: 1 }; mocks.auth.sessionRevision = 1;
  mocks.status.mockResolvedValue(available); mocks.subscribe.mockResolvedValue({ subscribed: true }); mocks.revoke.mockResolvedValue({ subscribed: false, scope: 'scope-new' });
  mocks.registration.mockResolvedValue({ pushManager: { subscribe: browserSubscribe, getSubscription } });
  vi.stubGlobal('Notification', { permission: 'default', requestPermission });
  Object.defineProperty(navigator, 'serviceWorker', { value: new EventTarget(), configurable: true });
});
afterEach(() => { cleanup(); vi.unstubAllGlobals(); delete (navigator as any).serviceWorker; });

it('never prompts automatically, enables only by explicit click, then independently revokes', async () => {
  render(<AccountPushDevice onDisableAll={vi.fn()} />);
  const enable = await screen.findByRole('button', { name: 'Включить на этом устройстве' });
  expect(requestPermission).not.toHaveBeenCalled(); expect(mocks.subscribe).not.toHaveBeenCalled();
  fireEvent.click(enable);
  expect(await screen.findByRole('button', { name: 'Отключить на этом устройстве' })).toBeEnabled();
  expect(requestPermission).toHaveBeenCalledTimes(1); expect(mocks.subscribe).toHaveBeenCalledExactlyOnceWith(1, available.scope, json);
  getSubscription.mockResolvedValueOnce({ unsubscribe });
  fireEvent.click(screen.getByRole('button', { name: 'Отключить на этом устройстве' }));
  await waitFor(() => expect(mocks.revoke).toHaveBeenCalledExactlyOnceWith(1, available.scope));
  expect(await screen.findByRole('button', { name: 'Включить на этом устройстве' })).toBeEnabled();
  expect(unsubscribe).toHaveBeenCalledTimes(1);
});

it('does not enroll on denied permission or after account switch while prompt is pending', async () => {
  requestPermission.mockResolvedValueOnce('denied');
  const view = render(<AccountPushDevice onDisableAll={vi.fn()} />);
  fireEvent.click(await screen.findByRole('button', { name: 'Включить на этом устройстве' }));
  expect(await screen.findByRole('alert')).toHaveTextContent('Разрешите уведомления');
  expect(browserSubscribe).not.toHaveBeenCalled();
  let finish!: (value: string) => void;
  requestPermission.mockImplementationOnce(() => new Promise(resolve => { finish = resolve; }));
  fireEvent.click(screen.getByRole('button', { name: 'Включить на этом устройстве' }));
  mocks.auth.user = { id: 2 }; mocks.auth.sessionRevision = 2;
  view.rerender(<AccountPushDevice onDisableAll={vi.fn()} />);
  await act(async () => finish('granted'));
  expect(mocks.subscribe).not.toHaveBeenCalled();
  expect(browserSubscribe).not.toHaveBeenCalled();
});

it('revokes an existing server consent on permission loss without asking again', async () => {
  mocks.status.mockResolvedValue({ ...available, subscribed: true, account_enabled: true });
  vi.stubGlobal('Notification', { permission: 'denied', requestPermission });
  render(<AccountPushDevice onDisableAll={vi.fn()} />);
  await waitFor(() => expect(mocks.revoke).toHaveBeenCalledExactlyOnceWith(1, available.scope));
  expect(await screen.findByRole('button', { name: 'Включить на этом устройстве' })).toBeEnabled();
  expect(requestPermission).not.toHaveBeenCalled();
});
