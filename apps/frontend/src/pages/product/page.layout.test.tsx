import { render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, describe, expect, it, vi } from 'vitest';
import ProductPage from './page';
import type { ProductPageStatus } from './hooks/useProductPage';

const state = vi.hoisted(() => ({
  slug: 'first',
  status: 'ready' as ProductPageStatus,
  price: 'старая цена',
}));

vi.mock('react-router-dom', async (importOriginal) => ({
  ...(await importOriginal<typeof import('react-router-dom')>()),
  useParams: () => ({ slug: state.slug }),
}));

vi.mock('./hooks/useProductPage', () => ({
  useProductPage: () => ({
    status: state.status,
    product: state.status === 'ready' ? { slug: state.slug } : null,
    isRefreshing: false,
    retry: () => Promise.resolve(),
  }),
}));
vi.mock('../../hooks/usePageSeo', () => ({ usePageSeo: vi.fn() }));
vi.mock('./ProductContent', () => ({ default: () => <button>{state.price}</button> }));

const page = () => <MemoryRouter><ProductPage /></MemoryRouter>;
const loadingStatus = () => screen.getByRole('status', { hidden: true });
const reserve = () => loadingStatus().closest('[aria-busy]')?.parentElement?.style.minBlockSize;

describe('геометрия карточки при обновлении контекста цены', () => {
  afterEach(() => {
    vi.restoreAllMocks();
    Object.assign(state, { slug: 'first', status: 'ready', price: 'старая цена' });
  });

  it('сохраняет только измеренную высоту до нового ответа по тому же товару', () => {
    vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockReturnValue(new DOMRect(0, 0, 390, 1234));
    const { rerender } = render(page());
    expect(screen.getByRole('button', { name: 'старая цена' })).toBeVisible();

    state.status = 'loading';
    rerender(page());
    expect(loadingStatus()).toHaveTextContent('Загрузка товара');
    expect(reserve()).toBe('1234px');
    expect(screen.queryByRole('button', { name: 'старая цена' })).not.toBeInTheDocument();

    Object.assign(state, { status: 'ready', price: 'актуальная цена' });
    rerender(page());
    expect(screen.getByRole('button', { name: 'актуальная цена' }).parentElement?.style.minBlockSize).toBe('');
    expect(screen.queryByRole('status')).not.toBeInTheDocument();
  });

  it.each(['error', 'not-found'] as const)('не сохраняет высоту после результата %s', (failure) => {
    vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockReturnValue(new DOMRect(0, 0, 390, 1234));
    const { rerender } = render(page());
    state.status = 'loading';
    rerender(page());
    expect(reserve()).toBe('1234px');
    state.status = failure;
    rerender(page());
    expect(screen.queryByRole('status')).not.toBeInTheDocument();
    state.status = 'loading';
    rerender(page());
    expect(reserve()).toBe('');
  });

  it('не переносит измерение на другую карточку', () => {
    vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockReturnValue(new DOMRect(0, 0, 390, 1234));
    const { rerender } = render(page());
    Object.assign(state, { slug: 'another', status: 'loading' });
    rerender(page());
    expect(reserve()).toBe('');
  });
});
