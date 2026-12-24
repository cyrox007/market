import type { OrderItem } from '../../lib/api';
import { Link } from 'react-router-dom';
import { ImageIcon } from 'lucide-react';

interface OrderItemsListProps {
  items: OrderItem[];
}

export default function OrderItemsList({ items }: OrderItemsListProps) {
  if (!items || items.length === 0) {
    return <p className="text-gray-600">Товары не найдены</p>;
  }

  return (
    <ul className="space-y-3">
      {items.map((item) => {
        const productImage = item.product?.image || item.product?.thumbnail;
        const productName =
          item.display?.name || item.name || item.product?.name || `Товар #${item.product_id}`;
        const productSlug = item.product?.slug;

        return (
          <li
            key={item.id}
            className="grid grid-cols-[auto_minmax(0,1fr)_auto] items-center gap-x-4 rounded-popover bg-surface p-3 max-vsm:grid-cols-[auto_minmax(0,1fr)] max-vsm:gap-x-3"
          >
            {productImage ? (
              <img
                src={productImage}
                alt=""
                className="size-[92px] rounded-swatch object-cover max-vsm:row-span-2 max-vsm:size-[78px]"
              />
            ) : (
              <div className="grid size-[92px] place-items-center rounded-swatch bg-surface-grey max-vsm:row-span-2 max-vsm:size-[78px]">
                <ImageIcon aria-hidden="true" className="size-6 text-ink-secondary" />
              </div>
            )}
            <div className="min-w-0 space-y-1 break-words max-vsm:text-14">
              {productSlug ? (
                <Link to={`/product/${productSlug}`} className="font-medium hover:text-brand-green">
                  {productName}
                </Link>
              ) : (
                <p className="font-medium">{productName}</p>
              )}
              {item.display?.colors?.map(({ element, solution }) => (
                <p
                  key={`${element?.id}:${solution.id}`}
                  className="flex items-center gap-2 text-14 text-ink-secondary max-vsm:text-12"
                >
                  {solution.icon_url ? (
                    <img
                      src={solution.icon_url}
                      alt=""
                      className="size-[18px] shrink-0 rounded-swatch object-cover"
                    />
                  ) : (
                    solution.base_colors?.[0]?.hex && (
                      <span
                        aria-hidden="true"
                        className="size-[18px] shrink-0 rounded-swatch"
                        style={{ backgroundColor: solution.base_colors[0].hex }}
                      />
                    )
                  )}
                  {[element?.name, solution.name].filter(Boolean).join(' ')}
                </p>
              ))}
              {[...(item.display?.materials ?? []), ...(item.display?.configuration ?? [])].map(
                (spec) => (
                  <p
                    key={`${spec.slug}:${spec.value}`}
                    className="text-14 text-ink-secondary max-vsm:text-12"
                  >
                    {spec.name}: {spec.value}
                  </p>
                ),
              )}
              <p className="text-14 text-ink-secondary max-vsm:text-12">
                {item.quantity} шт. × {item.price.toLocaleString('ru-RU')} ₽
              </p>
            </div>
            <p className="text-right font-semibold max-vsm:col-start-2 max-vsm:text-14">
              {item.total.toLocaleString('ru-RU')} ₽
            </p>
          </li>
        );
      })}
    </ul>
  );
}
