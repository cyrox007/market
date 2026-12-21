import { useEffect, useRef, useState, useSyncExternalStore } from 'react';
import type { HTMLAttributes } from 'react';
import { ImageIcon } from 'lucide-react';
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
  const [photoHovered, setPhotoHovered] = useState(false);
  const media = useRef<HTMLDivElement>(null);
  const heroElement = useRef<HTMLImageElement>(null);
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

  const select = (i: number, deliberate = false) => setState((s) => {
    if (s.key !== key) return s;
    if (i === 0) {
      if (s.failed.includes(0)) {
        // Уход мыши с фотографии не повторяет неудачный сетевой запрос.
        if (!deliberate) return s.pending === null ? s : { ...s, pending: null };
        return { ...s, pending: 0, heroWaiting: true, failed: s.failed.filter(index => index !== 0) };
      }
      if (s.ready.includes(0)) return s.shown === 0 && s.pending === null ? s : { ...s, shown: 0, pending: null };
      if (s.shown === 0 && !s.heroWaiting) return s.pending === null ? s : { ...s, pending: null };
      // Возврат с превью ждёт загрузки, даже если исходный lazy-ресурс ещё не начинал загружаться.
      return { ...s, pending: 0, heroWaiting: s.heroWaiting || deliberate };
    }
    if (s.pending === i) return s;
    if (s.failed.includes(i) && !deliberate) return s.pending === null ? s : { ...s, pending: null };
    if (s.shown === i && s.pending === null) return s;
    if (s.ready.includes(i)) return { ...s, shown: i, pending: null };
    return {
      ...s,
      pending: i,
      // Если курсор вернётся в зону ещё загружаемого кадра, используем тот же <img>.
      loading: s.loading.includes(i) ? s.loading : [...s.loading, i],
      failed: deliberate ? s.failed.filter(index => index !== i) : s.failed,
    };
  });

  const finishImage = (i: number, loaded: boolean) => setState((s) => {
    if (s.key !== key || !s.loading.includes(i)) return s;
    const latest = s.pending === i;
    const loading = s.loading.filter(index => index !== i);
    if (loaded) return {
      ...s, loading, ready: [...s.ready, i],
      ...(latest ? { shown: i, pending: null } : {}),
    };
    return {
      ...s, loading, failed: [...s.failed, i],
      ...(latest ? { pending: null } : {}),
    };
  });

  const failHero = () => setState((s) => {
    if (s.key !== key || s.failed.includes(0)) return s;
    return {
      ...s, heroWaiting: false, ready: s.ready.filter(index => index !== 0), failed: [0, ...s.failed],
      ...(s.pending === 0 ? { pending: null } : {}),
    };
  });

  const finishHero = () => setState((s) => {
    if (s.key !== key || s.failed.includes(0) || (s.ready.includes(0) && !s.heroWaiting)) return s;
    return {
      ...s, heroWaiting: false, ready: [0, ...s.ready],
      ...(s.pending === 0 ? { shown: 0, pending: null } : {}),
    };
  });

  useEffect(() => {
    // Обложка в SSR может успеть загрузиться (или упасть) до подписки React.
    const element = heroElement.current;
    if (!hydrated || !element?.complete) return;
    if (element.naturalWidth > 0) finishHero();
    else failHero();
  }, [key, hydrated, state.heroWaiting]);

  const move = (delta: -1 | 1) => {
    clearHover();
    select(((state.pending ?? state.shown) + delta + sources.length) % sources.length, true);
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
        if (photoHovered || hover.current.zone !== -1) select(0);
        setPhotoHovered(false);
        clearHover();
        return;
      }
      setPhotoHovered(true);
      if (interactive(e.target)) {
        clearHover();
        return;
      }
      const zone = Math.floor(((e.clientX - rect.left) / rect.width) * sources.length);
      if (hover.current.zone === zone) return;
      clearHover();
      hover.current = { zone, timer: window.setTimeout(() => select(zone, true), HOVER_DWELL) };
    },
    onPointerLeave: (e) => {
      clearHover();
      if (e.pointerType === 'mouse') {
        setPhotoHovered(false);
        select(0);
      }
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

  const onLinkKeyDown: HTMLAttributes<HTMLAnchorElement>['onKeyDown'] = (e) => {
    if (!hydrated || sources.length < 2 || e.repeat || e.altKey || e.ctrlKey || e.metaKey || e.shiftKey) return;
    if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') return;
    e.preventDefault();
    move(e.key === 'ArrowLeft' ? -1 : 1);
  };

  return { sources, hydrated, photoHovered, media, heroElement, state, finishImage, failHero, finishHero, eventHandlers, gestureHandlers, onLinkClickCapture, onLinkKeyDown };
}

function initialState(key: string) {
  return { key, shown: 0, pending: null as number | null, ready: [] as number[], failed: [] as number[], loading: [] as number[], heroWaiting: false };
}

const imageClass = 'absolute inset-0 size-full object-cover transition-transform duration-slow ease-out [@media(hover:hover)_and_(prefers-reduced-motion:no-preference)]:group-hover:scale-[1.02]';

interface Props {
  gallery: ReturnType<typeof useProductCardGallery>;
  priority: boolean;
}

export function ProductCardGallery({ gallery, priority }: Props) {
  const [hero, ...extra] = gallery.sources;
  const { shown, loading, ready, failed, heroWaiting } = gallery.state;
  const count = gallery.sources.length;
  return (
    <>
      {(!hero || failed.includes(0) || heroWaiting) && (
        <div className="absolute inset-0 flex items-center justify-center bg-surface-grey">
          <ImageIcon className="size-8 text-ink-secondary" aria-hidden="true" />
        </div>
      )}
      {hero && !failed.includes(0) && (
        <img
          ref={gallery.heroElement}
          src={hero}
          alt=""
          className={cn(imageClass, (shown !== 0 || heroWaiting) && 'invisible')}
          loading={priority || heroWaiting ? 'eager' : 'lazy'}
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
      {gallery.hydrated && count > 1 && (
        <div className="pointer-events-none absolute inset-x-0 bottom-1 z-10 flex justify-center">
          <span role="status" className="sr-only">Фото {shown + 1} из {count}</span>
          <div
            aria-hidden="true"
            data-card-gallery-indicator
            className={cn(
              'flex gap-0.5 rounded-full bg-black/60 px-1 py-0.5 [@media(hover:none)]:opacity-100',
              gallery.photoHovered ? 'opacity-100' : 'opacity-0',
            )}
          >
            {gallery.sources.map((url, index) => (
              <span
                key={url}
                data-card-gallery-segment
                aria-current={index === shown ? true : undefined}
                className={cn('h-0.5 w-3 rounded-full', index === shown ? 'bg-white' : 'bg-white/40')}
              />
            ))}
          </div>
        </div>
      )}
    </>
  );
}
