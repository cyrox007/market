import type { ReactNode } from 'react';
import type { LucideIcon } from 'lucide-react';
import { ArrowRight } from 'lucide-react';
import { Link } from 'react-router-dom';
import { Button } from '../ui/primitives';
import { SupportLauncher } from '../support/SupportLauncher';

export const INFO_CARD =
  'min-w-0 rounded-card border border-surface-border bg-surface p-6 max-vsm:p-4';
export const INFO_TITLE = 'font-display text-24 font-semibold max-vsm:text-20';
export const INFO_BODY = 'break-words text-16 leading-relaxed text-ink-secondary';

export function InfoSection({ title, children }: { title: string; children: ReactNode }) {
  return (
    <section className="space-y-4">
      <h2 className={INFO_TITLE}>{title}</h2>
      {children}
    </section>
  );
}

export function InfoCard({
  icon: Icon,
  title,
  children,
  to,
}: {
  icon: LucideIcon;
  title: string;
  children: ReactNode;
  to?: string;
}) {
  return (
    <article className={INFO_CARD}>
      <Icon className="mb-4 size-8 text-brand-green" aria-hidden />
      <h3 className="mb-2 text-18 font-semibold">{title}</h3>
      <div className={INFO_BODY}>{children}</div>
      {to && (
        <Link
          className="mt-4 inline-flex items-center gap-2 font-medium text-brand-green hover:underline focus-visible:underline"
          to={to}
        >
          Подробнее <span className="sr-only">: {title}</span>
          <ArrowRight size={16} aria-hidden />
        </Link>
      )}
    </article>
  );
}

export function InfoGrid({ children }: { children: ReactNode }) {
  return <div className="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-3">{children}</div>;
}

export function InfoRelated({ links }: { links: { label: string; to: string }[] }) {
  return (
    <section className="space-y-3 border-t border-surface-border pt-5">
      <h2 className={INFO_TITLE}>Полезные разделы</h2>
      <nav aria-label="Полезные разделы" className="flex flex-wrap gap-3">
        {links.map(({ label, to }) => (
          <Button key={to} to={to} variant="outline" size="sm">
            {label}
          </Button>
        ))}
      </nav>
    </section>
  );
}

export function InfoHelp() {
  return (
    <aside className="flex flex-wrap items-center justify-between gap-5 rounded-card bg-surface-grey p-6 max-vsm:p-4">
      <div>
        <h2 className={INFO_TITLE}>Нужна помощь?</h2>
        <p className={INFO_BODY}>Менеджер поможет уточнить информацию.</p>
      </div>
      <SupportLauncher className="inline-flex min-h-11 items-center rounded-pill bg-brand-yellow px-6 py-3 font-medium hover:bg-brand-green hover:text-ink-inverse focus-visible:bg-brand-green focus-visible:text-ink-inverse">
        Написать менеджеру
      </SupportLauncher>
    </aside>
  );
}
