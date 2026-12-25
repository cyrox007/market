import useSWR from 'swr';
import { api } from '../../../lib/api';
import { buildProductContacts } from '../lib/productContacts';
import { usePublicContact } from '../../../hooks/usePublicContact';

const OPTIONS = { revalidateOnFocus: false, dedupingInterval: 300_000 };

/** Контакты из админки и магазин города; отсутствующие данные не подменяются демо */
export function useProductContacts(city: string | null) {
  const { contact } = usePublicContact();
  const { data: stores } = useSWR(
    city ? ['/stores', city] : null,
    () => api.stores.list({ city: city! }),
    OPTIONS,
  );
  return buildProductContacts(contact, stores?.data ?? [], city);
}
