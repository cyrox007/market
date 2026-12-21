import { act, cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { BrowserRouter, Link, useLocation, useNavigate } from 'react-router-dom';
import { useRef, useState } from 'react';
import { useDialog } from '../../components/ui/primitives/useDialog';
import { afterEach, describe, expect, it, vi } from 'vitest';
import {
  readListingAnchorPage,
  readListingRange,
  useListingScrollRestoration,
  useRouteHistoryScroll,
  writeListingRange,
} from './historyRestoration';

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

describe('метаданные записи истории списка', () => {
  it('различает диапазоны одного URL по ключу и не читает изменённый URL', () => {
    const url = '/catalog/sofas?page=5';
    writeListingRange('range-a', url, { from: 1, to: 5, signature: 'scope-a' });
    writeListingRange('range-b', url, { from: 5, to: 5, signature: 'scope-a' });
    expect(readListingRange('range-a', url)?.from).toBe(1);
    expect(readListingRange('range-b', url)?.from).toBe(5);
    expect(readListingRange('range-a', '/catalog/sofas?page=4')).toBeUndefined();
  });

  it('ограничивает число записей и обновляет существующий диапазон', () => {
    const url = '/catalog/armchairs?page=3';
    writeListingRange('to-evict', url, { from: 1, to: 3, signature: 'x' });
    for (let i = 0; i < 40; i++) {
      writeListingRange(`recent-${i}`, url, { from: 3, to: 3, signature: 'x' });
    }
    expect(readListingRange('to-evict', url)).toBeUndefined();
    writeListingRange('recent-0', url, { from: 2, to: 3, signature: 'y' });
    expect(readListingRange('recent-0', url)).toEqual({ from: 2, to: 3, signature: 'y' });
  });
});

function TestSheet({ onClose }: { onClose: () => void }) {
  const panel = useRef<HTMLDivElement>(null);
  const close = useRef(onClose);
  useDialog(panel, close);
  return (
    <div ref={panel} tabIndex={-1}>
      Фильтры открыты
    </div>
  );
}

function Listing({ ready }: { ready: boolean }) {
  useListingScrollRestoration(ready);
  const [sheet, setSheet] = useState(false);
  return (
    <>
      <button onClick={() => setSheet(true)}>Фильтры</button>
      {sheet && <TestSheet onClose={() => setSheet(false)} />}
      <div data-product-shop>
        <Link to="/product/sofa" data-listing-page={7}>
          Открыть товар
        </Link>
      </div>
    </>
  );
}

function TestRoutes({ ready }: { ready: boolean }) {
  useRouteHistoryScroll();
  const { pathname } = useLocation();
  const navigate = useNavigate();
  useListingScrollRestoration(pathname.startsWith('/product/') && ready, 'product');
  return pathname.startsWith('/product/') ? (
    <button onClick={() => navigate(-1)}>Назад</button>
  ) : (
    <Listing ready={ready} />
  );
}

function testHistory(key: string) {
  window.history.replaceState({ key, idx: 0 }, '', '/catalog/sofas');
  let y = 500;
  let cardY = 620;
  let pageHeight = 4000;
  vi.spyOn(window, 'scrollY', 'get').mockImplementation(() => y);
  vi.spyOn(document.documentElement, 'scrollHeight', 'get').mockImplementation(() => pageHeight);
  const scroll = vi.spyOn(window, 'scrollTo').mockImplementation((options) => {
    y = (options as unknown as ScrollToOptions).top ?? y;
  });
  vi.spyOn(HTMLAnchorElement.prototype, 'getBoundingClientRect').mockImplementation(
    () =>
      ({
        top: cardY - y,
        bottom: cardY - y + 100,
        height: 100,
      }) as DOMRect,
  );
  vi.stubGlobal('requestAnimationFrame', (callback: FrameRequestCallback) =>
    window.setTimeout(() => callback(performance.now()), 1),
  );
  vi.stubGlobal('cancelAnimationFrame', (frame: number) => clearTimeout(frame));
  const view = (ready: boolean) => (
    <BrowserRouter>
      <TestRoutes ready={ready} />
    </BrowserRouter>
  );
  const { rerender } = render(view(true));
  fireEvent.click(screen.getByText('Открыть товар'));
  expect(scroll).toHaveBeenLastCalledWith({ top: 0, left: 0, behavior: 'instant' });
  rerender(view(false));
  const back = async () => {
    fireEvent.click(screen.getByText('Назад'));
    await screen.findByText('Открыть товар');
  };
  return {
    scroll,
    async back() {
      cardY = 900;
      await back();
    },
    ready: () => rerender(view(true)),
    setHeight: (height: number) => {
      pageHeight = height;
    },
    setY: (top: number) => {
      y = top;
      fireEvent.scroll(window);
    },
    resize: (delta: number) => {
      cardY += delta;
      fireEvent.resize(window);
    },
    shiftCard: (delta: number) => {
      cardY += delta;
      const image = document.createElement('img');
      document.querySelector('[data-product-shop]')?.append(image);
      fireEvent.load(image);
    },
    async forward() {
      window.history.forward();
      await screen.findByText('Назад');
    },
  };
}

describe('восстановление позиции списка', () => {
  it('сохраняет номер страницы реально открытой карточки', () => {
    testHistory('anchor-page');
    expect(readListingAnchorPage('anchor-page', '/catalog/sofas')).toBe(7);
  });

  it('ждёт готового списка и возвращает карточку к исходной позиции в окне', async () => {
    const { scroll, back, ready } = testHistory('anchor-restore');
    await back();
    expect(scroll).toHaveBeenCalledTimes(1);
    ready();
    await waitFor(() => {
      expect(scroll).toHaveBeenLastCalledWith({ top: 780, left: 0, behavior: 'instant' });
    });
  });

  it('не прокручивает после ручного ввода во время загрузки списка', async () => {
    const { scroll, back, ready } = testHistory('cancel-restore');
    await back();
    fireEvent.wheel(window);
    ready();
    await act(async () => new Promise((resolve) => setTimeout(resolve, 10)));
    expect(scroll).toHaveBeenCalledTimes(1);
  });

  it('корректирует позицию при поздней смене геометрии, но не после ручного ввода', async () => {
    const { scroll, back, ready, shiftCard } = testHistory('late-geometry');
    await back();
    ready();
    await waitFor(() =>
      expect(scroll).toHaveBeenLastCalledWith(expect.objectContaining({ top: 780 })),
    );
    shiftCard(150);
    await waitFor(() =>
      expect(scroll).toHaveBeenLastCalledWith(expect.objectContaining({ top: 930 })),
    );
    fireEvent.wheel(window);
    shiftCard(250);
    await act(async () => new Promise((resolve) => setTimeout(resolve, 20)));
    expect(scroll).toHaveBeenLastCalledWith(expect.objectContaining({ top: 930 }));
  });

  it.each([300, 750, 1500, 3000])(
    'сохраняет привязку после изменения через %i мс',
    async (delay) => {
      const { scroll, back, ready, shiftCard } = testHistory(`late-${delay}`);
      await back();
      ready();
      await waitFor(() =>
        expect(scroll).toHaveBeenLastCalledWith(expect.objectContaining({ top: 780 })),
      );
      await act(async () => new Promise((resolve) => setTimeout(resolve, delay)));
      shiftCard(150);
      await waitFor(() =>
        expect(scroll).toHaveBeenLastCalledWith(expect.objectContaining({ top: 930 })),
      );
    },
  );

  it('не теряет координату карточки на Forward, пока виден короткий скелет', async () => {
    const { scroll, back, ready, forward, setHeight, setY } = testHistory('forward-product');
    setY(1200);
    await back();
    setHeight(window.innerHeight + 50);
    setY(0);
    await forward();
    expect(scroll).not.toHaveBeenLastCalledWith(expect.objectContaining({ top: 1200 }));
    setY(50); // временный браузерный clamp не должен заменить сохранённую координату
    setHeight(4000);
    ready();
    await waitFor(() =>
      expect(scroll).toHaveBeenLastCalledWith(expect.objectContaining({ top: 1200 })),
    );
  });

  function trackResizeObserver() {
    const observe = vi.fn();
    const disconnect = vi.fn();
    vi.stubGlobal(
      'ResizeObserver',
      class {
        observe = observe;
        disconnect = disconnect;
      },
    );
    return { observe, disconnect };
  }

  it('сразу отключает наблюдатель при ручной прокрутке без нового изменения DOM', async () => {
    const { observe, disconnect } = trackResizeObserver();
    const { scroll, back, ready } = testHistory('observer-manual-stop');
    await back();
    ready();
    await waitFor(() =>
      expect(scroll).toHaveBeenLastCalledWith(expect.objectContaining({ top: 780 })),
    );
    expect(observe).toHaveBeenCalledTimes(1);
    fireEvent.wheel(window);
    expect(disconnect).toHaveBeenCalledTimes(1);
  });

  it('resize корректирует позицию один раз и не продлевает окно восстановления', async () => {
    const { disconnect } = trackResizeObserver();
    const { scroll, back, ready, resize } = testHistory('observer-idle-stop');
    await back();
    ready();
    await waitFor(() =>
      expect(scroll).toHaveBeenLastCalledWith(expect.objectContaining({ top: 780 })),
    );
    await act(async () => new Promise((resolve) => setTimeout(resolve, 750)));
    resize(150);
    await waitFor(() =>
      expect(scroll).toHaveBeenLastCalledWith(expect.objectContaining({ top: 930 })),
    );
    await act(async () => new Promise((resolve) => setTimeout(resolve, 2700)));
    expect(disconnect).toHaveBeenCalledTimes(1);
    resize(150);
    await act(async () => new Promise((resolve) => setTimeout(resolve, 20)));
    expect(scroll).toHaveBeenLastCalledWith(expect.objectContaining({ top: 930 }));
  });

  it('сбрасывает наблюдатель предыдущей записи при каждом Back и Forward', async () => {
    const { observe, disconnect } = trackResizeObserver();
    const { scroll, back, ready, forward, setY } = testHistory('observer-back-forward');
    setY(1200);
    await back();
    ready();
    await waitFor(() =>
      expect(scroll).toHaveBeenLastCalledWith(expect.objectContaining({ top: 780 })),
    );
    expect(observe).toHaveBeenCalledTimes(1);
    await forward();
    await waitFor(() =>
      expect(scroll).toHaveBeenLastCalledWith(expect.objectContaining({ top: 1200 })),
    );
    expect(observe).toHaveBeenCalledTimes(2);
    expect(disconnect).toHaveBeenCalledTimes(1);
    await back();
    await waitFor(() =>
      expect(scroll).toHaveBeenLastCalledWith(expect.objectContaining({ top: 780 })),
    );
    expect(observe).toHaveBeenCalledTimes(3);
    expect(disconnect).toHaveBeenCalledTimes(2);
  });

  it('открытие шторки клавишей Enter завершает восстановление, Back не сдвигает фон', async () => {
    const { disconnect } = trackResizeObserver();
    const { scroll, back, ready, shiftCard } = testHistory('observer-sheet-enter');
    await back();
    ready();
    await waitFor(() =>
      expect(scroll).toHaveBeenLastCalledWith(expect.objectContaining({ top: 780 })),
    );
    const toggle = screen.getByText('Фильтры');
    toggle.focus();
    fireEvent.keyDown(toggle, { key: 'Enter' });
    fireEvent.click(toggle);
    expect(screen.getByText('Фильтры открыты')).toBeTruthy();
    expect(document.documentElement.style.overflow).toBe('hidden');
    window.history.back();
    await waitFor(() => expect(screen.queryByText('Фильтры открыты')).toBeNull());
    expect(document.documentElement.style.overflow).toBe('');
    shiftCard(150);
    await act(async () => new Promise((resolve) => setTimeout(resolve, 20)));
    expect(scroll).toHaveBeenLastCalledWith(expect.objectContaining({ top: 780 }));
    expect(disconnect).toHaveBeenCalledTimes(1);
  });

  it('сохраняет положение при возврате из мобильной шторки', async () => {
    const url = '/catalog/sofas';
    window.history.replaceState({ key: 'same-sheet', idx: 0 }, '', url);
    const scroll = vi.spyOn(window, 'scrollTo').mockImplementation(() => undefined);
    render(
      <BrowserRouter>
        <TestRoutes ready />
      </BrowserRouter>,
    );
    window.history.pushState({ ...window.history.state, sheet: true }, '', url);
    await act(async () => {
      await new Promise<void>((resolve) => {
        window.addEventListener('popstate', () => resolve(), { once: true });
        window.history.back();
      });
    });
    expect(scroll).not.toHaveBeenCalled();
  });
});
