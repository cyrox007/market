import { Link } from 'react-router-dom';
import { ChevronDown, Clock, MapPin, MessageCircle, Phone } from 'lucide-react';
import { cn } from '../../../../lib/cn';
import { DISABLED_LINK } from '../lib/container';
import { STOREFRONT_CONTAINER } from '../../../../lib/layout';
import { SupportLauncher } from '../../../support/SupportLauncher';

interface TopBarLink {
  to: string;
  label: string;
  /** Маршрута под раздел ещё нет: рисуем приглушённым и не кликаем */
  disabled?: boolean;
}

interface TopBarProps {
  city?: string;
  onCityClick?: () => void;
  links?: TopBarLink[];
  phone?: string | null;
  phoneHref?: string | null;
  schedule?: string | null;
  className?: string;
}

const DEFAULT_LINKS: TopBarLink[] = [
  { to: '/stores', label: 'Магазины' },
];

/** Верхняя полоса шапки. Замеры и адаптив — market-docs/13-header.md */
export default function TopBar({
  city = 'Липецк',
  onCityClick,
  links = DEFAULT_LINKS,
  phone = null,
  phoneHref,
  schedule = null,
  className,
}: TopBarProps) {
  return (
    <div
      className={cn(
        'h-9 bg-surface-grey text-14 whitespace-nowrap text-ink max-md:text-12',
        className,
      )}
    >
      <div className={cn(STOREFRONT_CONTAINER, 'flex h-full items-center justify-between gap-2')}>
        <div className="flex min-w-0 items-center gap-6">
          <button
            type="button"
            onClick={onCityClick}
            title={city}
            className="inline-flex min-w-0 items-center gap-1 outline-none transition-colors hover:text-ink-secondary focus-visible:text-ink-secondary"
          >
            <MapPin className="size-4 shrink-0" aria-hidden="true" />
            <span className="min-w-0 truncate">{city}</span>
            <ChevronDown className="size-4 shrink-0" aria-hidden="true" />
          </button>

          {/* Ниже 769 остаются только город и телефон */}
          {links.map(({ to, label, disabled }) =>
            disabled ? (
              <span key={to} aria-disabled="true" className={cn(DISABLED_LINK, 'shrink-0 max-sm:hidden')}>
                {label}
              </span>
            ) : (
              <Link
                key={to}
                to={to}
                className="outline-none transition-colors hover:text-ink-secondary focus-visible:text-ink-secondary shrink-0 max-sm:hidden"
              >
                {label}
              </Link>
            ),
          )}
        </div>

        <div className="flex shrink-0 items-center gap-6 max-md:gap-3">
          {phone && (phoneHref ?? `tel:${phone.replace(/[^\d+]/g, '')}`) && <a
            href={phoneHref ?? `tel:${phone.replace(/[^\d+]/g, '')}`}
            className="inline-flex items-center gap-2 outline-none transition-colors hover:text-ink-secondary focus-visible:text-ink-secondary"
          >
            <Phone className="size-4" aria-hidden="true" />
            {phone}
          </a>}
          <SupportLauncher className="inline-flex items-center gap-2 outline-none transition-colors hover:text-ink-secondary focus-visible:text-ink-secondary"><MessageCircle aria-hidden="true" className="size-5" /><span className="max-md:hidden">Написать менеджеру</span></SupportLauncher>
          {/* Режим работы пропадает раньше остального — уже ниже 1280 */}
          {schedule && <span className="inline-flex items-center gap-2 text-ink-secondary max-xl:hidden">
            <Clock className="size-4" aria-hidden="true" />
            {schedule}
          </span>}
        </div>
      </div>
    </div>
  );
}
