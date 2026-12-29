import { ImageIcon } from 'lucide-react';
import Button from '../../../components/ui/primitives/Button';
import CartLink from '../../../components/cart/CartLink';
import SelectedColors from '../../../components/ui/composites/SelectedColors';
import { cartQuantityLabel } from '../../../components/cart/cartPanelModel';
import { matchesCartQuote, type CheckoutState } from '../hooks/useWarehouseCheckout';

export type CheckoutSummaryState = Pick<
  CheckoutState,
  | 'cart'
  | 'direct'
  | 'prepared'
  | 'items'
  | 'directProduct'
  | 'subtotal'
  | 'total'
  | 'fulfillment'
  | 'mode'
  | 'calculating'
  | 'selected'
  | 'addressId'
  | 'building'
  | 'quote'
  | 'hasUnavailable'
  | 'busy'
  | 'canSubmit'
> & Partial<Pick<CheckoutState, 'needsReview' | 'pickupReview' | 'canConfirmPrice' | 'confirmNewPrice'>>;

export function CheckoutSubmitButton({ checkout: c, belowPayment = false }: {
  checkout: Pick<CheckoutState, 'busy' | 'canSubmit'>;
  belowPayment?: boolean;
}) {
  return (
    <Button
      type="submit"
      shape="rounded"
      size="lg"
      fullWidth
      className="shadow-card max-vsm:!h-11 max-vsm:!text-14"
      aria-label={belowPayment ? 'Оформить заказ в блоке оплаты' : undefined}
      isLoading={c.busy}
      disabled={!c.canSubmit}
    >
      Оформить заказ
    </Button>
  );
}

export default function CheckoutSummary({ checkout: c }: { checkout: CheckoutSummaryState }) {
  const hasAddress = Boolean(c.addressId || c.building);
  const deliveryUnavailable = c.mode === 'delivery' && hasAddress && c.quote?.available === false;
  const directComponents = c.quote?.priced_components ?? c.prepared?.priced_components;
  const cartQuoteRows = !c.direct && c.quote && matchesCartQuote(c.cart, c.quote) ? c.quote.priced_cart_items : undefined;
  const offerRows = c.prepared?.offer_items?.map((row)=>({
    id:row.id,name:row.name,offerSku:row.sku,colors:row.colors,price:row.unit_price,quantity:row.quantity,total:row.total,image:row.image??null,
    variation_attributes:row.variation_attributes??[],bundle_components:row.bundle_components,old_total:null,discount_amount:0,
  }));
  const rows = offerRows ?? (!c.direct
    ? (c.cart?.items ?? []).map(item => {
        const priced = cartQuoteRows?.find(row => row.id === item.id);
        if (!priced) return item;
        return {...item, ...priced, ...(priced.price !== item.price ? {old_total: null, old_price: null, discount_amount: 0} : {})};
      })
    : (directComponents?.map((part) => ({
        id: part.product_id,
        colors: part.colors ?? (c.prepared?.priced_components ? c.prepared.priced_components.find(row => row.product_id === part.product_id)?.colors : c.prepared?.colors),
        name: part.name,
        price: part.unit_price,
        quantity: part.quantity,
        total: part.total,
        price_allocations: part.price_allocations,
        image: c.prepared?.priced_components ? null : c.directProduct?.thumbnail || c.directProduct?.image,
        variation_attributes: [],
        bundle_components: [],
        old_total: null,
        discount_amount: 0,
      })) ??
      c.items.map((item) => ({
        id: item.product_id,
        colors:
          c.prepared?.colors ??
          c.directProduct?.colors?.flatMap((row) =>
            row.solution ? [{ element: row.element ?? null, solution: row.solution }] : [],
          ),
        name: c.directProduct?.name || `Товар № ${item.product_id}`,
        image: c.directProduct?.thumbnail || c.directProduct?.image,
        price: c.prepared?.unit_price ?? c.subtotal / item.quantity,
        quantity: item.quantity,
        total: c.subtotal,
        variation_attributes: [],
        bundle_components: [],
        old_total: null,
        discount_amount: 0,
      }))));
  const discount = !c.direct ? rows.reduce((sum, item) => sum + (item.discount_amount ?? 0), 0) : 0;
  const money = (value: number) => `${value.toLocaleString('ru-RU')} ₽`;
  return (
    <aside
      aria-labelledby="checkout-summary"
      className="flex min-w-0 flex-col gap-4 rounded-card bg-surface-grey p-6 max-vsm:p-4"
    >
      <div className="flex items-center justify-between gap-3">
        <h2 id="checkout-summary" className="text-20 font-semibold max-vsm:text-16">
          Детали заказа
        </h2>
        <span className="whitespace-nowrap text-14 text-ink-secondary">
          {cartQuantityLabel(rows.reduce((sum, item) => sum + item.quantity, 0))}
        </span>
      </div>
      <div className="space-y-3">
        {rows.map((item) => (
          <div
            key={item.id}
            className="flex items-center gap-4 rounded-card bg-surface p-3 max-vsm:items-start max-vsm:gap-3"
          >
            <div className="flex size-[92px] shrink-0 items-center justify-center overflow-hidden rounded bg-surface-grey max-vsm:size-16">
              {item.image ? (
                <img src={item.image} alt="" className="size-full object-cover" />
              ) : (
                <ImageIcon aria-hidden="true" className="size-6 text-ink-secondary" />
              )}
            </div>
            <div className="min-w-0 flex-1 space-y-1.5">
              <p className="break-words text-16 font-medium max-vsm:text-14">{item.name}</p>
              {'offerSku' in item && item.offerSku && (
                <p className="break-all text-12 text-ink-secondary">Артикул: {item.offerSku}</p>
              )}
              <SelectedColors colors={item.colors} />
              {!!item.variation_attributes?.length && (
                <p className="text-14 text-ink-secondary">
                  {item.variation_attributes
                    .map((attribute) => attribute.value_name || attribute.value_slug)
                    .join(' · ')}
                </p>
              )}
              {!!item.bundle_components?.length && (
                <p className="text-12 text-ink-secondary">
                  Комплектация: {item.bundle_components.map((part) => part.name).join(', ')}
                </p>
              )}
              <p className="text-12 text-ink-secondary">
                {'price_allocations' in item && Array.isArray(item.price_allocations) && item.price_allocations.length > 1
                  ? item.price_allocations.map(row => `${row.quantity} шт. × ${money(row.unit_price)}`).join(' + ')
                  : `${item.quantity} шт. × ${money(item.price)}`}
              </p>
              <p className="flex flex-wrap items-baseline gap-2 text-14 font-semibold">
                {money(item.total)}
                {discount > 0 &&
                  item.old_total != null &&
                  item.old_total > item.total &&
                  (item.discount_amount ?? 0) > 0 && (
                    <del className="text-12 font-normal text-ink-secondary">
                      {money(item.old_total)}
                    </del>
                  )}
              </p>
            </div>
          </div>
        ))}
      </div>
      <div className="mt-12 space-y-4 max-md:mt-4">
        <div className="flex items-baseline gap-2 text-14">
          <span className="text-ink-secondary">Стоимость товаров</span>
          <span
            aria-hidden="true"
            className="flex-1 border-b border-dashed border-surface-border"
          />
          <span>{money(Math.round((c.subtotal + discount) * 100) / 100)}</span>
        </div>
        {discount > 0 && (
          <div className="flex justify-between gap-3 text-14 text-brand-red">
            <span>Скидка</span>
            <span>−{money(discount)}</span>
          </div>
        )}
        <div className="flex items-baseline gap-2 text-14">
          <span className="text-ink-secondary">
            {c.mode === 'pickup' ? 'Самовывоз' : 'Доставка и услуги'}
          </span>
          <span
            aria-hidden="true"
            className="flex-1 border-b border-dashed border-surface-border"
          />
          <span>
            {c.calculating
              ? 'Расчёт…'
              : c.fulfillment == null
                ? deliveryUnavailable ? 'Недоступна' : 'Не рассчитана'
                : money(c.fulfillment)}
          </span>
        </div>
        <div className="flex justify-between gap-3 text-24 font-semibold max-vsm:text-20">
          <span>Итого</span>
          <output aria-label="Итоговая стоимость">{money(c.total)}</output>
        </div>
        {c.mode === 'delivery' && !c.selected && (
          <p className="text-12 text-ink-secondary">
            {!hasAddress
              ? 'Выберите адрес для расчёта полной стоимости.'
              : c.calculating
                ? 'Рассчитываем доставку по выбранному адресу…'
                : deliveryUnavailable
                  ? 'Для выбранного адреса и товаров нет доступной доставки.'
                  : 'Не удалось рассчитать доставку по выбранному адресу. Обновите страницу или попробуйте позже.'}
          </p>
        )}
        {c.hasUnavailable && (
          <p role="alert" className="text-14 text-brand-red">
            Удалите недоступные товары. <CartLink className="underline">Открыть корзину</CartLink>
          </p>
        )}
        {c.needsReview && (
          <Button type="button" shape="rounded" size="lg" fullWidth disabled={!c.canConfirmPrice} onClick={c.confirmNewPrice}>
            {c.pickupReview ? 'Подтвердить новые условия самовывоза' : 'Подтвердить новую стоимость'}
          </Button>
        )}
        <CheckoutSubmitButton checkout={c} />
      </div>
    </aside>
  );
}
