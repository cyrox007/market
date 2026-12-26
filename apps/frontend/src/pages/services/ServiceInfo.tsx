import { useState, type ReactNode } from 'react';
import { ArrowRight, Info, MapPin, type LucideIcon } from 'lucide-react';
import LocationModal from '../../components/LocationModal';
import { SupportLauncher } from '../../components/support/SupportLauncher';
import { Button } from '../../components/ui/primitives';
import { useRegion } from '../../hooks/useRegion';

export const sectionTitle = 'font-display text-24 font-semibold max-vsm:text-20';
export const serviceBody = 'text-16 leading-relaxed text-ink-secondary break-words';
export const serviceCard =
  'min-w-0 rounded-card border border-surface-border bg-surface p-6 max-vsm:p-4';

export function ServiceSection({ title, children }: { title: string; children: ReactNode }) {
  return (
    <section className="space-y-4">
      <h2 className={sectionTitle}>{title}</h2>
      {children}
    </section>
  );
}
export function ServiceGrid({ children }: { children: ReactNode }) {
  return <div className="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-3">{children}</div>;
}
export function ServiceCard({
  icon: Icon,
  title,
  children,
}: {
  icon: LucideIcon;
  title: string;
  children: ReactNode;
}) {
  return (
    <article className={serviceCard}>
      <Icon className="mb-4 size-8 text-brand-green" aria-hidden />
      <h3 className="mb-2 text-18 font-semibold">{title}</h3>
      <div className={serviceBody}>{children}</div>
    </article>
  );
}
export function ServiceNotice({ children }: { children: ReactNode }) {
  return (
    <div className="flex items-start gap-3 rounded-card bg-surface-grey p-5 max-vsm:p-4">
      <Info className="size-6 shrink-0 text-brand-green" aria-hidden />
      <div className={serviceBody}>{children}</div>
    </div>
  );
}
export function ServiceRegion() {
  const { locality, region, locationReady } = useRegion();
  const [open, setOpen] = useState(false);
  return (
    <div className="flex flex-wrap items-center justify-between gap-4 rounded-card border border-surface-border p-4">
      <div className="flex min-w-0 items-center gap-3">
        <MapPin className="size-6 shrink-0 text-brand-green" aria-hidden />
        <div className="min-w-0">
          <p className="text-14 text-ink-secondary">Ваш населённый пункт</p>
          <p className="break-words font-semibold" role="status">
            {!locationReady
              ? 'Определяем выбранный регион…'
              : locality?.label || region?.name || 'Не выбран'}
          </p>
        </div>
      </div>
      <Button size="sm" variant="outline" onClick={() => setOpen(true)} disabled={!locationReady}>
        {locality || region ? 'Изменить' : 'Выбрать город'}
      </Button>
      <LocationModal isOpen={open} onClose={() => setOpen(false)} />
    </div>
  );
}
export function ServiceCheckout({ children }: { children: ReactNode }) {
  return (
    <div className="grid grid-cols-1 items-center gap-4 rounded-card bg-surface-grey p-6 md:grid-cols-[1fr_auto] max-vsm:p-4">
      <div>
        <h2 className={sectionTitle}>Условия для вашего заказа</h2>
        <p className={`${serviceBody} mt-2`}>{children}</p>
      </div>
      <Button to="/checkout" rightIcon={<ArrowRight size={18} aria-hidden />}>
        Перейти к оформлению
      </Button>
    </div>
  );
}
const links = [
  ['Доставка и сборка', '/delivery'],
  ['Самовывоз', '/pickup'],
  ['Оплата', '/payment'],
  ['Магазины', '/stores'],
  ['Возврат товара', '/returns'],
  ['Контакты', '/contacts'],
] as const;
export function ServiceFooter({ path }: { path: string }) {
  return (
    <>
      <aside className="flex flex-wrap items-center justify-between gap-4 rounded-card bg-surface-grey p-6 max-vsm:p-4">
        <div>
          <h2 className={sectionTitle}>Нужна помощь?</h2>
          <p className={serviceBody}>Менеджер поможет уточнить условия именно для вашего заказа.</p>
        </div>
        <SupportLauncher className="inline-flex min-h-11 items-center justify-center rounded-pill bg-brand-yellow px-6 py-3 font-medium outline-none hover:bg-brand-green hover:text-ink-inverse focus-visible:ring-2 focus-visible:ring-brand-green">
          Написать менеджеру
        </SupportLauncher>
      </aside>
      <section className="space-y-3 border-t border-surface-border pt-5">
        <h2 className={sectionTitle}>Полезные разделы</h2>
        <nav aria-label="Полезные разделы" className="flex flex-wrap gap-3">
          {links
            .filter(([, url]) => url !== path)
            .map(([label, url]) => (
              <Button key={url} variant="outline" size="sm" to={url}>
                {label}
              </Button>
            ))}
        </nav>
      </section>
    </>
  );
}
