import { fireEvent, render, screen, within } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { SWRConfig } from 'swr';
import OzonSelectedReviews from './OzonSelectedReviews';

const selected = vi.hoisted(() => vi.fn());
vi.mock('../../../hooks/useLocationParams', () => ({ useLocationParams: () => ({ ready: true, params: { region_id: 1 } }) }));
vi.mock('../../../lib/api', () => ({ api: { ozonSelectedReviews: selected } }));

const setup = (extra = {}) => render(<SWRConfig value={{ provider: () => new Map(), dedupingInterval: 0 }}><OzonSelectedReviews productId={42} {...extra} /></SWRConfig>);

describe('выбранные отзывы Ozon', () => {
  it('обозначает выборку, не выдумывает имя или текст, отображает неизменный текст безопасно, запрашивает точный вариант', async () => {
    selected.mockImplementation(async (_id, _page, _params, kind) => ({
      total: 26, text_count: 21, rating_only_count: 5, last_page: kind === 'rating_only' ? 1 : 2,
      data: kind === 'rating_only'
        ? [{ id: 2, source_published_at: '2026-12-02T05:33:04Z', rating: 5, comment: '' }]
        : [{ id: 1, source_published_at: '2026-12-01T05:33:04Z', rating: 5, comment: '<b>Синтетический текст</b>' }],
    }));
    setup({ nativeEmpty: <p>Пустые отзывы сайта</p>, onWriteNative: vi.fn() });
    const section = await screen.findByRole('region', { name: 'Отзывы покупателей с маркетплейса' });
    expect(within(section).getByRole('heading', { name: 'Отзывы', exact: true })).toBeVisible();
    expect(within(section).queryByText(/Отзывы с Ozon/)).not.toBeInTheDocument();
    expect(within(section).getByText(/26 выбранных оценок с маркетплейса, из них 21 с текстом/)).toBeInTheDocument();
    expect(within(section).getByText('Не учитываются в рейтинге магазина.', { exact: false })).toBeInTheDocument();
    expect(within(section).getByText('<b>Синтетический текст</b>')).toBeInTheDocument();
    expect(section.querySelector('b')).toBeNull();
    expect(within(section).getAllByRole('article')).toHaveLength(1);
    expect(screen.queryByText('Пустые отзывы сайта')).toBeNull();
    expect(screen.getByRole('button', { name: 'Написать отзыв' })).toBeVisible();
    expect(within(section).getByText('1 декабря 2026')).toBeInTheDocument();
    expect(selected).toHaveBeenCalledWith(42, 1, { region_id: 1 }, 'text');
    expect(selected).not.toHaveBeenCalledWith(42, 1, { region_id: 1 }, 'rating_only');
    fireEvent.click(within(section).getByRole('button', { name: 'Далее' }));
    await screen.findByText('2 / 2');
    expect(selected).toHaveBeenCalledWith(42, 2, { region_id: 1 }, 'text');
    const details = screen.getByText('Оценки без текста (5)').closest('details')!;
    details.open = true;
    fireEvent(details, new Event('toggle'));
    const rating = await screen.findByText('2 декабря 2026');
    expect(rating.closest('article')).toBeNull();
    expect(rating.closest('li')).not.toBeNull();
    expect(selected).toHaveBeenCalledWith(42, 1, { region_id: 1 }, 'rating_only');
  });

  it('показывает только компактную сводку при отсутствии текста, нативная пустая форма только при нуле источника', async () => {
    selected.mockReset().mockResolvedValue({ total: 21, text_count: 0, rating_only_count: 21, last_page: 1, data: [] });
    const ui = setup({ nativeEmpty: <p>Нет отзывов</p> });
    expect(await screen.findByText(/21 выбранная оценка с маркетплейса, из них 0 с текстом/)).toBeVisible();
    expect(screen.queryAllByRole('article')).toHaveLength(0);
    expect(screen.queryByText('Нет отзывов')).toBeNull();
    ui.unmount();
    selected.mockResolvedValue({ total: 0, text_count: 0, rating_only_count: 0, last_page: 1, data: [] });
    setup({ nativeEmpty: <p>Нет отзывов</p> });
    expect(await screen.findByText('Нет отзывов')).toBeVisible();
  });
  it('при неизвестном ответе не объявляет ноль, сохраняет написание отзыва и повтор запроса', async () => {
    selected.mockReset().mockRejectedValueOnce(new Error('synthetic failure')).mockResolvedValue({
      total: 0, text_count: 0, rating_only_count: 0, last_page: 1, data: [],
    });
    setup({ nativeEmpty: <p>Нет отзывов</p>, onWriteNative: vi.fn() });
    expect(screen.queryByText('Нет отзывов')).toBeNull();
    expect(screen.getByRole('button', { name: 'Написать отзыв' })).toBeVisible();
    expect(await screen.findByRole('alert')).toHaveTextContent('Не удалось загрузить отзывы');
    expect(screen.queryByText('Нет отзывов')).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Повторить' }));
    expect(await screen.findByText('Нет отзывов')).toBeVisible();
  });
});
