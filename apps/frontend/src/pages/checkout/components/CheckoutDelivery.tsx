import CheckoutSelect from './CheckoutSelect';
import CheckoutDeliveryEstimate from './CheckoutDeliveryEstimate';
import { Radio, RadioGroup } from '../../../components/ui/primitives/Radio';
import CheckoutServices from './CheckoutServices';
import Input from '../../../components/ui/primitives/Input';
import CheckoutAddresses from './CheckoutAddresses';
import type { CheckoutState } from '../hooks/useWarehouseCheckout';
import CheckoutPickupNotice from './CheckoutPickupNotice';
import { MapPin } from 'lucide-react';
import { useState } from 'react';
import LocationModal from '../../../components/LocationModal';

const radioClass =
  '!flex-row-reverse !justify-end !gap-3 !rounded-none !bg-transparent !p-0 !text-14 !font-medium';
export default function CheckoutDelivery({ checkout: c }: { checkout: CheckoutState }) {
  const { services } = c;
  const [isCityModalOpen, setCityModalOpen] = useState(false);
  return (
    <section className="space-y-4" aria-labelledby="checkout-delivery">
      <div className="flex min-h-9 items-center justify-between gap-3">
        <h2 id="checkout-delivery" className="text-20 font-semibold max-vsm:text-16">
          Способ доставки
        </h2>
        {c.mode === 'pickup' ? (
          <span className="rounded-pill bg-brand-green px-3 py-2 text-14 font-medium text-white">
            Бесплатно
          </span>
        ) : (
          c.selected && (
            <span className="rounded-pill bg-brand-green px-3 py-2 text-14 font-medium text-white">
              + {c.selected.delivery_cost.toLocaleString('ru-RU')} ₽
            </span>
          )
        )}
      </div>
      <RadioGroup
        label="Способ получения"
        value={c.mode}
        onChange={(value) => c.setMode(value as 'delivery' | 'pickup')}
        className="!flex-row flex-wrap gap-6"
      >
        <Radio value="delivery" label="Доставка" className={radioClass} />
        <Radio value="pickup" label="Самовывоз" className={radioClass} />
      </RadioGroup>
      <div
        hidden={c.mode !== 'delivery'}
        className={c.mode === 'delivery' ? 'space-y-4' : 'hidden'}
      >
        {c.user ? (
          <CheckoutAddresses checkout={c} />
        ) : (
          <fieldset className="min-w-0 space-y-4 rounded-field border border-surface-border bg-surface p-5 max-vsm:p-4">
            <legend className="sr-only">Адрес доставки</legend>
            <div
              aria-hidden="true"
              className="flex items-center gap-2 text-16 font-semibold text-ink"
            >
              <MapPin className="size-5" />
              Адрес доставки
            </div>
            <CheckoutAddresses checkout={c} />
            <div className="grid grid-cols-2 gap-3">
              {(['apartment', 'entrance', 'intercom'] as const).map((key) => (
                <label key={key} className="flex min-w-0 flex-col gap-2 text-14 text-ink-secondary">
                  <span>
                    {
                      {
                        apartment: 'Квартира / помещение',
                        entrance: 'Подъезд',
                        intercom: 'Домофон',
                      }[key]
                    }
                  </span>
                  <Input
                    shape="rounded"
                    tone="outline"
                    inputSize="field"
                    value={c.details[key]}
                    maxLength={64}
                    onChange={(event) => c.setDetails({ ...c.details, [key]: event.target.value })}
                  />
                </label>
              ))}
              <label className="flex min-w-0 flex-col gap-2 text-14 text-ink-secondary">
                <span>Этаж</span>
                <Input
                  type="number"
                  min={1}
                  max={100}
                  value={c.floor}
                  onChange={(event) => c.setFloor(Number(event.target.value))}
                  shape="rounded"
                  inputSize="field"
                  tone="outline"
                />
              </label>
            </div>
          </fieldset>
        )}
        {c.calculating && (
          <p role="status" className="text-14 text-ink-secondary">
            Рассчитываем доставку…
          </p>
        )}
        {!!c.quote?.options.length && (
          <CheckoutSelect
            label="Вариант доставки"
            value={c.selected ? String(c.selected.warehouse_id) : ''}
            onChange={(value) => {
              c.setWarehouse(Number(value));
              c.setHandling(null);
              c.setAdditional([]);
              c.setAssembly(false);
            }}
            options={c.quote.options.map((option) => ({
              value: String(option.warehouse_id),
              label: `${option.warehouse_name} — ${option.total_fulfillment_cost.toLocaleString('ru-RU')} ₽`,
            }))}
          />
        )}
        {c.selected && <CheckoutDeliveryEstimate option={c.selected} />}
        {services && <CheckoutServices {...c} services={services} />}
      </div>
      <div hidden={c.mode !== 'pickup'} className={c.mode === 'pickup' ? 'space-y-4' : 'hidden'}>
        {c.pickup.length > 0 && <CheckoutSelect
          label="Точка самовывоза"
          value={c.point}
          onChange={c.setPoint}
          placeholder="Выберите точку"
          options={c.pickup.map((point) => ({
            value: `${point.warehouse_id}:${point.store_id || ''}`,
            label: `${point.name} — ${point.address || ''}`,
          }))}
        />}
        {c.pickupLoading && (
          <p role="status" className="text-14 text-ink-secondary">Проверяем точки самовывоза…</p>
        )}
        {!c.pickupLoading && !c.pickup.length && (
          <div className="space-y-2 text-14 text-ink-secondary">
            <p role="status">
              {!c.pickupFrom
                ? 'Укажите город, чтобы увидеть точки самовывоза.'
                : c.pickupFailed
                  ? 'Не удалось загрузить точки самовывоза.'
                  : 'Для этой корзины нет доступных точек самовывоза.'}
            </p>
            {!c.pickupFrom && (
              <button type="button" className="underline" onClick={() => setCityModalOpen(true)}>
                Выбрать город
              </button>
            )}
            {c.pickupFrom && c.items.length > 0 && (
              <button type="button" className="underline" onClick={c.retryPickup}>
                Проверить ещё раз
              </button>
            )}
          </div>
        )}
        {c.pickupPoint && <CheckoutPickupNotice point={c.pickupPoint} />}
        {isCityModalOpen && (
          <LocationModal isOpen onClose={() => setCityModalOpen(false)} />
        )}
      </div>
    </section>
  );
}
