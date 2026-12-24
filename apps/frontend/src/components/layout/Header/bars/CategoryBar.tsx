import { Link } from 'react-router-dom';
import { Badge } from '../../../ui/primitives';
import { cn } from '../../../../lib/cn';
import { DISABLED_LINK } from '../lib/container';
import { STOREFRONT_CONTAINER } from '../../../../lib/layout';

export interface HeaderCategory {
  to: string;
  label: string;
  /** Красная подпись со своим бейджем — как «Распродажа  до −60%» */
  accent?: boolean;
  badge?: string;
  /** Маршрута под раздел ещё нет: рисуем приглушённым и не кликаем */
  disabled?: boolean;
}

interface CategoryBarProps {
  categories?: HeaderCategory[];
  className?: string;
}

const DEFAULT_CATEGORIES: HeaderCategory[] = [
  { to: '/catalog/akciia', label: 'Распродажа', accent: true, badge: 'до −60%' },
  { to: '/catalog/stok', label: 'Сток' },
  { to: '/catalog/divany', label: 'Диваны' },
  { to: '/catalog/krovati', label: 'Кровати' },
  { to: '/catalog/shkafy', label: 'Шкафы' },
  { to: '/catalog/kuxni', label: 'Кухни' },
  { to: '/catalog/stoly-i-stulia', label: 'Столы и стулья' },
  { to: '/catalog/matrasy', label: 'Матрасы' },
  { to: '/catalog/detskaia-mebel', label: 'Детская' },
  { to: '/catalog/prixozaia', label: 'Прихожие' },
  { to: '/catalog/gostinaia', label: 'Гостиные' },
];

/** Нижняя полоса шапки. Замеры и адаптив — market-docs/13-header.md */
export default function CategoryBar({
  categories = DEFAULT_CATEGORIES,
  className,
}: CategoryBarProps) {
  return (
    <div className={cn('h-[35px] bg-surface text-14 max-vsm:hidden', className)}>
      <nav
        aria-label="Категории"
        className={cn(
          STOREFRONT_CONTAINER,
          // gap — чтобы пункты не слипались, overflow-hidden — страховка от горизонтального скролла
          'flex h-full items-center justify-between gap-x-4 overflow-hidden',
          // Корневых категорий в админке ~17 — показываем первые 8 / 7 / 6 (подобрано замером
          // на прод-данных). Прячем стилем, а не срезом массива: срез даёт рассинхрон гидрации.
          // market-docs/39
          '[&>*:nth-child(n+9)]:hidden',
          'max-[1099.98px]:[&>*:nth-child(n+8)]:hidden',
          'max-sm:[&>*:nth-child(n+7)]:hidden',
        )}
      >
        {categories.map(({ to, label, accent, badge, disabled }) => {
          const content = (
            <>
              {label}
              {badge && (
                <Badge
                  variant="soft"
                  size="xs"
                  shape="badge"
                  className={
                    accent
                      ? 'group-hover:bg-brand-green/10 group-hover:text-brand-green group-focus-visible:bg-brand-green/10 group-focus-visible:text-brand-green'
                      : undefined
                  }
                >
                  {badge}
                </Badge>
              )}
            </>
          );

          const shared = 'inline-flex items-center gap-2 whitespace-nowrap';

          return disabled ? (
            // «Распродажа» держит акцент даже без маршрута: это промо-ссылка, а не раздел
            <span
              key={to}
              aria-disabled="true"
              className={cn(shared, accent ? 'cursor-default text-brand-red' : DISABLED_LINK)}
            >
              {content}
            </span>
          ) : (
            <Link
              key={to}
              to={to}
              className={cn(
                shared,
                'outline-none transition-colors',
                // UI Kit: «Распродажа» красная → зелёная, остальные чёрные → серые
                accent
                  ? 'group text-brand-red hover:text-brand-green focus-visible:text-brand-green'
                  : 'text-ink hover:text-ink-secondary focus-visible:text-ink-secondary',
              )}
            >
              {content}
            </Link>
          );
        })}
      </nav>
    </div>
  );
}
