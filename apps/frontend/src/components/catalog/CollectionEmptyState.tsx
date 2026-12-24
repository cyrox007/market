import type { ReactNode } from 'react';
import { cn } from '../../lib/cn';
import Button from '../ui/primitives/Button';

export default function CollectionEmptyState({
  title,
  description,
  icon,
  page = false,
  narrow = false,
  children,
}: {
  title: string;
  description: string;
  icon: ReactNode;
  page?: boolean;
  narrow?: boolean;
  children?: ReactNode;
}) {
  const Heading = page ? 'h1' : 'h2';

  return (
    <section className="flex flex-col items-center gap-4 rounded-popover bg-surface-grey px-6 py-16 text-center max-vsm:px-4 max-vsm:py-10">
      <span aria-hidden="true" className="grid size-[60px] place-items-center rounded-full bg-surface text-ink-secondary">
        {icon}
      </span>
      <Heading className="text-24 font-bold max-vsm:text-20">{title}</Heading>
      <p className={cn('text-14 text-ink-secondary', narrow ? 'max-w-[470px]' : 'max-w-[520px]')}>
        {description}
      </p>
      <Button to="/catalog" size="lg" shape="rounded" className="min-w-[200px] shadow-card">
        Перейти в каталог
      </Button>
      {children}
    </section>
  );
}
