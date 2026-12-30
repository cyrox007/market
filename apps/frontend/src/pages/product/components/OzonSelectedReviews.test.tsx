import { fireEvent, render, screen, within, waitFor } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { SWRConfig } from 'swr';
import ReviewsSection from './ReviewsSection';
import { useSelectedReviews } from './OzonSelectedReviews';

const selected = vi.hoisted(() => vi.fn());
const location = vi.hoisted(() => ({ region_id: 1 }));
vi.mock('../../../hooks/useLocationParams', () => ({ useLocationParams: () => ({ ready: true, params: { ...location } }) }));
vi.mock('../../../lib/api', () => ({ api: { ozonSelectedReviews: selected } }));

function Panel(extra: Partial<Parameters<typeof ReviewsSection>[0]>) {
  const selection = useSelectedReviews(42);
  return <><output aria-label="Общий счётчик">{selection.total ?? 'неизвестно'}</output><ReviewsSection rating={0} count={0} reviews={[]} status="ready"
    onWriteReview={vi.fn()} onRetry={vi.fn()} externalProductId={42} selection={selection} {...extra} /></>;
}
const setup = (extra: Partial<Parameters<typeof ReviewsSection>[0]> = {}) => render(
  <SWRConfig value={{ provider: () => new Map(), dedupingInterval: 0 }}>
    <Panel {...extra} />
  </SWRConfig>,
);

describe('выбранные отзывы Ozon', () => {
  it('обозначает выборку, не выдумывает имя или текст, отображает неизменный текст безопасно, запрашивает точный вариант', async () => {
    selected.mockImplementation(async (_id, _page, _params, kind) => ({
      total: 26, text_count: 21, rating_only_count: 5, last_page: kind === 'rating_only' ? 1 : 2,
      data: kind === 'rating_only'
        ? [{ id: 2, source_published_at: '2026-12-02T05:33:04Z', rating: 5, comment: '' }]
        : [{ id: 1, source_published_at: '2026-12-01T05:33:04Z', rating: 5, comment: '<b>Синтетический текст</b>' }],
    }));
    setup({count: 1, rating: 3, reviews: [{id: 1, name: 'Покупатель', rating: 3, comment: 'Собственный отзыв', created_at: '2026-11-01T05:33:04Z'}]});
    const section = await screen.findByRole('region', { name: 'Список отзывов' });
    expect(within(section).queryByRole('heading', { name: 'Отзывы', exact: true })).toBeNull();
    expect(within(section).getByText('Собственный отзыв')).toBeVisible();
    expect(screen.getByRole('region', {name: 'Оценка товара'})).toHaveTextContent('3,0');
    expect(within(section).queryByText(/Отзывы с Ozon/)).not.toBeInTheDocument();
    expect(within(section).getByText(/26 выбранных оценок с маркетплейса, из них 21 с текстом/)).toBeInTheDocument();
    expect(within(section).getByText('Не учитываются в рейтинге магазина.', { exact: false })).toBeInTheDocument();
    expect(within(section).getByText('<b>Синтетический текст</b>')).toBeInTheDocument();
    expect(section.querySelector('b')).toBeNull();
    expect(within(section).getAllByRole('article')).toHaveLength(2);
    expect(screen.queryByText('Отзывов пока нет')).toBeNull();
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
    const ui = setup();
    expect(await screen.findByText(/21 выбранная оценка с маркетплейса, из них 0 с текстом/)).toBeVisible();
    expect(screen.queryAllByRole('article')).toHaveLength(0);
    expect(screen.queryByText('Отзывов пока нет')).toBeNull();
    ui.unmount();
    selected.mockResolvedValue({ total: 0, text_count: 0, rating_only_count: 0, last_page: 1, data: [] });
    setup();
    expect(await screen.findByText('Отзывов пока нет')).toBeVisible();
  });
  it('при неизвестном ответе не объявляет ноль, сохраняет написание отзыва и повтор запроса', async () => {
    selected.mockReset().mockRejectedValueOnce(new Error('synthetic failure')).mockResolvedValue({
      total: 0, text_count: 0, rating_only_count: 0, last_page: 1, data: [],
    });
    setup();
    expect(screen.queryByText('Отзывов пока нет')).toBeNull();
    expect(screen.getByRole('button', { name: 'Написать отзыв' })).toBeVisible();
    expect(await screen.findByRole('alert')).toHaveTextContent('Не удалось загрузить оценки с маркетплейса');
    expect(screen.queryByText('Отзывов пока нет')).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Повторить' }));
    expect(await screen.findByText('Отзывов пока нет')).toBeVisible();
  });
  it('переходит на последнюю доступную страницу текста после удаления последнего отзыва на странице 2', async () => {
    let withdrawn = false;
    selected.mockReset().mockImplementation(async (_id, page) => {
      if (page === 2) {
        withdrawn = true;
        return { total: 20, text_count: 20, rating_only_count: 0, last_page: 1, data: [] };
      }
      return { total: withdrawn ? 20 : 21, text_count: withdrawn ? 20 : 21, rating_only_count: 0,
        last_page: withdrawn ? 1 : 2,
        data: [{ id: 1, source_published_at: '2026-12-01T05:33:04Z', comment: withdrawn ? 'Актуальный отзыв' : 'Первый отзыв', rating: 5 }] };
    });
    setup();
    expect(await screen.findByText('Первый отзыв')).toBeVisible();
    fireEvent.click(screen.getByRole('button', {name:'Далее'}));
    expect(await screen.findByText('Актуальный отзыв')).toBeVisible();
    expect(screen.getByLabelText('Общий счётчик')).toHaveTextContent('20');
    expect(selected).toHaveBeenLastCalledWith(42, 1, {region_id:1}, 'text');
    expect(screen.queryByText('Отзывов пока нет')).toBeNull();
    expect(screen.queryByRole('button', {name:'Далее'})).toBeNull();
  });

  it('при изменении списка оценок обновляет общую сводку и возвращает на последнюю страницу оценок', async () => {
    let withdrawn = false;
    selected.mockReset().mockImplementation(async (_id, page, _params, kind) => {
      if (kind === 'rating_only' && page === 2) {
        withdrawn = true;
        return { total: 21, text_count: 1, rating_only_count: 20, last_page: 1, data: [] };
      }
      return { total: withdrawn ? 21 : 22, text_count: 1, rating_only_count: withdrawn ? 20 : 21,
        last_page: kind === 'rating_only' && !withdrawn ? 2 : 1,
        data: kind === 'rating_only'
          ? [{ id: 2, source_published_at: withdrawn ? '2026-12-03T05:33:04Z' : '2026-12-02T05:33:04Z', comment: '', rating: 5 }]
          : [{ id: 1, source_published_at:'2026-12-01T05:33:04Z', comment: 'Текстовый отзыв', rating: 5 }] };
    });
    setup();
    const details = (await screen.findByText('Оценки без текста (21)')).closest('details')!;
    expect(selected).not.toHaveBeenCalledWith(42,1,{region_id:1},'rating_only');
    details.open = true;
    fireEvent(details, new Event('toggle'));
    await screen.findByText('2 декабря 2026');
    fireEvent.click(within(details).getByRole('button', {name:'Далее'}));
    expect(await screen.findByText('3 декабря 2026')).toBeVisible();
    expect(screen.getByLabelText('Общий счётчик')).toHaveTextContent('21');
    expect(screen.getByText('Оценки без текста (20)')).toBeVisible();
    expect(screen.getByText(/21 выбранная оценка с маркетплейса, из них 1 с текстом/)).toBeVisible();
    expect(within(details).queryByRole('button', {name:'Далее'})).toBeNull();
    expect(await screen.findByText('Текстовый отзыв')).toBeVisible();
  });

  it('учитывает свежую разбивку рейтингов даже при неизменном общем числе', async () => {
    let changed = false;
    selected.mockReset().mockImplementation(async (_id, _page, _params, kind) => {
      if (kind === 'rating_only') changed = true;
      return { total: 4, text_count: changed ? 1 : 2, rating_only_count: changed ? 3 : 2, last_page: 1,
        data: kind === 'rating_only' ? [{ id:2, source_published_at:'2026-12-02T05:33:04Z', comment:'',rating:5 }]
        : [{id:1,source_published_at:'2026-12-01T05:33:04Z',comment:changed?'Новая выборка':'Старая выборка',rating:5}] };
    });
    setup();
    const details = (await screen.findByText('Оценки без текста (2)')).closest('details')!;
    details.open = true;
    fireEvent(details,new Event('toggle'));
    expect(await screen.findByText('Оценки без текста (3)')).toBeVisible();
    expect(screen.getByText(/4 выбранные оценки с маркетплейса, из них 1 с текстом/)).toBeVisible();
    expect(await screen.findByText('Новая выборка')).toBeVisible();
    expect(screen.queryByText('Старая выборка')).toBeNull();
  });

  it('не показывает снятый собственный отзыв при нуле и существующих внешних оценках', async () => {
    selected.mockReset().mockResolvedValue({ total: 2, text_count: 0, rating_only_count: 2, last_page: 1, data: [] });
    setup({count:0, reviews:[{id:1,name:'Покупатель',rating:3,comment:'Снятый отзыв',created_at:'2026-11-01T05:33:04Z'}]});
    expect(await screen.findByText(/2 выбранные оценки с маркетплейса/)).toBeVisible();
    expect(screen.queryByText('Снятый отзыв')).toBeNull();
    expect(screen.queryByRole('region',{name:'Оценка товара'})).toBeNull();
    expect(screen.getByRole('button',{name:'Написать отзыв'})).toBeVisible();
  });

  it('изолирует подтверждённое число по SKU и региону даже при ошибке нового запроса', async () => {
    selected.mockReset().mockImplementation((_id, _page, params) => params.region_id === 1
      ? Promise.resolve({ total: 4, text_count: 0, rating_only_count: 4, last_page: 1, data: [] })
      : Promise.reject(new Error('new region unavailable')));
    function Count({ active }: { active: boolean }) {
      const selection = useSelectedReviews(42, active);
      return <output aria-label="Счётчик">{selection.total ?? 'неизвестно'}</output>;
    }
    const config = { provider: () => new Map(), dedupingInterval: 0, shouldRetryOnError: false };
    const tree = (active: boolean) => <SWRConfig value={config}><Count active={active} /></SWRConfig>;
    const ui = render(tree(false));
    expect(screen.getByLabelText('Счётчик')).toHaveTextContent('неизвестно');
    expect(selected).not.toHaveBeenCalled();
    ui.rerender(tree(true));
    await waitFor(() => expect(screen.getByLabelText('Счётчик')).toHaveTextContent('4'));
    try {
      location.region_id = 2;
      ui.rerender(tree(true));
      expect(screen.getByLabelText('Счётчик')).toHaveTextContent('неизвестно');
      await waitFor(() => expect(selected).toHaveBeenLastCalledWith(42, 1, {region_id: 2}, 'text'));
      expect(screen.getByLabelText('Счётчик')).toHaveTextContent('неизвестно');
    } finally {
      location.region_id = 1;
    }
  });

});
