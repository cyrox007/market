import useSWR from 'swr';
import { useSSR } from '../contexts/ssr-context';
import { api } from '../lib/api';

/** One shared key. SSR snapshot avoids duplicate hydration requests; focus/reconnect refresh. */
export function usePublicContact() {
  const initial = useSSR()?.home?.contact;
  const { data, error, mutate } = useSWR('/contact', () => api.contact.get(), {
    revalidateIfStale: initial === undefined,
    revalidateOnFocus: true,
    revalidateOnReconnect: true,
    dedupingInterval: 2_000,
    focusThrottleInterval: 2_000,
  });
  return { contact: data?.contact ?? null, error, mutate };
}
