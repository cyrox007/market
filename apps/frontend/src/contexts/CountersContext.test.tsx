import { act, cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { CountersProvider } from './CountersContext';
import { useCounters } from '../hooks/useCounters';
import { api } from '../lib/api';
import { STOREFRONT_DATA_CHANGED, STOREFRONT_SESSION_CHANGED } from '../lib/session-queue';

vi.mock('../lib/api', () => ({ api: { counters: { all: vi.fn() } } }));
afterEach(cleanup);
beforeEach(() => vi.resetAllMocks());

function Counts() {
  const counters = useCounters();
  return <>{counters.isLoading ? <p>Загрузка</p> : counters.error ? <p>Ошибка счетчиков</p> : <p>Избранное: {counters.wishlistCount}</p>}
    <button onClick={() => { void counters.refreshAllCounts(); }}>Повторить</button>
    <button onClick={() => { void Promise.all([counters.refreshCartCount(), counters.refreshWishlistCount(), counters.refreshCompareCount()]); }}>Обновить все три</button></>;
}

it('exposes a failed counters request and allows an immediate successful retry', async () => {
  vi.mocked(api.counters.all).mockRejectedValueOnce(new Error('offline'))
    .mockResolvedValueOnce({ cart: 0, wishlist: 4, compare: 2 });
  render(<CountersProvider><Counts /></CountersProvider>);
  expect(await screen.findByText('Ошибка счетчиков')).toBeInTheDocument();
  expect(screen.queryByText('Избранное: 0')).not.toBeInTheDocument();
  fireEvent.click(screen.getByRole('button', { name: 'Повторить' }));
  expect(await screen.findByText('Избранное: 4')).toBeInTheDocument();
});

it('uses server-provided counters immediately without an extra initial request', () => {
  render(<CountersProvider initialCounters={{ cartCount: 1, wishlistCount: 3, compareCount: 2 }}><Counts /></CountersProvider>);
  expect(screen.getByText('Избранное: 3')).toBeInTheDocument();
  expect(api.counters.all).not.toHaveBeenCalled();
});

it('keeps known counts visible during background refresh', async () => {
  let finish!: (value: { cart: number; wishlist: number; compare: number }) => void;
  vi.mocked(api.counters.all).mockImplementationOnce(() => new Promise((resolve) => { finish = resolve; }));
  render(<CountersProvider initialCounters={{ cartCount: 0, wishlistCount: 4, compareCount: 2 }}><Counts /></CountersProvider>);
  fireEvent.click(screen.getByRole('button', { name: 'Повторить' }));
  await waitFor(() => expect(api.counters.all).toHaveBeenCalledTimes(1));
  const showedLoading = screen.queryByText('Загрузка') !== null;
  await act(async () => { finish({ cart: 0, wishlist: 5, compare: 2 }); });
  expect(showedLoading).toBe(false);
  expect(screen.getByText('Избранное: 5')).toBeInTheDocument();
});


it('does not poll while the page is idle', async () => {
  vi.useFakeTimers();
  try {
    render(<CountersProvider initialCounters={{ cartCount: 1, wishlistCount: 3, compareCount: 2 }}><Counts /></CountersProvider>);
    await act(async () => { await vi.advanceTimersByTimeAsync(120_000); });
    expect(api.counters.all).not.toHaveBeenCalled();
  } finally {
    cleanup();
    vi.useRealTimers();
  }
});

it('shares a single aggregate request for simultaneous individual counter refreshes', async () => {
  vi.mocked(api.counters.all).mockResolvedValue({ cart: 1, wishlist: 8, compare: 2 });
  render(<CountersProvider initialCounters={{ cartCount: 1, wishlistCount: 3, compareCount: 2 }}><Counts /></CountersProvider>);
  fireEvent.click(screen.getByRole('button', { name: 'Обновить все три' }));
  expect(await screen.findByText('Избранное: 8')).toBeInTheDocument();
  expect(api.counters.all).toHaveBeenCalledOnce();
});

it('refreshes cross-tab counters and clears old account counters on session change', async () => {
  let finish!: (value: { cart: number; wishlist: number; compare: number }) => void;
  vi.mocked(api.counters.all).mockResolvedValueOnce({ cart: 1, wishlist: 8, compare: 2 })
    .mockImplementationOnce(() => new Promise(resolve => { finish = resolve; }));
  render(<CountersProvider initialCounters={{ cartCount: 1, wishlistCount: 3, compareCount: 2 }}><Counts /></CountersProvider>);
  act(() => { window.dispatchEvent(new Event(STOREFRONT_DATA_CHANGED)); });
  expect(await screen.findByText('Избранное: 8')).toBeInTheDocument();
  act(() => { window.dispatchEvent(new Event(STOREFRONT_SESSION_CHANGED)); });
  expect(screen.queryByText('Избранное: 8')).not.toBeInTheDocument();
  await waitFor(() => expect(api.counters.all).toHaveBeenCalledTimes(2));
  await act(async () => finish({ cart: 0, wishlist: 0, compare: 0 }));
  expect(await screen.findByText('Избранное: 0')).toBeInTheDocument();
});
