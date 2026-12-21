import type { ReactNode } from 'react';
import { Link } from 'react-router-dom';
import { ArrowLeftRight, Heart } from 'lucide-react';
import chevron from '../../pages/compare/assets/imgFiChevronRight.svg';
import { plural } from '../../lib/plural';
import { STOREFRONT_CONTAINER } from '../../lib/layout';
import { buildTitle } from '../../constants/seo';
import { usePageSeo } from '../../hooks/usePageSeo';
import CollectionEmptyState from './CollectionEmptyState';

const collections = {
  favorites: {
    title: 'Избранное',
    empty: 'В избранном пока пусто',
    description:
      'Добавляйте товары в избранное, чтобы сохранить понравившиеся и вернуться к ним позже.',
    icon: Heart,
  },
  compare: {
    title: 'Сравнение',
    empty: 'Сравнивать пока нечего',
    description:
      'Добавьте товары в сравнение и здесь появится таблица с их размерами, механизмом и другими характеристиками.',
    icon: ArrowLeftRight,
  },
};

export default function ProductCollection({
  kind,
  empty,
  count,
  action,
  children,
}: {
  kind: keyof typeof collections;
  empty: boolean;
  count?: number;
  action?: ReactNode;
  children: ReactNode;
}) {
  const { title, description, empty: heading, icon: Icon } = collections[kind];
  usePageSeo({
    title: buildTitle(title),
    open_graph_title: buildTitle(title),
    description,
    image: '/logo.png',
    locale: 'ru_RU',
    robots: 'noindex, follow',
  });
  return (
    <div className={`${STOREFRONT_CONTAINER} pb-16 pt-6 text-ink max-vsm:pb-10`}>
      <nav aria-label="Хлебные крошки" className="mb-6 flex items-center gap-2 text-14">
        <Link to="/" className="hover:text-brand-green">
          Главная
        </Link>
        <img src={chevron} alt="" />
        <span aria-current="page" className="text-ink/50">
          {title}
        </span>
      </nav>
      <div className="mb-6 flex flex-wrap items-baseline gap-x-3 gap-y-2 max-vsm:mb-3">
        <h1 className="font-display text-36 font-bold tracking-[-0.02em] max-vsm:text-24">
          {title}
        </h1>
        {!!count && (
          <span className="text-16 text-ink-secondary max-md:text-14">
            {count} {plural(count, ['товар', 'товара', 'товаров'])}
          </span>
        )}
        {action && <div className="ml-auto">{action}</div>}
      </div>
      {empty ? (
        <CollectionEmptyState
          narrow={kind === 'favorites'}
          title={heading}
          description={description}
          icon={<Icon className="size-8" strokeWidth={1.6} />}
        />
      ) : (
        children
      )}
    </div>
  );
}
