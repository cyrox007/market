import type { Order } from '../../lib/api';
import check from './assets/CheckIcon.svg';

export default function OrderPaymentStatus({ order }: { order: Order }) {
  const payment = order.presentation?.payment;
  const paid = payment ? payment.status === 'paid' : order.payment_status === 'paid';
  const label = payment?.label || (paid ? 'Оплачен' : null);
  const refundLabel = payment?.refund_label;

  if (!label && !order.payment_method_label) return null;

  return (
    <div aria-label="Оплата" role="group" className="space-y-1 text-14">
      {label && (
        <p className={`flex items-center gap-2 ${paid ? 'text-brand-green' : 'text-ink'}`}>
          {paid && <img src={check} alt="" />}
          {label}
        </p>
      )}
      {refundLabel && refundLabel !== label && <p>{refundLabel}</p>}
      {order.payment_method_label && (
        <p className="text-ink-secondary">{order.payment_method_label}</p>
      )}
    </div>
  );
}
