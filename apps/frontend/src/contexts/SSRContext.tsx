import { useMemo, useState, type ReactNode } from 'react';
import { api } from '../lib/api';
import { createStorefrontReader } from '../lib/storefront-bootstrap';
import type { SSRContext as SSRData } from '../types/ssr';
import { SSRContext } from './ssr-context';

interface SSRProviderProps {
  children: ReactNode;
  data: SSRData;
}

/** Стабильная ссылка value, чтобы не вызывать лишние ре-рендеры и циклы в потребителях (useEffect с initialProducts). */
export function SSRProvider({ children, data }: SSRProviderProps) {
  const [storefrontRead] = useState(() => createStorefrontReader((regionId) => api.storefront.bootstrap(regionId)));
  const [receivedAt] = useState(() => Date.now());
  const value = useMemo(() => ({
    data: data.product || data.productNotFoundSlug ? { ...data, productSnapshotReceivedAt: receivedAt } : data,
    storefrontRead,
  }), [data, receivedAt, storefrontRead]);
  return <SSRContext.Provider value={value}>{children}</SSRContext.Provider>;
}
