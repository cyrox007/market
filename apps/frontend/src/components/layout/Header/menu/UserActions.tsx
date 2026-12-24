import { Link } from 'react-router-dom';
import type { ReactNode } from 'react';
import { ArrowLeftRight, Heart, ShoppingCart, User } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import CounterBadge from './CounterBadge';
import { cn } from '../../../../lib/cn';
import { useCartPanel } from '../../../../contexts/cart-panel-context';

interface UserActionsProps {
  compareCount?: number;
  wishlistCount?: number;
  cartCount?: number;
  /** Вошедшему пользователю подпись меняется на «Кабинет» */
  isAuthenticated?: boolean;
  profileAction?: ReactNode;
  className?: string;
}

interface ActionItem {
  to: string;
  label: string;
  icon: LucideIcon;
  count?: number;
}

/** Правая группа шапки. Замеры — market-docs/13-header.md */
export default function UserActions({
  compareCount = 0,
  wishlistCount = 0,
  cartCount = 0,
  isAuthenticated = false,
  profileAction,
  className,
}: UserActionsProps) {
  const { openCart } = useCartPanel();
  const items: ActionItem[] = [
    { to: '/compare', label: 'Сравнить', icon: ArrowLeftRight, count: compareCount },
    { to: '/favorites', label: 'Избранное', icon: Heart, count: wishlistCount },
    { to: '/cart', label: 'Корзина', icon: ShoppingCart, count: cartCount },
  ];
  if (!profileAction) {
    items.push({
      to: isAuthenticated ? '/account' : '/login',
      label: isAuthenticated ? 'Кабинет' : 'Войти',
      icon: User,
    });
  }

  return (
    <nav className={cn('flex items-start gap-5', className)} aria-label="Личные разделы">
      {items.map(({ to, label, icon: Icon, count }) => (
        <Link
          key={to}
          to={to}
          onClick={to === '/cart' ? (event) => {
            if (event.button || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            event.preventDefault(); openCart();
          } : undefined}
          // Ниже 980 подпись скрыта display:none, а иконка и счётчик aria-hidden —
          // без своего имени ссылка осталась бы для читалки безымянной
          aria-label={count && count > 0 ? `${label}, ${count}` : label}
          className="group inline-flex flex-col items-center gap-0.5 text-14 text-ink outline-none transition-colors hover:text-ink-secondary focus-visible:text-ink-secondary"
        >
          <span className="relative inline-flex">
            <Icon className="size-6" aria-hidden="true" />
            {count !== undefined && <CounterBadge count={count} />}
          </span>
          {/* Ниже 980 в макете остаются одни иконки со счётчиками */}
          <span className="whitespace-nowrap max-md:hidden">{label}</span>
        </Link>
      ))}
      {profileAction}
    </nav>
  );
}
