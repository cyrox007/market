import useSWR from 'swr';
import { useSSR } from '../contexts/ssr-context';
import { api } from '../lib/api';
import type { ApiRequestError } from '../lib/api-error';

function reconciliationBlocked(error: unknown): boolean {
  const failure=error as Partial<ApiRequestError> | null;
  return failure?.status===503 && typeof failure.data==='object' && failure.data!==null
    && (failure.data as {code?:unknown}).code==='contact_settings_reconciliation_required';
}

/** One shared key. SSR snapshot avoids duplicate hydration requests; focus/reconnect refresh. */
export function usePublicContact(enabled = true) {
  const initial = useSSR()?.home?.contact;
  const { data, error, mutate } = useSWR(enabled ? '/contact' : null, () => api.contact.get(), {
    revalidateIfStale: initial === undefined,
    revalidateOnFocus: true,
    revalidateOnReconnect: true,
    dedupingInterval: 2_000,
    focusThrottleInterval: 2_000,
    shouldRetryOnError: error=>!reconciliationBlocked(error),
  });
  return { contact: reconciliationBlocked(error) ? null : data?.contact ?? null, error, mutate };
}
