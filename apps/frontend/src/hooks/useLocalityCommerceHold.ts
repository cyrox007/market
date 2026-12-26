import { useCallback, useEffect, useRef } from 'react';
import { holdLocalityCommerce } from '../lib/locality-commerce';

/** Protect only the lifetime of an explicitly opened locality/cart/purchase form. */
export function useLocalityCommerceHold() {
  const releaseRef = useRef<(() => void) | null>(null);
  const acquire = useCallback(() => {
    if (!releaseRef.current) releaseRef.current = holdLocalityCommerce();
  }, []);
  const release = useCallback(() => {
    releaseRef.current?.();
    releaseRef.current = null;
  }, []);
  useEffect(() => release, [release]);
  return { acquire, release };
}
