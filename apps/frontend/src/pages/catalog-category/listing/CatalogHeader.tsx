import type { Category } from '../../../lib/api';
import CategoryBreadcrumbs from '../../../components/catalog/CategoryBreadcrumbs';
import ProductCount from '../../../components/catalog/ProductCount';

interface CatalogHeaderProps {
  category: Category | null;
  title: string;
  /** null — ещё не загружено */
  total: number | null;
  /** false — комната: «Главная › Гостиная», без «Каталога» */
  inCatalog?: boolean;
  showMobileTitle?: boolean;
}

/** Родители из category.parent: API отдаёт цепочку вложенными объектами */
function parentTrail(category: Category | null) {
  const trail: { name: string; to: string }[] = [];
  for (let p = category?.parent; p; p = p.parent) {
    trail.unshift({ name: p.name, to: p.full_path || `/catalog/${p.slug}` });
  }
  return trail;
}

export default function CatalogHeader({
  category,
  title,
  total,
  inCatalog = true,
  showMobileTitle = false,
}: CatalogHeaderProps) {
  return (
    <header>
      <CategoryBreadcrumbs name={title} trail={parentTrail(category)} inCatalog={inCatalog} />
      {/* Ниже 980 заголовка на макетах нет — остаётся для поисковиков и экранного диктора */}
      <div className={`mt-7 flex flex-wrap items-baseline gap-x-3 gap-y-2 ${showMobileTitle ? "max-md:mt-4" : "max-md:mt-0"}`}>
        <h1 className={`text-24 font-bold text-ink ${showMobileTitle ? "" : "max-md:sr-only"}`}>
          {title}
        </h1>
        {/* Ниже 980 число стоит под плашками — ProductCount в CatalogListing */}
        <ProductCount total={total} className={`text-14 font-medium ${showMobileTitle ? "" : "max-md:hidden"}`} />
      </div>
    </header>
  );
}
