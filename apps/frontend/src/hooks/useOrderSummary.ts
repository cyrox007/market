import useSWR from 'swr';
import { api } from '../lib/api';
import { runSessionRead } from '../lib/session-queue';

/** Кабинет, список заказов и шапка используют общую сводку для конкретного пользователя. */
export function useOrderSummary(userId: number | undefined, enabled = true) {
  return useSWR(
    userId && enabled ? ['account', userId, 'order-summary'] : null,
    () => runSessionRead(api.orders.summary),
    { keepPreviousData: false, shouldRetryOnError: false, refreshInterval: 60_000 },
  );
}
