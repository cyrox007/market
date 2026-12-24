import { useState } from 'react';
import { Link } from 'react-router-dom';
import { cn } from '../../../../lib/cn';

export interface CategoryCardItem {
  id: string | number;
  name: string;
  to: string;
  image?: string | null;
  fallbackImage?: string;
}

export default function CategoryCard({
  item,
  className,
}: {
  item: CategoryCardItem;
  className?: string;
}) {
  const [failedImage, setFailedImage] = useState<string | null>(null);
  const image = item.image && item.image !== failedImage ? item.image : item.fallbackImage;
  const isDesignIllustration = image?.startsWith('/home/category-');

  return (
    <Link
      to={item.to}
      className={cn('group flex flex-col gap-2 outline-none', className)}
      aria-label={item.name}
    >
      <div className="aspect-[188/149] overflow-hidden rounded-card bg-surface-grey max-vsm:aspect-auto max-vsm:h-[149px]">
        {image ? (
          <img
            src={image}
            alt=""
            loading="lazy"
            onError={() => {
              if (item.image && image === item.image) setFailedImage(item.image);
            }}
            className={cn(
              'size-full transition-transform duration-slow group-hover:scale-105',
              isDesignIllustration ? 'object-contain p-2' : 'object-cover',
            )}
          />
        ) : null}
      </div>
      <span className="text-14 text-ink group-hover:text-ink-secondary group-focus-visible:text-ink-secondary">
        {item.name}
      </span>
    </Link>
  );
}
