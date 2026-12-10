import type { ReactNode } from 'react';
import CategoryBreadcrumbs from '../catalog/CategoryBreadcrumbs';
import { PAGE_CONTAINER } from '../../lib/layout';

export default function InfoPage({
  title,
  label = title,
  description,
  children,
}: {
  title: string;
  label?: string;
  description?: ReactNode;
  children: ReactNode;
}) {
  return (
    <div className={`${PAGE_CONTAINER} pb-16 pt-6 text-ink max-md:pb-12 max-vsm:pb-10 max-vsm:pt-4`}>
      <CategoryBreadcrumbs name={label} inCatalog={false} />
      <header className="mb-8 mt-6 space-y-3 max-vsm:mb-6 max-vsm:mt-4">
        <h1 className="font-display text-36 font-bold tracking-tight max-vsm:text-24">{title}</h1>
        {description && <p className="max-w-3xl text-16 text-ink-secondary">{description}</p>}
      </header>
      {children}
    </div>
  );
}
