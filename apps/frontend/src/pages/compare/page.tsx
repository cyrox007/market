import { useState, type CSSProperties } from 'react';
import { Link } from 'react-router-dom';
import { useProductCollection } from '../../hooks/useProductCollection';
import { availabilityOf } from '../../lib/availability';
import type { Product } from '../../lib/api';
import { plural } from '../../lib/plural';
import ProductCollection from '../../components/catalog/ProductCollection';
import CompareProduct from './CompareProduct';
import checked from './assets/imgProperty1Checked.svg';
import plus from './assets/imgFiPlus.svg';
import trash from './assets/imgFiTrash2.svg';

const modes = ['Все характеристики', 'Различия', 'Одинаковые'] as const;
type Mode = (typeof modes)[number];
const availability = { in_stock: 'В наличии', backorder: 'Под заказ', out: 'Нет в наличии' };

function characteristics(products: Product[]) {
  const rows = new Map<string, (product: Product) => string>();
  rows.set('Артикул', (p) => p.sku || '—');
  rows.set('Рейтинг', (p) =>
    p.reviews_count
      ? `${Number(p.rating).toLocaleString('ru-RU')} (${p.reviews_count} ${plural(p.reviews_count, ['отзыв', 'отзыва', 'отзывов'])})`
      : 'Нет отзывов',
  );
  rows.set('Производитель', (p) => p.manufacturer || '—');
  for (const p of products) {
    for (const key of Object.keys(p.specifications ?? {})) {
      const label = p.specification_names?.[key] || key.replace(/[-_]/g, ' ');
      rows.set(label, (product) =>
        String(
          product.specifications?.[key] ??
            (label === 'Производитель' ? product.manufacturer : null) ??
            '—',
        ),
      );
    }
  }
  rows.set('Наличие', (p) => availability[availabilityOf(p).status]);
  return Array.from(rows, ([label, read]) => ({ label, values: products.map(read) }));
}

export default function Compare() {
  const {
    compareData,
    compareError,
    compareProductIds,
    toggleCompare,
    clear,
    clearing,
    clearError,
    mutateCompare,
  } = useProductCollection('compare');
  const [mode, setMode] = useState<Mode>('Все характеристики');
  const products = (compareData?.products ?? []).filter((product) => product.slug);

  const rows = characteristics(products).filter(
    ({ values }) => mode === modes[0] || new Set(values).size > 1 === (mode === 'Различия'),
  );
  const filters = (mobile: boolean) => (
    <fieldset className={mobile ? 'flex flex-wrap gap-3' : 'flex flex-col gap-4'}>
      <legend className="sr-only">Показать характеристики</legend>
      {modes.map((value, i) => (
        <label
          key={value}
          className="relative flex cursor-pointer items-center gap-2 text-14 font-medium"
        >
          <input
            type="radio"
            name={mobile ? 'mobile-compare-mode' : 'compare-mode'}
            checked={mode === value}
            onChange={() => setMode(value)}
            className="peer sr-only"
          />
          {mode === value ? (
            <img src={checked} alt="" className="rounded-full peer-focus-visible:ring-2" />
          ) : (
            <span className="size-5 rounded-full border border-surface-border peer-focus-visible:ring-2" />
          )}
          {mobile && i === 0 ? 'Все' : value}
        </label>
      ))}
    </fieldset>
  );
  return (
    <ProductCollection
      kind="compare"
      count={compareProductIds.length}
      empty={!!compareData && !compareError && !compareProductIds.length}
      action={
        !!products.length && (
          <button
            className="text-12 text-ink-secondary vsm:hidden"
            disabled={clearing}
            onClick={clear}
          >
            Очистить список
          </button>
        )
      }
    >
      {clearError && <p role="alert">{clearError}</p>}
      {compareError && (
        <p role="alert">
          Не удалось загрузить сравнение.{' '}
          <button className="underline" onClick={() => void mutateCompare()}>
            Повторить
          </button>
        </p>
      )}
      {!compareData && !compareError && <p role="status">Загружаем товары…</p>}
      {!!products.length && (
        <>
          <div className="mb-6 vsm:hidden">{filters(true)}</div>
          <div
            className="overflow-x-auto pb-2"
            role="region"
            aria-label="Сравнение товаров"
            tabIndex={0}
          >
            <table
              className="w-full table-fixed border-separate border-spacing-0 text-left text-14 [--label:208px] [--column:160px] md:[--column:240px] max-vsm:[--label:120px] max-vsm:text-12"
              style={
                {
                  minWidth: `calc(var(--label) + ${products.length} * var(--column))`,
                } as CSSProperties
              }
            >
              <colgroup>
                <col style={{ width: 'var(--label)' }} />
                {products.map((p) => (
                  <col key={p.id} />
                ))}
              </colgroup>
              <thead>
                <tr>
                  <td className="align-top">
                    <div className="flex flex-col items-start gap-6 px-3 pt-1 max-vsm:hidden">
                      {filters(false)}
                      <div className="flex flex-col gap-4">
                        <Link
                          to="/catalog"
                          className="flex items-center gap-2 hover:text-brand-green"
                        >
                          <img src={plus} alt="" />
                          Добавить товары
                        </Link>
                        <button
                          disabled={clearing}
                          onClick={clear}
                          className="flex items-center gap-2 hover:text-brand-green"
                        >
                          <img src={trash} alt="" />
                          Очистить список
                        </button>
                      </div>
                    </div>
                  </td>
                  <td colSpan={products.length} className="pb-4 align-top">
                    <div className="flex items-stretch">
                      {products.map((p) => (
                        <div key={p.id} className="min-w-0 flex-1 pr-4 md:max-w-[240px]">
                          <CompareProduct product={p} remove={() => void toggleCompare(p.id)} />
                        </div>
                      ))}
                    </div>
                  </td>
                </tr>
                <tr className="sr-only">
                  <th scope="col">Характеристика</th>
                  {products.map((p) => (
                    <th key={p.id} scope="col">
                      {p.name}
                    </th>
                  ))}
                </tr>
              </thead>
              <tbody>
                {rows.map(({ label, values }) => (
                  <tr key={label} className="h-11 odd:bg-surface-grey">
                    <th
                      scope="row"
                      className="rounded-l-btn px-3 py-3 font-normal text-ink-secondary"
                    >
                      {label}
                    </th>
                    {values.map((value, i) => (
                      <td
                        key={products[i].id}
                        className={`break-words py-3 pr-3 last:rounded-r-btn ${label === 'Наличие' && value === 'В наличии' ? 'text-brand-green' : ''}`}
                      >
                        {value}
                      </td>
                    ))}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          {!rows.length && (
            <p className="py-4 text-14 text-ink-secondary">
              {mode === 'Различия' ? 'Различий нет' : 'Одинаковых характеристик нет'}
            </p>
          )}
        </>
      )}
    </ProductCollection>
  );
}
