import { useCallback, useMemo, useState, type ReactNode } from 'react';
import { CartPanelContext } from './cart-panel-context';
import { useLocalityCommerceHold } from '../hooks/useLocalityCommerceHold';

export function CartPanelProvider({ children }: { children: ReactNode }) {
  const [isOpen, setOpen] = useState(false);
  const [notice, setNotice] = useState<string>();
  const { acquire, release } = useLocalityCommerceHold();
  const openCart = useCallback((options?: { notice: string }) => {
    acquire();
    setNotice(options?.notice);
    setOpen(true);
  }, [acquire]);
  const closeCart = useCallback(() => { setOpen(false); release(); }, [release]);
  const value = useMemo(() => ({ isOpen, openCart, closeCart, notice }), [isOpen, openCart, closeCart, notice]);
  return <CartPanelContext.Provider value={value}>{children}</CartPanelContext.Provider>;
}
