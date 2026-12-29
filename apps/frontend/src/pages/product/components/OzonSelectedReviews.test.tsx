import { fireEvent, render, screen, within } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { SWRConfig } from 'swr';
import OzonSelectedReviews from './OzonSelectedReviews';

const selected = vi.hoisted(() => vi.fn());
vi.mock('../../../hooks/useLocationParams', () => ({ useLocationParams: () => ({ ready: true, params: { region_id: 1 } }) }));
vi.mock('../../../lib/api', () => ({ api: { ozonSelectedReviews: selected } }));

describe('выбранные отзывы Ozon', () => {
  it('обозначает выборку, не выдумывает имя или текст, отображает неизменный текст безопасно, запрашивает точный вариант', async () => {
    selected.mockResolvedValue({ total: 25, last_page: 2, data: [
      { id: 1, source_published_at: '2026-12-01T05:33:04Z', rating: 5, comment: '<b>Синтетический текст</b>' },
      { id: 2, source_published_at: '2026-12-02T05:33:04Z', rating: 5, comment: '' },
    ] });
    render(<SWRConfig value={{ provider: () => new Map(), dedupingInterval: 0 }}><OzonSelectedReviews productId={42} /></SWRConfig>);
    const section = await screen.findByRole('region', { name: 'Отзывы с Ozon' });
    expect(within(section).getByText(/Подборка оценок 5 из 5 \(25\)/)).toBeInTheDocument();
    expect(within(section).getByText('Не учитывается в рейтинге магазина.', { exact: false })).toBeInTheDocument();
    expect(within(section).getByText('<b>Синтетический текст</b>')).toBeInTheDocument();
    expect(section.querySelector('b')).toBeNull();
    const cards = within(section).getAllByRole('article');
    expect(cards[1].querySelector('p')).toBeNull();
    expect(within(cards[0]).getByText('1 декабря 2026')).toBeInTheDocument();
    expect(selected).toHaveBeenCalledWith(42, 1, { region_id: 1 });
    fireEvent.click(within(section).getByRole('button', { name: 'Далее' }));
    await screen.findByText('2 / 2');
    expect(selected).toHaveBeenCalledWith(42, 2, { region_id: 1 });
  });
});
