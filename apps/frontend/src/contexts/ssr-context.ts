import { createContext, useContext } from 'react';
import type { SSRContext as SSRData } from '../types/ssr';
import type { StorefrontReader } from '../lib/storefront-bootstrap';

export interface SSRContextType {
  data: SSRData;
  storefrontRead?: StorefrontReader;
}

export const SSRContext = createContext<SSRContextType | undefined>(undefined);

export function useSSR() {
  const context = useContext(SSRContext);
  return context?.data;
}

export function useStorefrontReader() {
  return useContext(SSRContext)?.storefrontRead;
}
