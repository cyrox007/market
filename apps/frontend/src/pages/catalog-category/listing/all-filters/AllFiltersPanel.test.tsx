import { act, fireEvent, render, screen, within } from '@testing-library/react';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import type { FiltersMeta } from '../../../../lib/api';
import { parseCatalogQuery, toApiParams, toCatalogSearch, type CatalogQuery } from '../../../../lib/catalog-query';
import AllFiltersPanel from './AllFiltersPanel';
import { toProductListSearch } from '../../../../lib/product-list-search';

let compact = false;

beforeAll(() => {
  window.matchMedia = ((query: string) => ({
    matches: compact && query.includes('979.98'),
    media: query,
    addEventListener: () => {},
    removeEventListener: () => {},
  })) as unknown as typeof window.matchMedia;
});

beforeEach(() => {
  compact = false;
  vi.useFakeTimers();
});
afterEach(() => vi.useRealTimers());

const meta: FiltersMeta = {
  price: { min: 890, max: 180350 },
  colors: [{ slug: 'grey', name: 'Серый', count: 3 }],
  color_elements: [{
    id: 2, slug: 'fasad', name: 'Фасад', filter_name: 'Цвет фасада',
    values: [{ id: 3, slug: 'white', name: 'Белый', hex: '#FFFFFF', count: 42 }],
  }],
  sizes: [],
  attributes: [
    {
      id: 1,
      name: 'Механизм трансформации',
      slug: 'mechanism',
      values: [
        { id: 2, name: 'Еврокнижка', slug: 'evro', count: 5 },
        { id: 3, name: 'Аккордеон', slug: 'akk', count: 0 },
      ],
    },
    { id: 5, name: 'Название', slug: 'nazvanie', filter_by_search: true, values: [] },
    // Производитель в API — характеристика (market-docs/44, ответ 3)
    {
      id: 9,
      name: 'Производитель',
      slug: 'proizvoditel',
      values: [
        { id: 1, name: 'Мебельный Рай', slug: 'rai' },
        { id: 2, name: 'АСМ', slug: 'asm' },
      ],
    },
  ],
  has_sale: true,
};

function renderPanel(search = '', options: { count?: number } = {}) {
  const onQueryChange = vi.fn<(next: CatalogQuery) => void>();
  const onClose = vi.fn();
  const countProducts = vi.fn((_query: CatalogQuery) => Promise.resolve(options.count ?? 42));
  render(
    <AllFiltersPanel
      open
      compact={compact}
      query={parseCatalogQuery(search)}
      onQueryChange={onQueryChange}
      onClose={onClose}
      meta={meta}
      total={226}
      countProducts={countProducts}
      subcategories={[{ slug: 'uglovye', name: 'Диваны угловые' }]}
    />,
  );
  return { onQueryChange, onClose, countProducts, dialog: screen.getByRole('dialog') };
}

describe('панель «Все фильтры»', () => {
  it('выбирает цвет фасада и передаёт одинаковый фильтр в счётчик, адрес и выдачу', async () => {
    compact = true;
    const { dialog, countProducts, onQueryChange } = renderPanel('?colors=grey&page=2');
    const panel = within(dialog);
    fireEvent.click(panel.getByRole('button', { name: 'Цвет фасада' }));
    fireEvent.click(panel.getByRole('checkbox', { name: 'Белый' }));
    expect(onQueryChange).not.toHaveBeenCalled();

    await act(() => vi.advanceTimersByTimeAsync(400));
    const draft = countProducts.mock.calls[0]?.[0];
    const scope = { scope: 'category', slug: 'shkafy', regionId: 7 } as const;
    const request = new URLSearchParams(toProductListSearch(toApiParams(draft, scope)));
    expect(request.getAll('element_colors[fasad][]')).toEqual(['white']);
    expect(request.get('colors')).toBe('grey');
    expect(request.get('region_id')).toBe('7');

    fireEvent.click(panel.getByRole('button', { name: 'Показать 42 товара' }));
    const applied = onQueryChange.mock.calls[0][0];
    expect(applied.page).toBe(1);
    expect(toCatalogSearch(applied)).toBe('colors=grey&element_colors%5Bfasad%5D%5B%5D=white');
    expect(toApiParams(parseCatalogQuery(toCatalogSearch(applied)), scope)).toEqual(toApiParams(draft, scope));
  });
  it('разделы по макету; механизм — свёрнут', () => {
    const { dialog } = renderPanel();
    const headings = within(dialog)
      .getAllByRole('button', { expanded: true })
      .map((b) => b.textContent);
    expect(headings).toEqual(['Цена, ₽', 'Производители', 'Категория', 'Акция']);
    // Характеристика proizvoditel — это «Производители», вторым разделом не дублируется
    expect(within(dialog).queryByRole('button', { name: 'Производитель' })).not.toBeInTheDocument();
    expect(within(dialog).getByRole('button', { name: 'Механизм трансформации' })).toHaveAttribute(
      'aria-expanded',
      'false',
    );
  });

  it('выбор копится; «Показать N» применяет и закрывает', async () => {
    const { dialog, onQueryChange, onClose } = renderPanel('?sort=cheap');
    expect(within(dialog).getByRole('button', { name: 'Показать 226 товаров' })).toBeEnabled();

    fireEvent.click(within(dialog).getByRole('checkbox', { name: 'АСМ' }));
    fireEvent.click(within(dialog).getByRole('checkbox', { name: 'Диваны угловые' }));
    fireEvent.click(within(dialog).getByRole('checkbox', { name: 'По акции' }));
    expect(onQueryChange).not.toHaveBeenCalled();

    await act(() => vi.advanceTimersByTimeAsync(400));
    fireEvent.click(within(dialog).getByRole('button', { name: 'Показать 42 товара' }));

    expect(onQueryChange).toHaveBeenCalledWith(
      parseCatalogQuery('?sort=cheap&manufacturers=asm&category=uglovye&on_sale=1'),
    );
    expect(onClose).toHaveBeenCalled();
  });

  it('атрибуты: значение без товаров выключено', () => {
    const { dialog } = renderPanel();
    fireEvent.click(within(dialog).getByRole('button', { name: 'Механизм трансформации' }));
    expect(within(dialog).getByRole('checkbox', { name: 'Еврокнижка' })).toBeEnabled();
    expect(within(dialog).getByRole('checkbox', { name: 'Аккордеон' })).toBeDisabled();
  });

  it('атрибут со строкой поиска: введённый текст копится и применяется', async () => {
    const { dialog, onQueryChange } = renderPanel();
    fireEvent.click(within(dialog).getByRole('button', { name: 'Название' }));
    fireEvent.change(within(dialog).getByRole('searchbox', { name: 'Название' }), {
      target: { value: 'Лагуна' },
    });
    await act(() => vi.advanceTimersByTimeAsync(400));
    fireEvent.click(within(dialog).getByRole('button', { name: 'Показать 42 товара' }));

    expect(onQueryChange).toHaveBeenCalledWith(parseCatalogQuery('?attrq_nazvanie=Лагуна'));
  });

  it('«Сбросить все фильтры» очищает черновик, не применяет', () => {
    const { dialog, onQueryChange } = renderPanel('?manufacturers=rai&on_sale=1');
    expect(within(dialog).getByRole('checkbox', { name: 'Мебельный Рай' })).toBeChecked();
    fireEvent.click(within(dialog).getByRole('button', { name: 'Сбросить все фильтры' }));

    expect(within(dialog).getByRole('checkbox', { name: 'Мебельный Рай' })).not.toBeChecked();
    expect(within(dialog).getByRole('checkbox', { name: 'По акции' })).not.toBeChecked();
    expect(onQueryChange).not.toHaveBeenCalled();
  });

  it('закрытие крестиком — без применения', () => {
    const { dialog, onQueryChange, onClose } = renderPanel();
    fireEvent.click(within(dialog).getByRole('checkbox', { name: 'АСМ' }));
    fireEvent.click(within(dialog).getByRole('button', { name: 'Закрыть' }));
    expect(onClose).toHaveBeenCalled();
    expect(onQueryChange).not.toHaveBeenCalled();
  });

  it('ниже 980 — шторка «Фильтры» снизу, «Сбросить» в заголовке', () => {
    compact = true;
    const { dialog } = renderPanel('?on_sale=1');
    expect(within(dialog).getByRole('heading', { name: 'Фильтры' })).toBeInTheDocument();
    expect(screen.queryByTestId('sheet-grip')).toBeInTheDocument();
    expect(within(dialog).queryByRole('button', { name: 'Закрыть' })).not.toBeInTheDocument();
    fireEvent.click(within(dialog).getByRole('button', { name: 'Сбросить' }));
    expect(within(dialog).getByRole('checkbox', { name: 'По акции' })).not.toBeChecked();
  });
});
