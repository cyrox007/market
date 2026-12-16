import { Button } from '../../../components/ui/primitives';
import { PAGE_CONTAINER } from '../../../lib/layout';

export function ProductPageSkeleton() {
  return (
    <div aria-busy="true" className="mx-auto max-w-[1280px] px-4 py-6">
      <p className="sr-only" role="status">Загрузка товара…</p>
      <div aria-hidden className="motion-safe:animate-pulse">
        <div className="mb-6 h-4 w-56 max-w-full rounded-badge bg-surface-grey" />
        <div className="grid gap-6 md:grid-cols-[minmax(0,1fr)_441.5px]">
          <div className="grid min-w-0 gap-3 md:grid-cols-[minmax(0,146.5fr)_minmax(0,616fr)]">
            <div className="hidden space-y-3 md:block">
              {[1, 2, 3].map((image) => (
                <div key={image} className="aspect-square rounded-btn bg-surface-grey" />
              ))}
            </div>
            <div className="aspect-square rounded-btn bg-surface-grey" />
          </div>
          <div className="space-y-5 rounded-card border border-surface-border p-6 max-vsm:p-4">
            <div className="h-7 w-4/5 rounded-badge bg-surface-grey" />
            <div className="h-4 w-2/5 rounded-badge bg-surface-grey" />
            <div className="h-8 w-28 rounded-badge bg-surface-grey" />
            <div className="h-[52px] rounded-btn bg-surface-grey" />
          </div>
        </div>
      </div>
    </div>
  );
}

export function ProductNotFound() {
  return (
    <div className={`${PAGE_CONTAINER} py-12 max-vsm:py-8 text-ink`}>
      <div className="rounded-card bg-surface-grey p-10 max-md:p-6 max-vsm:p-5">
        <h1 className="font-display text-32 max-vsm:text-24 font-bold mb-3">Товар не найден</h1>
        <p className="text-16 text-ink-secondary mb-6">
          Возможно, он снят с продажи или ссылка устарела.
        </p>
        <Button to="/catalog" size="lg" className="max-vsm:w-full">
          Перейти в каталог
        </Button>
      </div>
    </div>
  );
}

/** Сбой связи или ошибка сервера — не «не найден» */
export function ProductLoadError({ onRetry, directoryUnavailable }: { onRetry: () => void; directoryUnavailable?: boolean }) {
  return (
    <div className={`${PAGE_CONTAINER} py-12 max-vsm:py-8 text-ink`}>
      <div className="rounded-card bg-surface-grey p-10 max-md:p-6 max-vsm:p-5" role="alert">
        <h1 className="font-display text-32 max-vsm:text-24 font-bold mb-3">
          {directoryUnavailable ? 'Не удалось уточнить наличие для вашего города' : 'Не удалось загрузить товар'}
        </h1>
        <p className="text-16 text-ink-secondary mb-6">
          {directoryUnavailable ? 'Адресный справочник временно недоступен. Повторите проверку.' : 'Проверьте соединение и попробуйте ещё раз. Если не поможет, зайдите чуть позже.'}
        </p>
        <div className="flex flex-wrap gap-3 max-vsm:flex-col">
          <Button onClick={onRetry} size="lg" className="max-vsm:w-full">
            Попробовать снова
          </Button>
          <Button to="/catalog" variant="outline" size="lg" className="max-vsm:w-full">
            Перейти в каталог
          </Button>
        </div>
      </div>
    </div>
  );
}
