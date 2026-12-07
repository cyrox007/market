import type { CustomerOrderPresentation } from '../../lib/api';
import truck from './assets/FiTruck.svg';

export default function OrderProgress({
  presentation,
  detail,
}: {
  presentation: CustomerOrderPresentation;
  detail?: string;
}) {
  const { progress, message, status } = presentation;

  return (
    <section
      aria-label="Отслеживание заказа"
      className="rounded-popover bg-surface-grey p-6 max-vsm:p-4"
    >
      <div className="mb-6 flex items-center gap-4 max-vsm:mb-4">
        <span className="grid size-12 shrink-0 place-items-center rounded-full bg-brand-yellow max-vsm:size-10">
          <img src={truck} alt="" />
        </span>
        <div>
          <h2 className="font-semibold">{message || status.label}</h2>
          {detail && <p className="mt-1 text-14 text-ink-secondary">{detail}</p>}
        </div>
      </div>
      <ol className="flex flex-wrap gap-2">
        {progress.map(({ code, label, state, occurred_at }) => (
          <li
            key={code}
            aria-current={state === 'current' ? 'step' : undefined}
            className={`min-w-[48px] flex-1 break-words text-14 max-vsm:text-12 ${state === 'pending' || state === 'skipped' ? 'text-ink-secondary' : ''}`}
          >
            <div
              aria-hidden="true"
              className="mb-3 h-1.5 overflow-hidden rounded-full bg-surface-border"
            >
              <div
                className={`h-full ${
                  {
                    completed: 'w-full bg-brand-yellow',
                    current: 'w-1/2 bg-brand-yellow',
                    pending: 'w-0',
                    skipped: 'w-0',
                    cancelled: 'w-full bg-brand-red',
                  }[state]
                }`}
              />
            </div>
            <div>{label}</div>
            {occurred_at && (
              <time
                dateTime={occurred_at}
                className="mt-1 block text-12 text-ink-secondary max-vsm:text-10"
              >
                {new Date(occurred_at).toLocaleDateString('ru-RU', {
                  day: 'numeric',
                  month: 'long',
                })}
              </time>
            )}
          </li>
        ))}
      </ol>
    </section>
  );
}
