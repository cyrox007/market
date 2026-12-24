import { NavLink } from 'react-router-dom';
import { ArrowLeftRight, Heart, House, ShoppingCart, User } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import CounterBadge from '../Header/menu/CounterBadge';
import { useCartPanel } from '../../../contexts/cart-panel-context';

interface BottomBarProps {
  compareCount?: number;
  wishlistCount?: number;
  cartCount?: number;
  isAuthenticated?: boolean;
  onGuestProfileClick?: () => void;
  onProfileClick?: () => void;
  profileOpen?: boolean;
  profileUnreadCount?: number;
  profileLoading?: boolean;
  showProfile?: boolean;
}

interface TabItem {
  to: string;
  label: string;
  icon: LucideIcon;
  count?: number;
  /** Только точное совпадение — иначе «Главная» горит на любой странице */
  end?: boolean;
}

/** Нижнее меню ниже 550. Замеры — market-docs/27-bottom-bar.md */
export default function BottomBar({
  compareCount = 0,
  wishlistCount = 0,
  cartCount = 0,
  isAuthenticated = false,
  onGuestProfileClick,
  onProfileClick, profileOpen, profileUnreadCount,
  profileLoading = false,
  showProfile = true,
}: BottomBarProps) {
  const { openCart } = useCartPanel();
  const tabs: TabItem[] = [
    { to: '/', label: 'Главная', icon: House, end: true },
    { to: '/compare', label: 'Сравнить', icon: ArrowLeftRight, count: compareCount },
    { to: '/cart', label: 'Корзина', icon: ShoppingCart, count: cartCount },
    { to: '/favorites', label: 'Избранное', icon: Heart, count: wishlistCount },
  ];
  if (showProfile)
    tabs.push({ to: isAuthenticated ? '/account' : '/login', label: 'Профиль', icon: User, count: isAuthenticated ? profileUnreadCount : undefined });

  return (
    <nav
      aria-label="Нижнее меню"
      className="fixed inset-x-0 bottom-0 z-30 hidden border-t border-surface-border bg-surface px-2 pb-[calc(4px+env(safe-area-inset-bottom))] pt-1 max-vsm:flex"
    >
      {tabs.map(({ to, label, icon: Icon, count, end }) => {
        const tabClass =
          'flex min-w-0 flex-1 flex-col items-center gap-1 py-2 text-12 font-medium outline-none transition-colors focus-visible:text-brand-green motion-reduce:transition-none';
        const content = (
          <>
            <span className="relative inline-flex">
              <Icon className="size-6" strokeWidth={1.6} aria-hidden="true" />
              {count !== undefined && <CounterBadge count={count} />}
            </span>
            <span className="whitespace-nowrap">{label}</span>
          </>
        );
        if ((to === '/login' && onGuestProfileClick) || (to === '/account' && onProfileClick)) {
          return (
            <button
              key={label}
              type="button"
              aria-haspopup="dialog"
              disabled={profileLoading}
              onClick={to === '/account' ? onProfileClick : onGuestProfileClick}
              aria-expanded={to === '/account' ? Boolean(profileOpen) : undefined}
              aria-label={label}
              aria-description={to === '/account' && count !== undefined ? `Непрочитанных уведомлений: ${count}` : undefined}
              className={`${tabClass} text-ink-secondary`}
            >
              {content}
            </button>
          );
        }
        return (
          <NavLink
            key={label}
            to={to}
            onClick={
              to === '/cart'
                ? (event) => {
                    if (
                      event.button ||
                      event.ctrlKey ||
                      event.metaKey ||
                      event.shiftKey ||
                      event.altKey
                    )
                      return;
                    event.preventDefault();
                    openCart();
                  }
                : undefined
            }
            end={end}
            aria-label={count && count > 0 ? `${label}, ${count}` : undefined}
            className={({ isActive }) =>
              `${tabClass} ${isActive ? 'text-ink' : 'text-ink-secondary'}`
            }
          >
            {content}
          </NavLink>
        );
      })}
    </nav>
  );
}
