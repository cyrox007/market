import { useCallback, useMemo, useState, type ReactNode } from 'react';
import { CartPanelContext } from './cart-panel-context';

export function CartPanelProvider({ children }: { children: ReactNode }) {
  const [isOpen, setOpen] = useState(false);
  const [notice, setNotice] = useState<string>();
  const openCart = useCallback((options?: { notice: string }) => {
    setNotice(options?.notice);
    setOpen(true);
  }, []);
  const closeCart = useCallback(() => setOpen(false), []);
  const value = useMemo(() => ({ isOpen, openCart, closeCart, notice }), [isOpen, openCart, closeCart, notice]);
  return <CartPanelContext.Provider value={value}>{children}</CartPanelContext.Provider>;
}
