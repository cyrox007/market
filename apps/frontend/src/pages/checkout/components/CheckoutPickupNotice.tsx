import type { PickupOption } from '../../../lib/api';
import pickupNoticeIcon from '../../../assets/icons/checkout-pickup-notice.svg';
import { formatReady } from '../../product/lib/delivery';

export default function CheckoutPickupNotice({
  point,
}: {
  point: Pick<PickupOption, 'ready' | 'address' | 'requires_source_confirmation'>;
}) {
  const intervals = point.ready?.requires_confirmation ? null : point.ready?.pickup_intervals;
  const schedule = point.ready?.pickup_schedule_kind;
  return (
    <div
      role="status"
      aria-label="Готовность самовывоза"
      className="flex items-start gap-3 overflow-hidden rounded-btn bg-brand-yellow/10 px-4 py-3.5 text-14 font-medium text-ink"
    >
      <img
        src={pickupNoticeIcon}
        alt=""
        aria-hidden="true"
        width={24}
        height={24}
        className="shrink-0"
      />
      <p className="min-w-0 break-words">
        {point.ready?.requires_confirmation
          ? `Самовывоз после подтверждения готовности: ${formatReady(point.ready)}`
          : `Обратите внимание, товар можно забрать${point.ready ? ` — ${formatReady(point.ready)}` : ' после подтверждения готовности'}`}
        {point.address ? ` по адресу ${point.address}` : ''}.
        {point.requires_source_confirmation && ' Товар поступит с другого склада. Срок подтвердит менеджер; оплата при получении.'}
        {intervals?.length ? (
          <>
            {schedule === 'shortened' && ' Сокращённый рабочий день.'}
            {schedule === 'special' && ' Особый график работы.'}
            {` Часы выдачи: ${intervals.map(({ opens, closes }) => `${opens}–${closes}`).join(', ')} (местное время).`}
          </>
        ) : ' Часы выдачи уточняются.'}
      </p>
    </div>
  );
}
