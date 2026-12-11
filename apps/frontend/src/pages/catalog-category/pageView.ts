import type { Category } from '../../lib/api';

export type CatalogPageView = 'notFound' | 'loading' | 'listing';

export function pageView({
  slug,
  category,
  notFound,
}: {
  slug: string | undefined;
  category: Category | null;
  notFound: boolean;
}): CatalogPageView {
  if (notFound) return 'notFound';
  if (!category || category.slug !== slug) return 'loading';
  return 'listing';
}
