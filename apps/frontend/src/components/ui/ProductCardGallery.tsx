import { useEffect, useRef, useState, useSyncExternalStore } from 'react';
import type { HTMLAttributes } from 'react';
import { ChevronLeft, ChevronRight, ImageIcon } from 'lucide-react';
import { cn } from '../../lib/cn';

const MAX_EXTRA = 5;
const SWIPE_THRESHOLD = 32;
const HOVER_DWELL = 90;
// Ссылку и основное фото отдаем сразу; интерактивный слой не нужен
// до гидратации и не должен увеличивать HTML каждой карточки.
const subscribeToHydration = () => () => {};
const clientSnapshot = () => true;
const serverSnapshot = () => false;

export function sameCardGallery(a?: string[], b?: string[]): boolean {
  return a === b || (a?.length === b?.length && (a?.every((url, i) => url === b?.[i]) ?? true));
}

export function useProductCardGallery(id: number, hero: string | null | undefined, extra?: string[]) {
  const sources = hero ? [...new Set([hero, ...(extra ?? []).filter(Boolean)])].slice(0, MAX_EXTRA + 1) : [];
  const key = JSON.stringify([id, sources]);
  const hydrated = useSyncExternalStore(subscribeToHydration, clientSnapshot, serverSnapshot);
  const [state, setState] = useState(() => initialState(key));
  const media = useRef<HTMLDivElement>(null);
  const hover = useRef<{ zone: number; timer: number | null }>({ zone: -1, timer: null });
  const drag = useRef<{ id: number; x: number; y: number } | null>(null);
  const suppressClick = useRef(false);

  if (state.key !== key) setState(initialState(key));

  const clearHover = () => {
    if (hover.current.timer !== null) window.clearTimeout(hover.current.timer);
    hover.current = { zone: -1, timer: null };
  };

  useEffect(() => {
    drag.current = null;
    suppressClick.current = false;
    return clearHover;
  }, [key]);

  const select = (i: number, retry = false) => setState((s) => {
    if (s.key !== key) return s;
    if (s.failed.includes(i) && !retry) return { ...s, pending: null, retry: i };
    if (s.shown === i && s.pending === null && s.retry === null) return s;
    if (s.ready.includes(i)) return { ...s, shown: i, pending: null, retry: null };
    if (s.pending === i) return s;
    return {
      ...s,
      pending: i,
      retry: null,
      // Если курсор вернётся в зону ещё загружаемого кадра, используем тот же <img>.
      loading: s.loading.includes(i) ? s.loading : [...s.loading, i],
      failed: retry ? s.failed.filter(failed => failed !== i) : s.failed,
    };
  });

  const finishImage = (i: number, loaded: boolean) => setState((s) => {
    if (s.key !== key || !s.loading.includes(i)) return s;
    const latest = s.pending === i;
    const loading = s.loading.filter(index => index !== i);
    if (loaded) return {
      ...s,
      loading,
      ready: [...s.ready, i],
      ...(latest ? { shown: i, pending: null, retry: null } : {}),
    };
    return {
      ...s,
      loading,
      failed: [...s.failed, i],
      ...(latest ? { pending: null, retry: i } : {}),
    };
  });

  const failHero = () => setState((s) => {
    if (s.key !== key || s.failed.includes(0)) return s;
    return { ...s, heroWaiting: false, failed: [0, ...s.failed], ...(s.shown === 0 && s.pending === null ? { retry: 0 } : {}) };
  });

  const retryPreview = () => {
    clearHover();
    if (state.retry === 0) {
      setState(s => ({ ...s, failed: s.failed.filter(i => i !== 0), retry: null, heroWaiting: true }));
    } else if (state.retry !== null) select(state.retry, true);
  };

  const finishHero = () => setState(s => s.heroWaiting ? { ...s, heroWaiting: false } : s);

  const move = (delta: -1 | 1) => {
    clearHover();
    for (let step = 1; step < sources.length; step++) {
      const i = ((state.pending ?? state.shown) + delta * step + sources.length) % sources.length;
      if (state.retry !== i) {
        select(i);
        return;
      }
    }
  };

  const photoBounds = (x: number, y: number) => {
    const rect = media.current?.getBoundingClientRect();
    return rect && rect.width > 0 && x >= rect.left && x < rect.right && y >= rect.top && y < rect.bottom
      ? rect
      : null;
  };

  const interactive = (target: EventTarget | null) =>
    target instanceof Element && Boolean(target.closest('button,input,select,textarea,[role="button"]'));

  const eventHandlers: HTMLAttributes<HTMLDivElement> = !hydrated || sources.length < 2 ? {} : {
    onPointerMove: (e) => {
      if (e.pointerType !== 'mouse') return;
      const rect = photoBounds(e.clientX, e.clientY);
      if (!rect) {
        if (hover.current.zone !== -1) select(0);
        clearHover();
        return;
      }
      if (interactive(e.target)) {
        clearHover();
        return;
      }
      const zone = Math.floor(((e.clientX - rect.left) / rect.width) * sources.length);
      if (hover.current.zone === zone) return;
      clearHover();
      hover.current = { zone, timer: window.setTimeout(() => select(zone), HOVER_DWELL) };
    },
    onPointerLeave: (e) => {
      clearHover();
      if (e.pointerType === 'mouse') select(0);
    },
    onPointerDownCapture: () => { suppressClick.current = false; },
  };

  const gestureHandlers: HTMLAttributes<HTMLSpanElement> = {
    onPointerDown: (e) => {
      if (e.pointerType !== 'touch') return;
      // Второй палец означает жест масштабирования, а не перелистывание.
      drag.current = e.isPrimary ? { id: e.pointerId, x: e.clientX, y: e.clientY } : null;
    },
    onPointerCancel: () => { drag.current = null; },
    onPointerUp: (e) => {
      const start = drag.current;
      if (!start || start.id !== e.pointerId) return;
      drag.current = null;
      const dx = e.clientX - start.x;
      const dy = e.clientY - start.y;
      if (Math.abs(dx) < SWIPE_THRESHOLD || Math.abs(dx) <= Math.abs(dy) * 1.25) return;
      suppressClick.current = true;
      move(dx < 0 ? 1 : -1);
    },
  };

  const onLinkClickCapture: HTMLAttributes<HTMLAnchorElement>['onClickCapture'] = (e) => {
    if (!suppressClick.current || e.detail === 0) return;
    suppressClick.current = false;
    e.preventDefault();
    e.stopPropagation();
  };

  return { sources, hydrated, media, state, move, retryPreview, finishImage, failHero, finishHero, eventHandlers, gestureHandlers, onLinkClickCapture };
}

function initialState(key: string) {
  return { key, shown: 0, pending: null as number | null, ready: [0], failed: [] as number[], loading: [] as number[], retry: null as number | null, heroWaiting: false };
}

const imageClass = 'absolute inset-0 size-full object-cover transition-transform duration-slow ease-out [@media(hover:hover)_and_(prefers-reduced-motion:no-preference)]:group-hover:scale-[1.02]';

interface Props {
  gallery: ReturnType<typeof useProductCardGallery>;
  priority: boolean;
}

export function ProductCardGallery({ gallery, priority }: Props) {
  const [hero, ...extra] = gallery.sources;
  const { shown, loading, ready, failed, retry, heroWaiting } = gallery.state;
  const count = gallery.sources.length;
  const pointer = 'pointer-events-none focus:pointer-events-auto [@media(hover:none)]:pointer-events-auto [@media(hover:hover)]:group-hover:pointer-events-auto';
  const controls = cn(pointer, 'absolute top-1/2 -translate-y-1/2 rounded-full bg-black/70 p-2 text-white focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white');
  return (
    <>
      {(!hero || failed.includes(0) || heroWaiting) && (
        <div className="absolute inset-0 flex items-center justify-center bg-surface-grey">
          <ImageIcon className="size-8 text-ink-secondary" aria-hidden="true" />
        </div>
      )}
      {hero && !failed.includes(0) && (
        <img
          src={hero}
          alt=""
          className={cn(imageClass, (shown !== 0 || heroWaiting) && 'invisible')}
          loading={priority ? 'eager' : 'lazy'}
          decoding="async"
          fetchPriority={priority ? 'high' : undefined}
          draggable={count < 2}
          onError={gallery.failHero}
          onLoad={gallery.finishHero}
        />
      )}
      {extra.map((url, index) => {
        const i = index + 1;
        if (!loading.includes(i) && !ready.includes(i)) return null;
        return (
          <img
            key={url}
            src={url}
            alt=""
            className={cn(imageClass, shown !== i && 'invisible')}
            draggable={false}
            decoding="async"
            onLoad={() => gallery.finishImage(i, true)}
            onError={() => gallery.finishImage(i, false)}
          />
        );
      })}
      {gallery.hydrated && (count > 1 || retry !== null) && (
        <div className="pointer-events-none absolute inset-0 z-10 opacity-0 focus-within:opacity-100 [@media(hover:none)]:opacity-100 [@media(hover:hover)]:group-hover:opacity-100">
          {count > 1 && <button type="button" className={cn(controls, 'left-2')} aria-label="Предыдущее фото"
            onClick={() => gallery.move(-1)}><ChevronLeft className="size-5" aria-hidden="true" /></button>}
          {count > 1 && <button type="button" className={cn(controls, 'right-2')} aria-label="Следующее фото"
            onClick={() => gallery.move(1)}><ChevronRight className="size-5" aria-hidden="true" /></button>}
          {retry === null ? (
            <span className="absolute inset-x-0 bottom-14 mx-auto w-fit rounded-full bg-black/70 px-2 py-0.5 text-xs leading-tight text-white tabular-nums"
              role="status"><span className="sr-only">Фото {shown + 1} из {count}</span><span aria-hidden="true">{shown + 1}/{count}</span></span>
          ) : (
            <button type="button" className={cn(pointer, 'absolute inset-x-0 bottom-14 mx-auto min-h-9 w-fit max-w-[90%] rounded-full bg-black/80 px-3 text-xs text-white focus-visible:outline focus-visible:outline-2 focus-visible:outline-white')}
              aria-label="Повторить загрузку фото" onClick={gallery.retryPreview}>Повторить</button>
          )}
        </div>
      )}
    </>
  );
}
