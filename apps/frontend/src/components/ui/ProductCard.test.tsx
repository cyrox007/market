import { act, fireEvent, render, screen } from '@testing-library/react';
import { MemoryRouter, StaticRouter } from 'react-router-dom';
import { renderToString } from 'react-dom/server';
import { hydrateRoot } from 'react-dom/client';
import { describe, expect, it, vi } from 'vitest';
import ProductCard from './ProductCard';
import type { Product } from '../../lib/api';


const product = {
  id: 7,
  name: 'Стол',
  slug: 'stol',
  price: 100,
  in_stock: true,
  stock: 10,
  is_variable: false,
  is_variant: false,
  first_available_variant_id: null,
} as unknown as Product;

describe('ProductCard', () => {
  it('shows only a valid average and updates it when reviews change', () => {
    const card = (rating: number, reviews_count: number) => <MemoryRouter>
      <ProductCard product={{ ...product, rating, reviews_count }} />
    </MemoryRouter>;
    const { rerender } = render(card(4.5, 0));
    expect(screen.queryByRole('img', { name: /Средняя оценка/ })).toBeNull();
    rerender(card(4.5, 3));
    expect(screen.getByRole('img', { name: 'Средняя оценка 4,5 из 5' })).toBeVisible();
    rerender(card(3.2, 4));
    expect(screen.getByRole('img', { name: 'Средняя оценка 3,2 из 5' })).toBeVisible();
    rerender(card(0, 4));
    expect(screen.queryByRole('img', { name: /Средняя оценка/ })).toBeNull();
  });
  it('never shows a count or invents a site mean from a selected subset', () => {
    const card = (overrides: Partial<Product>, availabilityUnconfirmed = false) => <MemoryRouter>
      <ProductCard product={{ ...product, rating: 4.5, reviews_count: 0, selected_reviews_count: 3, ...overrides }}
        availabilityUnconfirmed={availabilityUnconfirmed} />
    </MemoryRouter>;
    const { rerender, container } = render(card({}));
    expect(screen.queryByText('3 оценки')).toBeNull();
    expect(screen.queryByRole('img', { name: /Средняя оценка/ })).toBeNull();

    // Selected counts do not produce a label; genuine average still updates.
    rerender(card({ selected_reviews_count: 7 }));
    expect(screen.queryByText('7 оценок')).toBeNull();
    rerender(card({ selected_reviews_count: 3, reviews_count: 2, rating: 2.4 }));
    expect(screen.queryByText('5 оценок')).toBeNull();
    expect(screen.getByRole('img', { name: 'Средняя оценка 2,4 из 5' })).toBeVisible();
    expect(screen.queryByText('5,0')).toBeNull();

    for (const selected_reviews_count of [0, null, undefined, -1, 1.5, NaN]) {
      rerender(card({ selected_reviews_count, reviews_count: 2, rating: 2.4 }));
      expect(container.querySelector('[data-product-review-count]')).toBeNull();
      expect(screen.getByRole('img', { name: 'Средняя оценка 2,4 из 5' })).toBeVisible();
    }
    rerender(card({ reviews_count: undefined }));
    expect(container.querySelector('[data-product-review-count]')).toBeNull();
    rerender(card({ is_variable: true, is_variant: false }));
    expect(container.querySelector('[data-product-review-count]')).toBeNull();
    rerender(card({}, true));
    expect(container.querySelector('[data-product-review-count]')).toBeNull();
  });

  it('shows only the weighted storefront average, never any count', () => {
    const card = (review_summary: Product['review_summary']) => <MemoryRouter>
      <ProductCard product={{ ...product, rating: 2, reviews_count: 1, selected_reviews_count: 2, review_summary }} />
    </MemoryRouter>;
    const { rerender } = render(card({ rating: 3.6, count: 5, source_count: 4, period_start: '2026-01-01', period_end: '2026-12-29' }));
    expect(screen.getByRole('img', { name: 'Средняя оценка 3,6 из 5' })).toBeVisible();
    expect(screen.queryByText('5 оценок')).toBeNull();
    expect(screen.queryByText('3 оценки')).toBeNull();
    rerender(card({ rating: 4, count: 6, source_count: 5, period_start: '2026-01-01', period_end: '2026-12-29' }));
    expect(screen.getByRole('img', { name: 'Средняя оценка 4,0 из 5' })).toBeVisible();
    expect(screen.queryByText('6 оценок')).toBeNull();
    rerender(card(null));
    expect(screen.queryByRole('img', { name: /Средняя оценка/ })).toBeNull();
    expect(screen.queryByText('3 доступные оценки')).toBeNull();
    rerender(card({ rating: null, count: null, published_count: 7, source_count: null, period_start: null, period_end: null }));
    expect(screen.queryByText('7 доступных оценок')).toBeNull();
    expect(screen.queryByRole('img', { name: /Средняя оценка/ })).toBeNull();
  });

  it('renders the same average without any count on SSR and hydration for an exact offer', async () => {
    const offer = { ...product, is_variant: true, reviews_count: 0, rating: 5, selected_reviews_count: 11, review_summary: { rating: 4.7, count: 13, source_count: 13, period_start: '2026-01-01', period_end: '2026-12-29' } };
    const html = renderToString(<StaticRouter location="/catalog"><ProductCard product={offer} /></StaticRouter>);
    const host = document.createElement('div');
    host.innerHTML = html;
    expect(host.querySelector('[data-product-review-count]')).toBeNull();
    const label = host.querySelector('[data-product-rating]');
    expect(label).toHaveTextContent('4,7');
    const recoverable = vi.fn();
    const root = hydrateRoot(host, <MemoryRouter initialEntries={['/catalog']}><ProductCard product={offer} /></MemoryRouter>,
      { onRecoverableError: recoverable });
    try {
      await act(async () => {});
      expect(host.querySelector('[data-product-review-count]')).toBeNull();
      expect(host.querySelector('[data-product-rating]')).toBe(label);
      expect(recoverable).not.toHaveBeenCalled();
    } finally { act(() => root.unmount()); }
  });

  it('shows sibling material palette rather than only the selected SKU color', () => {
    const solution = (id: number) => ({
      id,
      name: `Материал ${id}`,
      slug: String(id),
      icon_url: `/material-${id}.png`,
      base_colors: [],
    });
    render(
      <MemoryRouter>
        <ProductCard
          product={{
            ...product,
            colors: [{ solution: solution(1) }],
            palette: [
              {
                element: null,
                solutions: [solution(1), solution(2), solution(3), solution(4), solution(5)],
              },
            ],
          }}
        />
      </MemoryRouter>,
    );
    expect(screen.getByRole('group', { name: 'Доступных цветов: 5' })).toBeInTheDocument();
    expect(screen.getAllByText('+2').length).toBeGreaterThan(0);
  });
  it('passes every quick click on plus to the page, none is swallowed', () => {
    // Сервер ещё не ответил ни на один клик
    const onIncreaseCart = vi.fn(() => new Promise<void>(() => {}));
    render(
      <MemoryRouter>
        <ProductCard
          product={product}
          cartQuantity={1}
          onAddToCart={vi.fn()}
          onIncreaseCart={onIncreaseCart}
        />
      </MemoryRouter>,
    );

    const plus = screen.getByRole('button', { name: 'Увеличить количество' });
    for (let i = 0; i < 5; i += 1) fireEvent.click(plus);

    expect(onIncreaseCart).toHaveBeenCalledTimes(5);
  });

  const cartButton = (overrides: Partial<Product>) => {
    render(
      <MemoryRouter>
        <ProductCard product={{ ...product, ...overrides }} onAddToCart={vi.fn()} />
      </MemoryRouter>,
    );
    return screen.getByRole('button', { name: 'В корзину' });
  };

  it('«в корзину» доступна, когда остатка нет, но бэк разрешает заказ', () => {
    expect(
      cartButton({ in_stock: false, stock: 0, backorder: false, available_to_order: true }),
    ).toBeEnabled();
  });

  it('«в корзину» недоступна при флаге «под заказ», если бэк заказ не разрешает', () => {
    expect(
      cartButton({ in_stock: false, stock: 0, backorder: true, available_to_order: false }),
    ).toBeDisabled();
  });

  it('does not present provisional stock or permit a quick purchase', () => {
    const add = vi.fn();
    render(<MemoryRouter><ProductCard product={{ ...product, stock_label: '10 шт.' }}
      availabilityUnconfirmed onAddToCart={add} /></MemoryRouter>);
    expect(screen.getByText('Наличие уточняется')).toBeVisible();
    expect(screen.queryByText('10 шт.')).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'В корзину' })).toBeDisabled();
    expect(add).not.toHaveBeenCalled();
  });

  it('комплект без состава — «Цена уточняется» вместо 0 ₽', () => {
    render(
      <MemoryRouter>
        <ProductCard
          product={{ ...product, price: 0, is_sellable_bundle: true, is_bundle_configured: false }}
          onAddToCart={vi.fn()}
        />
      </MemoryRouter>,
    );
    expect(screen.getByText('Цена уточняется')).toBeInTheDocument();
    expect(screen.queryByText(/^0/)).not.toBeInTheDocument();
  });

  it('обычный товар с is_bundle_configured: false — цена как обычно', () => {
    render(
      <MemoryRouter>
        <ProductCard product={{ ...product, is_bundle_configured: false }} onAddToCart={vi.fn()} />
      </MemoryRouter>,
    );
    expect(screen.queryByText('Цена уточняется')).not.toBeInTheDocument();
  });
});

describe('ProductCard: фотографии витрины', () => {
  const withPhotos = { ...product, thumbnail: '/cover.jpg', card_gallery: ['/photo-2.jpg', '/photo-3.jpg'] };
  const photos = (container: HTMLElement) => Array.from(container.querySelectorAll('img')).map((image) => image.getAttribute('src'));

  it('SSR отдает обложку и ссылку сразу, а управление появляется после гидратации без повторной загрузки', async () => {
    const html = renderToString(<StaticRouter location="/catalog">
      <ProductCard product={withPhotos} priority />
    </StaticRouter>);
    const host = document.createElement('div');
    host.innerHTML = html;
    const cover = host.querySelector('img')!;
    expect(cover.getAttribute('src')).toBe('/cover.jpg');
    expect(host.querySelector('a')?.getAttribute('href')).toBe('/product/stol');
    expect(host.querySelector('a [data-card-gallery-gesture]')).toBeNull();
    expect(host.querySelector('[data-card-gallery-indicator]')).toBeNull();
    expect(photos(host)).toEqual(['/cover.jpg']);
    const recoverable = vi.fn();
    const root = hydrateRoot(host, <MemoryRouter initialEntries={['/catalog']}>
      <ProductCard product={withPhotos} priority />
    </MemoryRouter>, { onRecoverableError: recoverable });
    try {
      await act(async () => {});
      expect(host.querySelector('img')).toBe(cover);
      expect(host.querySelector('a [data-card-gallery-gesture]')).not.toBeNull();
      expect(host.querySelector('[data-card-gallery-indicator]')).not.toBeNull();
      expect(photos(host)).toEqual(['/cover.jpg']);
      fireEvent.keyDown(host.querySelector('a')!, { key: 'ArrowRight' });
      expect(photos(host)).toEqual(['/cover.jpg', '/photo-2.jpg']);
      expect(recoverable).not.toHaveBeenCalled();
    } finally { act(() => root.unmount()); }
  });

  it('до первого действия загружает только обложку; клавиатура и сегменты не добавляют остановок Tab', () => {
    const { container } = render(<MemoryRouter><ProductCard product={withPhotos} priority /></MemoryRouter>);
    expect(photos(container)).toEqual(['/cover.jpg']);
    expect(container.querySelector('img')).toHaveAttribute('fetchpriority', 'high');
    const link = screen.getByRole('link');
    expect(link).toHaveAttribute('aria-keyshortcuts', 'ArrowLeft ArrowRight');
    expect(screen.queryAllByRole('button')).toHaveLength(0);
    expect(container.querySelectorAll('a, [tabindex]:not([tabindex="-1"])')).toHaveLength(1);
    expect(container.querySelectorAll('[data-card-gallery-segment]')).toHaveLength(3);
    const indicator = container.querySelector('[data-card-gallery-indicator]')!;
    expect(indicator.parentElement).toHaveClass('pointer-events-none');
    fireEvent.keyDown(link, { key: 'ArrowRight' });
    expect(photos(container)).toEqual(['/cover.jpg', '/photo-2.jpg']);
    expect(screen.getByRole('status', { name: '' })).toHaveTextContent('Фото 1 из 3');
    const extra = container.querySelector('img[src="/photo-2.jpg"]')!;
    expect(extra).not.toHaveAttribute('fetchpriority');
    expect(extra).toHaveClass('invisible');
    fireEvent.load(extra);
    expect(screen.getByRole('status', { name: '' })).toHaveTextContent('Фото 2 из 3');
    expect(extra).not.toHaveClass('invisible');
    expect(indicator.children[1]).toHaveAttribute('aria-current', 'true');
    fireEvent.keyDown(link, { key: 'ArrowLeft' });
    fireEvent.keyDown(link, { key: 'ArrowRight' });
    expect(container.querySelector('img[src="/photo-2.jpg"]')).toBe(extra);
    expect(screen.getByRole('status', { name: '' })).toHaveTextContent('Фото 2 из 3');
  });

  it('оставляет запросы в работе, но показывает только последнее выбранное фото', () => {
    const { container } = render(<MemoryRouter><ProductCard product={withPhotos} /></MemoryRouter>);
    const link = screen.getByRole('link');
    fireEvent.keyDown(link, { key: 'ArrowRight' });
    const older = container.querySelector('img[src="/photo-2.jpg"]')!;
    fireEvent.keyDown(link, { key: 'ArrowRight' });
    const latest = container.querySelector('img[src="/photo-3.jpg"]')!;
    fireEvent.keyDown(link, { key: 'ArrowLeft' });
    expect(container.querySelector('img[src="/photo-2.jpg"]')).toBe(older);
    fireEvent.keyDown(link, { key: 'ArrowRight' });
    expect(container.querySelector('img[src="/photo-3.jpg"]')).toBe(latest);
    fireEvent.load(older);
    expect(screen.getByText('Фото 1 из 3')).toBeInTheDocument();
    expect(older).toHaveClass('invisible');
    fireEvent.load(latest);
    expect(screen.getByText('Фото 3 из 3')).toBeInTheDocument();
    expect(latest).not.toHaveClass('invisible');
  });

  it('двигает два кадра за пальцем, доводит свайп и блокирует переход по ссылке', () => {
    const { container } = render(<MemoryRouter><ProductCard product={withPhotos} /></MemoryRouter>);
    const area = container.querySelector('[data-card-gallery-gesture]')!;
    const cover = container.querySelector<HTMLImageElement>('img[src="/cover.jpg"]')!;
    const touch = (type: string, x: number, y = 100) => fireEvent(area, Object.assign(
      new MouseEvent(type, { bubbles: true, clientX: x, clientY: y }),
      { pointerType: 'touch', pointerId: 1, isPrimary: true },
    ));

    fireEvent.load(cover);
    touch('pointerdown', 180);
    touch('pointermove', 120);
    const next = container.querySelector<HTMLImageElement>('img[src="/photo-2.jpg"]')!;
    fireEvent.load(next);
    expect(cover.style.translate).toBe('calc(0% - 60px) 0');
    expect(next.style.translate).toBe('calc(100% - 60px) 0');
    expect(next).not.toHaveClass('invisible');
    expect(screen.getByText('Фото 1 из 3')).toBeInTheDocument();

    touch('pointerup', 120);
    expect(cover.style.translate).toBe('calc(-100% + 0px) 0');
    expect(next.style.translate).toBe('calc(0% + 0px) 0');
    expect(next).toHaveClass('transition-[translate]');
    expect(screen.getByText('Фото 2 из 3')).toBeInTheDocument();
    expect(fireEvent.click(area, { detail: 1 })).toBe(false);

    touch('pointerdown', 120);
    touch('pointermove', 135);
    touch('pointerup', 135);
    expect(next.style.translate).toBe('calc(0% + 0px) 0');
    expect(cover.style.translate).toBe('calc(-100% + 0px) 0');
    expect(screen.getByText('Фото 2 из 3')).toBeInTheDocument();

    touch('pointerdown', 120);
    touch('pointermove', 125, 160);
    touch('pointerup', 125, 160);
    expect(next.style.translate).toBe('');
    expect(screen.getByText('Фото 2 из 3')).toBeInTheDocument();
  });

  it('при быстром движении курсора запрашивает только зону, в которой он задержался', () => {
    vi.useFakeTimers();
    try {
      const { container } = render(<MemoryRouter><ProductCard product={withPhotos} /></MemoryRouter>);
      const photo = container.querySelector('.storefront-card-photo')!;
      vi.spyOn(photo, 'getBoundingClientRect').mockReturnValue(new DOMRect(0, 0, 300, 300));
      const hitArea = container.querySelector('[data-card-gallery-gesture]')!;
      const hoverAt = (x: number) => fireEvent(hitArea, Object.assign(
        new MouseEvent('pointermove', { bubbles: true, clientX: x, clientY: 100 }),
        { pointerType: 'mouse' },
      ));
      hoverAt(140);
      act(() => vi.advanceTimersByTime(50));
      hoverAt(250);
      act(() => vi.advanceTimersByTime(50));
      expect(photos(container)).toEqual(['/cover.jpg']);
      act(() => vi.advanceTimersByTime(40));
      expect(photos(container)).toEqual(['/cover.jpg', '/photo-3.jpg']);
    } finally { vi.useRealTimers(); }
  });

  it('после ошибки сохраняет обложку и повторяет только новое нажатие клавиши', () => {
    const { container } = render(<MemoryRouter><ProductCard product={withPhotos} /></MemoryRouter>);
    const link = screen.getByRole('link');
    fireEvent.keyDown(link, { key: 'ArrowRight' });
    const failed = container.querySelector('img[src="/photo-2.jpg"]')!;
    fireEvent.error(failed);
    expect(photos(container)).toEqual(['/cover.jpg']);
    fireEvent.keyDown(link, { key: 'ArrowRight', repeat: true });
    expect(photos(container)).toEqual(['/cover.jpg']);
    fireEvent.keyDown(link, { key: 'ArrowRight' });
    const retried = container.querySelector('img[src="/photo-2.jpg"]')!;
    expect(retried).not.toBe(failed);
    expect(retried).toHaveClass('invisible');
    fireEvent.load(retried);
    expect(screen.getByText('Фото 2 из 3')).toBeInTheDocument();
    expect(screen.queryAllByRole('button')).toHaveLength(0);
  });

  it('не повторяет запрос в прежней зоне курсора; разрешает его после нового входа в зону', () => {
    vi.useFakeTimers();
    try {
      const { container } = render(<MemoryRouter><ProductCard product={withPhotos} /></MemoryRouter>);
      const photo = container.querySelector('.storefront-card-photo')!;
      vi.spyOn(photo, 'getBoundingClientRect').mockReturnValue(new DOMRect(0, 0, 300, 300));
      const hitArea = container.querySelector('[data-card-gallery-gesture]')!;
      const hoverAt = (x: number) => fireEvent(hitArea, Object.assign(
        new MouseEvent('pointermove', { bubbles: true, clientX: x, clientY: 100 }),
        { pointerType: 'mouse' },
      ));
      hoverAt(140);
      act(() => vi.advanceTimersByTime(95));
      fireEvent.error(container.querySelector('img[src="/photo-2.jpg"]')!);
      hoverAt(145);
      act(() => vi.advanceTimersByTime(400));
      expect(photos(container)).toEqual(['/cover.jpg']);
      hoverAt(50);
      hoverAt(140);
      act(() => vi.advanceTimersByTime(95));
      expect(photos(container)).toEqual(['/cover.jpg', '/photo-2.jpg']);
    } finally { vi.useRealTimers(); }
  });

  it('ограничивает жесты изображением и сохраняет независимые действия карточки', () => {
    const favorite = vi.fn(), compare = vi.fn(), cart = vi.fn();
    const { container } = render(<MemoryRouter>
      <ProductCard product={withPhotos} onToggleFavorite={favorite} onToggleCompare={compare} onAddToCart={cart} />
    </MemoryRouter>);
    const link = screen.getByRole('link', { name: withPhotos.name });
    const area = container.querySelector('[data-card-gallery-gesture]')!;
    expect(link.contains(area)).toBe(true);
    expect(container.querySelector('.storefront-listing-card')).not.toHaveClass('[touch-action:pan-y_pinch-zoom]');
    expect(area).toHaveClass('[touch-action:pan-y_pinch-zoom]');
    expect(container.querySelector('[data-card-gallery-indicator]')?.parentElement).toHaveClass('pointer-events-none');
    fireEvent.click(screen.getByRole('button', { name: 'Добавить в избранное' }));
    fireEvent.click(screen.getByRole('button', { name: 'Добавить в сравнение' }));
    fireEvent.click(screen.getByRole('button', { name: 'В корзину' }));
    expect(favorite).toHaveBeenCalledWith(withPhotos);
    expect(compare).toHaveBeenCalledWith(withPhotos);
    expect(cart).toHaveBeenCalledWith(withPhotos.id);
  });

  it('меняет галерею при обновлении URL с прежним ID, но не при изменении корзины', () => {
    const view = (p: Product, quantity: number) => (
      <MemoryRouter><ProductCard product={p} cartQuantity={quantity} /></MemoryRouter>
    );
    const { container, rerender } = render(view(withPhotos, 0));
    fireEvent.keyDown(screen.getByRole('link'), { key: 'ArrowRight' });
    fireEvent.load(container.querySelector('img[src="/photo-2.jpg"]')!);
    rerender(view({ ...withPhotos, card_gallery: [...withPhotos.card_gallery] }, 1));
    expect(screen.getByText('Фото 2 из 3')).toBeInTheDocument();
    rerender(view({ ...withPhotos, card_gallery: ['/new.jpg'] }, 1));
    expect(screen.getByText('Фото 1 из 2')).toBeInTheDocument();
    expect(photos(container)).toEqual(['/cover.jpg']);
  });

  it.each([true, false])('явный повтор обложки, приоритет %s: ждёт загрузку и не убирает превью', (priority) => {
    const { container } = render(<MemoryRouter><ProductCard product={withPhotos} priority={priority} /></MemoryRouter>);
    const link = screen.getByRole('link');
    const original = container.querySelector('img[src="/cover.jpg"]')!;
    expect(original).toHaveAttribute('loading', priority ? 'eager' : 'lazy');
    fireEvent.error(original);
    expect(container.querySelector('img[src="/cover.jpg"]')).toBeNull();
    fireEvent.keyDown(link, {key:'ArrowRight'});
    const preview = container.querySelector('img[src="/photo-2.jpg"]')!;
    fireEvent.load(preview);
    expect(container.querySelector('img[src="/cover.jpg"]')).toBeNull();

    fireEvent.keyDown(link, {key:'ArrowLeft'});
    const retried = container.querySelector('img[src="/cover.jpg"]')!;
    expect(retried).not.toBe(original);
    expect(retried).toHaveAttribute('loading','eager');
    if (!priority) expect(retried).not.toHaveAttribute('fetchpriority');
    expect(retried).toHaveClass('invisible');
    expect(preview).not.toHaveClass('invisible');
    fireEvent.error(retried);
    expect(preview).not.toHaveClass('invisible');
    expect(container.querySelector('img[src="/cover.jpg"]')).toBeNull();

    fireEvent.keyDown(link, {key:'ArrowLeft'});
    const recovered = container.querySelector('img[src="/cover.jpg"]')!;
    fireEvent.load(recovered);
    expect(recovered).not.toHaveClass('invisible');
    expect(preview).toHaveClass('invisible');
    expect(screen.getByText('Фото 1 из 3')).toBeInTheDocument();
  });

  it('не заменяет превью на ещё не загруженную исходную обложку', () => {
    const { container } = render(<MemoryRouter><ProductCard product={withPhotos} /></MemoryRouter>);
    const link = screen.getByRole('link');
    const cover = container.querySelector('img[src="/cover.jpg"]')!;
    fireEvent.keyDown(link,{key:'ArrowRight'});
    const preview = container.querySelector('img[src="/photo-2.jpg"]')!;
    fireEvent.load(preview);
    fireEvent.keyDown(link,{key:'ArrowLeft'});
    expect(container.querySelector('img[src="/cover.jpg"]')).toBe(cover);
    expect(cover).toHaveAttribute('loading','eager');
    expect(cover).toHaveClass('invisible');
    expect(preview).not.toHaveClass('invisible');
    fireEvent.load(cover);
    expect(cover).not.toHaveClass('invisible');
    expect(preview).toHaveClass('invisible');
  });

  it('убирает управление для одного фото и показывает заглушку, если обложки нет или она сломана', () => {
    const { container, rerender } = render(<MemoryRouter><ProductCard product={{ ...withPhotos, card_gallery: [] }} /></MemoryRouter>);
    expect(container.querySelector('[data-card-gallery-indicator]')).toBeNull();
    fireEvent.error(container.querySelector('img')!);
    expect(photos(container)).toEqual([]);
    rerender(<MemoryRouter><ProductCard product={{ ...withPhotos, thumbnail: null, image: null }} /></MemoryRouter>);
    expect(photos(container)).toEqual([]);
    expect(container.querySelector('[data-card-gallery-indicator]')).toBeNull();
    expect(container.querySelector('.bg-surface-grey svg')).toBeInTheDocument();
  });
});
