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
    expect(host.querySelector('button[aria-label="Следующее фото"]')).toBeNull();
    expect(photos(host)).toEqual(['/cover.jpg']);
    const recoverable = vi.fn();
    const root = hydrateRoot(host, <MemoryRouter initialEntries={['/catalog']}>
      <ProductCard product={withPhotos} priority />
    </MemoryRouter>, { onRecoverableError: recoverable });
    try {
      await act(async () => {});
      expect(host.querySelector('img')).toBe(cover);
      expect(host.querySelector('a [data-card-gallery-gesture]')).not.toBeNull();
      const next = host.querySelector('button[aria-label="Следующее фото"]')!;
      expect(next).not.toBeNull();
      expect(photos(host)).toEqual(['/cover.jpg']);
      fireEvent.click(next);
      expect(photos(host)).toEqual(['/cover.jpg', '/photo-2.jpg']);
      expect(recoverable).not.toHaveBeenCalled();
    } finally { act(() => root.unmount()); }
  });

  it('до первого действия загружает только обложку; управление не вложено в ссылку', () => {
    const { container } = render(<MemoryRouter><ProductCard product={withPhotos} priority /></MemoryRouter>);
    expect(photos(container)).toEqual(['/cover.jpg']);
    expect(container.querySelector('img')).toHaveAttribute('fetchpriority', 'high');
    const next = screen.getByRole('button', { name: 'Следующее фото' });
    expect(next.closest('a')).toBeNull();
    fireEvent.click(next);
    expect(photos(container)).toEqual(['/cover.jpg', '/photo-2.jpg']);
    expect(screen.getByRole('status', { name: '' })).toHaveTextContent('Фото 1 из 3');
    const extra = container.querySelector('img[src="/photo-2.jpg"]')!;
    expect(extra).not.toHaveAttribute('fetchpriority');
    expect(extra).toHaveClass('invisible');
    fireEvent.load(extra);
    expect(screen.getByRole('status', { name: '' })).toHaveTextContent('Фото 2 из 3');
    expect(extra).not.toHaveClass('invisible');
    fireEvent.click(screen.getByRole('button', { name: 'Предыдущее фото' }));
    fireEvent.click(next);
    expect(container.querySelector('img[src="/photo-2.jpg"]')).toBe(extra);
    expect(screen.getByRole('status', { name: '' })).toHaveTextContent('Фото 2 из 3');
  });

  it('оставляет запросы в работе, но показывает только последнее выбранное фото', () => {
    const { container } = render(<MemoryRouter><ProductCard product={withPhotos} /></MemoryRouter>);
    const next = screen.getByRole('button', { name: 'Следующее фото' });
    const prev = screen.getByRole('button', { name: 'Предыдущее фото' });
    fireEvent.click(next);
    const older = container.querySelector('img[src="/photo-2.jpg"]')!;
    fireEvent.click(next);
    const latest = container.querySelector('img[src="/photo-3.jpg"]')!;
    fireEvent.click(prev);
    expect(container.querySelector('img[src="/photo-2.jpg"]')).toBe(older);
    fireEvent.click(next);
    expect(container.querySelector('img[src="/photo-3.jpg"]')).toBe(latest);
    fireEvent.load(older);
    expect(screen.getByText('Фото 1 из 3')).toBeInTheDocument();
    expect(older).toHaveClass('invisible');
    fireEvent.load(latest);
    expect(screen.getByText('Фото 3 из 3')).toBeInTheDocument();
    expect(latest).not.toHaveClass('invisible');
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

  it('оставляет обложку при временной ошибке, повторяет только по явной кнопке', () => {
    const { container } = render(<MemoryRouter><ProductCard product={withPhotos} /></MemoryRouter>);
    const next = screen.getByRole('button', { name: 'Следующее фото' });
    fireEvent.click(next);
    const failed = container.querySelector('img[src="/photo-2.jpg"]')!;
    fireEvent.error(failed);
    expect(photos(container)).toEqual(['/cover.jpg']);
    const retry = screen.getByRole('button', { name: 'Повторить загрузку фото' });
    fireEvent.click(retry);
    const retried = container.querySelector('img[src="/photo-2.jpg"]')!;
    expect(retried).not.toBe(failed);
    expect(retried).toHaveClass('invisible');
    fireEvent.error(retried);
    expect(photos(container)).toEqual(['/cover.jpg']);
    fireEvent.click(screen.getByRole('button', { name: 'Повторить загрузку фото' }));
    fireEvent.load(container.querySelector('img[src="/photo-2.jpg"]')!);
    expect(screen.getByText('Фото 2 из 3')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Повторить загрузку фото' })).toBeNull();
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
    expect(screen.getByRole('button', { name: 'Следующее фото' })).toHaveClass('pointer-events-none');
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
    fireEvent.click(screen.getByRole('button', { name: 'Следующее фото' }));
    fireEvent.load(container.querySelector('img[src="/photo-2.jpg"]')!);
    rerender(view({ ...withPhotos, card_gallery: [...withPhotos.card_gallery] }, 1));
    expect(screen.getByText('Фото 2 из 3')).toBeInTheDocument();
    rerender(view({ ...withPhotos, card_gallery: ['/new.jpg'] }, 1));
    expect(screen.getByText('Фото 1 из 2')).toBeInTheDocument();
    expect(photos(container)).toEqual(['/cover.jpg']);
  });

  it('убирает управление для одного фото и показывает заглушку, если обложки нет или она сломана', () => {
    const { container, rerender } = render(<MemoryRouter><ProductCard product={{ ...withPhotos, card_gallery: [] }} /></MemoryRouter>);
    expect(screen.queryByRole('button', { name: 'Следующее фото' })).toBeNull();
    fireEvent.error(container.querySelector('img')!);
    expect(photos(container)).toEqual([]);
    rerender(<MemoryRouter><ProductCard product={{ ...withPhotos, thumbnail: null, image: null }} /></MemoryRouter>);
    expect(photos(container)).toEqual([]);
    expect(screen.queryByRole('button', { name: 'Следующее фото' })).toBeNull();
    expect(container.querySelector('.bg-surface-grey svg')).toBeInTheDocument();
  });
});
