import CategoryCarousel from './CategoryCarousel';
import type { CategoryCardItem } from './CategoryCard';
import { useCategoryTree } from '../../../../hooks/useCategoryTree';
import { DEMO_CATEGORY_IMAGES, DEMO_EXTRA_CATEGORIES } from '../PromoBoard/lib/demo-promo';

const categoryFallbackImages: Record<string, string> = {
  akciia: '/home/hero-1.jpg',
  stok: '/home/promo-showroom.jpg',
  gostinaia: '/home/category-living-room.webp',
  kuxni: '/home/category-kitchen.webp',
  'garderobnye-sistemy': '/home/cat-hranenie.jpg',
  'stellazi-i-polki': '/home/cat-hranenie.jpg',
  'miagkaia-mebel': '/home/category-sofa.webp',
  prixozaia: '/home/category-hallway.webp',
  spalni: '/home/category-bedroom.webp',
  'detskaia-mebel': '/home/category-kids.webp',
  'komody-i-tumby': '/home/cat-prihozhie.jpg',
  'stoly-i-stulia': '/home/cat-stoly.jpg',
  'tovary-dlia-doma': '/home/cat-hranenie.jpg',
  'ofisnaia-mebel': '/home/cat-stoly.jpg',
  zerkala: '/home/category-hallway.webp',
  ...DEMO_CATEGORY_IMAGES,
};

const toItem = (c: {
  id: string | number;
  name: string;
  slug: string;
  image?: string | null;
}): CategoryCardItem => ({
  id: c.id,
  name: c.name,
  to: `/catalog/${c.slug}`,
  image: c.image,
  fallbackImage: categoryFallbackImages[c.slug] ?? '/home/promo-showroom.jpg',
});

export default function CategoryCarouselConnected() {
  const { categories } = useCategoryTree();

  const items: CategoryCardItem[] = categories.map((category) =>
    toItem({
      id: category.id,
      name: category.name,
      slug: category.slug,
      image: category.image_thumb || category.image_hd || category.image,
    }),
  );

  const fallbackItems = DEMO_EXTRA_CATEGORIES.map(toItem).filter(
    (fallback) => !items.some((item) => item.to === fallback.to),
  );
  const withDemo = items.length >= 9 ? items : [...items, ...fallbackItems];

  return <CategoryCarousel items={withDemo} />;
}
