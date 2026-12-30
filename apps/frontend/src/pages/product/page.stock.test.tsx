import { MemoryRouter } from 'react-router-dom';
import { within, act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { SWRConfig, useSWRConfig } from 'swr';
import ProductPage from './page';
import { deferred } from '../../test/deferred';
import { AuthProvider } from '../../contexts/AuthContext';

// Плашка наличия у вариативной карточки: productUtils настоящий, чтобы страница отрисовалась целиком.
const { productsGet, relatedGet, reviewsGet, ozonGet, addToCart } = vi.hoisted(() => ({
  productsGet: vi.fn(),
  relatedGet: vi.fn(async () => ({ data: [] as never[] })),
  reviewsGet: vi.fn(async () => ({ data: [] as never[] })),
  ozonGet: vi.fn(),
  addToCart: vi.fn(async () => ({ was_adjusted: false })),
}));

vi.mock('react-router-dom', async () => {
  const actual = await vi.importActual<any>('react-router-dom');
  return {
    ...actual,
    useParams: () => ({ slug: 'test-product' }),
    useNavigate: () => vi.fn(),
  };
});

vi.mock('../../components/feature/ReviewModal', () => ({ default: () => null }));
vi.mock('../../components/ui/ProductLink', () => ({
  default: ({ children }: any) => <>{children}</>,
}));
vi.mock('../../components/ui/ProductCard', () => ({ default: () => null }));
vi.mock('../../components/product/ProductGallery', () => ({ default: () => null }));
vi.mock('../../components/product/VariantAttributeSelector', () => ({ default: () => null }));

vi.mock('../../hooks/useCart', () => ({
  useCart: () => ({
    cart: { items: [] },
    addToCart,
    updateQuantity: vi.fn(),
    removeFromCart: vi.fn(),
  }),
}));

vi.mock('../../hooks/useCounters', () => ({
  useCounters: () => ({
    refreshWishlistCount: vi.fn(),
    refreshCompareCount: vi.fn(),
  }),
}));

vi.mock('../../hooks/useRegion', () => ({
  useRegion: () => ({
    region: { id: 1 },
    getRegionId: () => 1,
    locality: null,
    locationReady: true,
  }),
}));

vi.mock('../../hooks/useWishlistAndCompare', async (importOriginal) => ({
  ...(await importOriginal<typeof import('../../hooks/useWishlistAndCompare')>()),
  useWishlistAndCompare: () => ({
    wishlistProductIds: [],
    compareProductIds: [],
    mutateWishlist: vi.fn(),
    mutateCompare: vi.fn(),
  }),
}));

vi.mock('../../contexts/SSRContext', () => ({
  useSSR: () => ({}),
}));

vi.mock('../../hooks/usePageSeo', () => ({
  usePageSeo: vi.fn(),
}));

vi.mock('../../lib/api', () => ({
  api: {
    products: {
      get: productsGet,
      related: relatedGet,
      bundle: vi.fn(async () => ({ data: [] })),
    },
    ozonSelectedReviews: ozonGet,
    reviews: {
      list: reviewsGet,
    },
    stockSettings: {
      get: vi.fn(async () => ({
        stock_settings: {
          stock_low_max: 1,
          stock_medium_max: 5,
          stock_high_max: 10,
          show_exact_above: 10,
        },
      })),
    },
    wishlist: {
      toggle: vi.fn(async () => ({ in_wishlist: false })),
    },
    compare: {
      add: vi.fn(),
      remove: vi.fn(),
    },
  },
}));

// Своё хранилище SWR на каждый рендер, иначе тесты переиспользуют
// результат друг друга: ключ запроса у них одинаковый.
function RefreshProduct() {
  const { mutate } = useSWRConfig();
  return <button onClick={() => void mutate(key => typeof key === 'string' &&
    key.startsWith('/api/products/test-product') && key.includes('|pricing:'))}>Обновить данные товара</button>;
}

const renderPage = () =>
  render(
    <SWRConfig value={{ provider: () => new Map(), dedupingInterval: 0 }}>
      <MemoryRouter>
        <AuthProvider authChecked><ProductPage /><RefreshProduct /></AuthProvider>
      </MemoryRouter>
    </SWRConfig>,
  );

const variant = (id: number, sku: string, slug: string, name: string, stock: number) => ({
  id,
  sku,
  price: 43180,
  old_price: null,
  stock,
  in_stock: stock > 0,
  variation_attributes: [
    { attribute_slug: 'variant', value_slug: slug, value_name: name, code: null },
  ],
  images: [],
  specifications: null,
  colors: [],
});

// Объединённая карточка: свой остаток и nearest_stock у карточки нулевые, у варианта остаток есть
const mergedProduct = {
  id: 536,
  name: 'Стенка МАРТА-11',
  slug: 'test-product',
  sku: 'VAR-536',
  price: 43180,
  old_price: null,
  is_variable: true,
  is_variant: false,
  in_stock: true,
  stock: 3,
  nearest_stock: 0,
  nearest_warehouse_name: null,
  stocks: [],
  backorder: false,
  images: [],
  specifications: [],
  variants: [variant(434, '158235', 'venge', 'Венге/Лоредо', 3)],
  variation_attributes: [
    {
      attribute_slug: 'variant',
      attribute_name: 'Вариант',
      type: 'string',
      values: [{ slug: 'venge', name: 'Венге/Лоредо', code: null }],
      is_multiple: false,
    },
  ],
  selected_variation: [
    { attribute_slug: 'variant', value_slug: 'venge', value_name: 'Венге/Лоредо', code: null },
  ],
};

describe('Product page — плашка наличия вариативной карточки', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    relatedGet.mockReset().mockResolvedValue({ data: [] });
    reviewsGet.mockReset().mockResolvedValue({ data: [] });
    ozonGet.mockReset().mockResolvedValue({ data: [], total: 0, text_count: 0, rating_only_count: 0, last_page: 1 });
    // jsdom без matchMedia, а окно «1 клик» по нему выбирает вид (Modal → Sheet)
    window.matchMedia = ((query: string) => ({
      matches: false,
      media: query,
      addEventListener: () => {},
      removeEventListener: () => {},
    })) as unknown as typeof window.matchMedia;
  });

  it('показывает «В наличии» по остатку выбранного варианта, а не по nearest_stock карточки', async () => {
    productsGet.mockResolvedValue({
      product: mergedProduct,
      variant_info: null,
      bundle: { data: [] },
      related: { data: [] },
    });
    renderPage();

    expect(await screen.findByRole('heading', { name: 'Стенка МАРТА-11' })).toBeInTheDocument();
    expect(await screen.findByText('В наличии')).toBeInTheDocument();
    expect(screen.queryByText('Нет в наличии')).toBeNull();
  });
  it('keeps buying available while both secondary HTTP responses are pending', async () => {
    const recommendations = deferred<{ data: never[] }>();
    const reviews = deferred<{ data: never[] }>();
    productsGet.mockResolvedValue({ product: {
      ...mergedProduct,
      reviews_count: 1,
      variants: [...mergedProduct.variants, variant(435, '158236', 'oak', 'Дуб', 2)],
      variation_attributes: [{
        ...mergedProduct.variation_attributes[0],
        values: [...mergedProduct.variation_attributes[0].values, { slug: 'oak', name: 'Дуб', code: null }],
      }],
    } });
    relatedGet.mockReturnValueOnce(recommendations.promise);
    reviewsGet.mockReturnValueOnce(reviews.promise);
    renderPage();

    expect(await screen.findByRole('heading', { name: mergedProduct.name })).toBeVisible();
    expect(screen.getByText('В наличии')).toBeVisible();
    expect(screen.getByRole('region', { name: 'Похожие товары загружаются' })).toBeVisible();
    await waitFor(() => expect(reviewsGet).toHaveBeenCalledTimes(1));
    expect(relatedGet).toHaveBeenCalledExactlyOnceWith(536, { region_id: 1 }, null);
    const choice = screen.getByRole('combobox', { name: 'Вариант:' });
    fireEvent.change(choice, { target: { value: 'oak' } });
    expect(choice).toHaveValue('oak');
    const buy = screen.getAllByRole('button', { name: /в корзину/i })[0];
    expect(buy).toBeEnabled();
    fireEvent.click(buy);
    await waitFor(() => expect(addToCart).toHaveBeenCalledExactlyOnceWith(536, 1, [{ attribute_slug: 'variant', value_slug: 'oak' }]));
    expect(productsGet).toHaveBeenCalledTimes(1);
    expect(screen.getByRole('region', { name: 'Похожие товары загружаются' })).toBeVisible();
    await act(async () => {
      recommendations.resolve({ data: [] });
      reviews.resolve({ data: [] });
    });
    expect(screen.queryByRole('region', { name: 'Похожие товары' })).toBeNull();
  });

  it('показывает число отзывов до открытия вкладки и не смешивает предложения', async () => {
    productsGet.mockResolvedValue({ product: {
      ...mergedProduct,
      rating: 2,
      reviews_count: 1,
      variants: [...mergedProduct.variants.map(v => ({...v, selected_reviews_count: 1})), {...variant(435, '158236', 'oak', 'Дуб', 2), selected_reviews_count: 2}],
      variation_attributes: [{
        ...mergedProduct.variation_attributes[0],
        values: [...mergedProduct.variation_attributes[0].values, { slug: 'oak', name: 'Дуб', code: null }],
      }],
    } });
    reviewsGet.mockResolvedValue({ data: [{ id: 434, name: 'Покупатель', rating: 2, comment: 'Собственный отзыв', created_at: '2026-11-01T05:33:04Z' }] });
    ozonGet.mockImplementation(async (id: number) => ({
      data: [{ id, source_published_at: '2026-12-01T05:33:04Z', comment: `Синтетический отзыв ${id}`, rating: 5 }],
      total: id === 434 ? 1 : 2, text_count: id === 434 ? 1 : 2, rating_only_count: 0, last_page: 1,
    }));
    renderPage();
    await screen.findByRole('heading', { name: mergedProduct.name });
    const tab = await screen.findByRole('tab', { name: 'Отзывы (2)' });
    expect(screen.getByRole('button', { name: /2,0\s*на сайте\s*2 отзыва/ })).toBeVisible();
    expect(ozonGet).not.toHaveBeenCalled();
    fireEvent.click(tab);
    expect(await screen.findByText('Синтетический отзыв 434')).toBeVisible();
    const list = screen.getByRole('region', { name: 'Список отзывов' });
    expect(within(list).getByText('Собственный отзыв')).toBeVisible();
    expect(within(list).getAllByRole('article')).toHaveLength(2);
    expect(screen.getAllByRole('button', { name: 'Написать отзыв' })).toHaveLength(1);
    expect(within(list).queryByRole('heading', { name: 'Отзывы', exact: true })).toBeNull();
    expect(ozonGet).toHaveBeenCalledExactlyOnceWith(434, 1, { region_id: 1 }, 'text');
    expect(screen.getByRole('region', { name: 'Оценка товара' })).toHaveTextContent('2');
    fireEvent.change(screen.getByRole('combobox', { name: 'Вариант:' }), { target: { value: 'oak' } });
    expect(await screen.findByText('Синтетический отзыв 435')).toBeVisible();
    expect(screen.getByRole('tab', { name: 'Отзывы (3)' })).toBeVisible();
    expect(screen.getByRole('button', { name: /2,0\s*на сайте\s*3 отзыва/ })).toBeVisible();
    expect(screen.queryByText('Синтетический отзыв 434')).toBeNull();
    expect(ozonGet).toHaveBeenLastCalledWith(435, 1, { region_id: 1 }, 'text');
    expect(reviewsGet).toHaveBeenCalledTimes(1);
  });

  it('после обновления карточки убирает снятый собственный отзыв и сохраняет внешние оценки', async () => {
    const payload = (native: number) => ({product:{...mergedProduct, reviews_count:native,
      variants:mergedProduct.variants.map(v=>({...v,selected_reviews_count:2}))}});
    productsGet.mockResolvedValueOnce(payload(1)).mockResolvedValueOnce(payload(0));
    reviewsGet.mockResolvedValue({data:[{id:1,name:'Покупатель',rating:3,comment:'Снятый собственный отзыв',created_at:'2026-11-01T05:33:04Z'}]});
    ozonGet.mockResolvedValue({total:2,text_count:0,rating_only_count:2,last_page:1,data:[]});
    renderPage();
    fireEvent.click(await screen.findByRole('tab',{name:'Отзывы (3)'}));
    expect(await screen.findByText('Снятый собственный отзыв')).toBeVisible();
    fireEvent.click(screen.getByRole('button',{name:'Обновить данные товара'}));
    await screen.findByRole('tab',{name:'Отзывы (2)'});
    expect(screen.queryByText('Снятый собственный отзыв')).toBeNull();
    expect(screen.queryByRole('region',{name:'Оценка товара'})).toBeNull();
    expect(screen.getByText('Оценки без текста (2)')).toBeVisible();
    expect(screen.getByRole('button',{name:'2 отзыва'})).toBeVisible();
  });

  it('общий счётчик карточки и вкладки учитывает свежий ответ раскрытого списка оценок', async () => {
    productsGet.mockResolvedValue({product:{...mergedProduct,reviews_count:0,
      variants:mergedProduct.variants.map(v=>({...v,selected_reviews_count:4}))}});
    let changed=false;
    ozonGet.mockImplementation(async (_id,_page,_params,kind)=>{
      if(kind==='rating_only') changed=true;
      return {total:changed?3:4,text_count:1,rating_only_count:changed?2:3,last_page:1,data:[]};
    });
    renderPage();
    fireEvent.click(await screen.findByRole('tab',{name:'Отзывы (4)'}));
    const details=(await screen.findByText('Оценки без текста (3)')).closest('details')!;
    details.open=true;
    fireEvent(details,new Event('toggle'));
    await screen.findByRole('tab',{name:'Отзывы (3)'});
    expect(screen.getByRole('button',{name:'3 отзыва'})).toBeVisible();
    expect(screen.getByText('Оценки без текста (2)')).toBeVisible();
  });

  it('не объявляет отсутствие отзывов при неизвестном счётчике и ошибке списка', async () => {
    productsGet.mockResolvedValue({ product: { ...mergedProduct, reviews_count: 0 } });
    ozonGet.mockRejectedValue(new Error('synthetic unavailable'));
    renderPage();
    await screen.findByRole('heading', { name: mergedProduct.name });
    const tab = screen.getByRole('tab', { name: 'Отзывы' });
    expect(screen.getByRole('button', { name: 'Отзывы', exact: true })).toBeVisible();
    expect(screen.queryByText('Нет отзывов')).toBeNull();
    expect(ozonGet).not.toHaveBeenCalled();
    fireEvent.click(tab);
    await screen.findByText('Не удалось загрузить оценки с маркетплейса.', { exact: false });
    expect(screen.getByRole('tab', { name: 'Отзывы' })).toBeVisible();
    expect(screen.queryByText('Нет отзывов')).toBeNull();
    expect(screen.queryByText('Отзывов пока нет')).toBeNull();
  });

  it('сохраняет подтверждённое число при задержке и сбое следующей страницы', async () => {
    productsGet.mockResolvedValue({ product: { ...mergedProduct, reviews_count: 0,
      variants: mergedProduct.variants.map(v => ({...v, selected_reviews_count: 21})) } });
    const pending = deferred<any>();
    ozonGet.mockImplementation((_id: number, page: number) => page === 1
      ? Promise.resolve({ total: 25, text_count: 25, rating_only_count: 0, last_page: 2, data: [] })
      : pending.promise);
    renderPage();
    await screen.findByRole('tab', {name:'Отзывы (21)'});
    expect(ozonGet).not.toHaveBeenCalled();
    fireEvent.click(screen.getByRole('tab', {name:'Отзывы (21)'}));
    await screen.findByRole('tab', {name:'Отзывы (25)'});
    fireEvent.click(screen.getByRole('button', {name:'Далее'}));
    expect(screen.getByRole('tab', {name:'Отзывы (25)'})).toBeVisible();
    expect(screen.getByRole('button', {name:'25 отзывов'})).toBeVisible();
    await act(async () => { pending.reject(new Error('page unavailable')); });
    await screen.findByText('Не удалось загрузить оценки с маркетплейса.', {exact:false});
    expect(screen.getByRole('tab', {name:'Отзывы (25)'})).toBeVisible();
    expect(screen.getByRole('button', {name:'25 отзывов'})).toBeVisible();
  });

  it('сохраняет подтверждённый агрегат карточки при недоступности нового агрегата, без открытия вкладки', async () => {
    const payload = (total: number | null) => ({ product: {
      ...mergedProduct, name: total === null ? 'Обновлённая карточка' : mergedProduct.name, reviews_count: 0,
      variants: mergedProduct.variants.map(v => ({...v, selected_reviews_count: total})),
    } });
    productsGet.mockResolvedValueOnce(payload(21)).mockResolvedValueOnce(payload(null));
    renderPage();
    expect(await screen.findByRole('tab', {name:'Отзывы (21)'})).toBeVisible();
    fireEvent.click(screen.getByRole('button', {name:'Обновить данные товара'}));
    await screen.findByRole('heading', {name:'Обновлённая карточка'});
    expect(productsGet).toHaveBeenCalledTimes(2);
    expect(screen.getByRole('tab', {name:'Отзывы (21)'})).toBeVisible();
    expect(screen.getByRole('button', {name:'21 отзыв'})).toBeVisible();
    expect(ozonGet).not.toHaveBeenCalled();
  });

  it('свежий ноль карточки важнее старого списка после закрытия и повторного открытия вкладки', async () => {
    const payload = (total: number) => ({ product: {
      ...mergedProduct, reviews_count: 0,
      variants: mergedProduct.variants.map(v => ({...v, selected_reviews_count: total})),
    } });
    productsGet.mockResolvedValueOnce(payload(21)).mockResolvedValueOnce(payload(0));
    const pending = deferred<any>();
    ozonGet.mockResolvedValueOnce({ total: 21, text_count: 0, rating_only_count: 21, last_page: 1, data: [] })
      .mockReturnValue(pending.promise);
    renderPage();
    fireEvent.click(await screen.findByRole('tab', {name:'Отзывы (21)'}));
    await screen.findByText(/21 выбранная оценка с маркетплейса/);
    fireEvent.click(screen.getByRole('tab', {name:'Описание'}));
    fireEvent.click(screen.getByRole('button', {name:'Обновить данные товара'}));
    await screen.findByRole('tab', {name:'Отзывы', exact:true});
    expect(screen.queryByRole('tab', {name:'Отзывы (21)'})).toBeNull();
    fireEvent.click(screen.getByRole('tab', {name:'Отзывы', exact:true}));
    expect(screen.queryByText(/21 выбранная оценка с маркетплейса/)).toBeNull();
    expect(screen.getByRole('tab', {name:'Отзывы', exact:true})).toBeVisible();
    await waitFor(() => expect(ozonGet).toHaveBeenCalledTimes(2));
    await act(async () => pending.resolve({ total: 3, text_count: 0, rating_only_count: 3, last_page: 1, data: [] }));
    // A genuinely newer review response can confirm newly published reviews.
    expect(await screen.findByRole('tab', {name:'Отзывы (3)'})).toBeVisible();
    expect(screen.getByRole('button', {name:'3 отзыва'})).toBeVisible();
  });

  it('поздний ответ списка от старого запроса не заменяет свежий агрегат', async () => {
    const payload = (total: number) => ({ product: {
      ...mergedProduct, reviews_count: 0,
      variants: mergedProduct.variants.map(v => ({...v, selected_reviews_count: total})),
    } });
    const old = deferred<any>();
    const fresh = deferred<any>();
    productsGet.mockResolvedValueOnce(payload(21)).mockResolvedValueOnce(payload(0));
    ozonGet.mockReturnValueOnce(old.promise).mockReturnValue(fresh.promise);
    renderPage();
    fireEvent.click(await screen.findByRole('tab', {name:'Отзывы (21)'}));
    await waitFor(() => expect(ozonGet).toHaveBeenCalledTimes(1));
    fireEvent.click(screen.getByRole('button', {name:'Обновить данные товара'}));
    await screen.findByRole('tab', {name:'Отзывы', exact:true});
    await act(async () => old.resolve({ total: 21, text_count: 0, rating_only_count: 21, last_page: 1, data: [] }));
    expect(screen.queryByRole('tab', {name:'Отзывы (21)'})).toBeNull();
    expect(screen.getByRole('tab', {name:'Отзывы', exact:true})).toBeVisible();
    await waitFor(() => expect(ozonGet).toHaveBeenCalledTimes(2));
    await act(async () => fresh.resolve({ total: 0, text_count: 0, rating_only_count: 0, last_page: 1, data: [] }));
    expect(screen.getByText('Отзывов пока нет')).toBeVisible();
  });

  it('не показывает ложное пустое состояние на карточке с выбранными отзывами Ozon и нулём локальных отзывов', async () => {
    productsGet.mockResolvedValue({ product: { ...mergedProduct, reviews_count: 0 } });
    ozonGet.mockResolvedValue({
      total: 21, text_count: 0, rating_only_count: 21, last_page: 1, data: [],
    });
    renderPage();
    await screen.findByRole('heading', { name: mergedProduct.name });
    fireEvent.click(screen.getByRole('tab', { name: /Отзывы/ }));
    expect(await screen.findByText(/21 выбранная оценка с маркетплейса, из них 0 с текстом/)).toBeVisible();
    expect(screen.getByRole('tab', { name: 'Отзывы (21)' })).toBeVisible();
    expect(screen.queryByText('Отзывов пока нет')).toBeNull();
    expect(screen.getByRole('button', { name: 'Написать отзыв' })).toBeVisible();
    expect(reviewsGet).not.toHaveBeenCalled();
  });

  it.each([500, 504])('retries only recommendations after HTTP %s, leaving the product and reviews intact', async (status) => {
    productsGet.mockResolvedValue({ product: { ...mergedProduct, reviews_count: 1 } });
    relatedGet.mockRejectedValueOnce({ status }).mockResolvedValueOnce({ data: [] });
    reviewsGet.mockRejectedValueOnce({ status });
    renderPage();
    expect(await screen.findByText('Не удалось загрузить похожие товары.')).toBeVisible();
    expect(screen.getByRole('heading', { name: mergedProduct.name })).toBeVisible();
    const region = screen.getByRole('region', { name: 'Похожие товары' });
    fireEvent.click(region.querySelector('button')!);
    await waitFor(() => expect(screen.queryByRole('region', { name: 'Похожие товары' })).toBeNull());
    expect(productsGet).toHaveBeenCalledTimes(1);
    expect(relatedGet).toHaveBeenCalledTimes(2);
    expect(reviewsGet).toHaveBeenCalledTimes(1);
  });

});
