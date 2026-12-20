import { useLayoutEffect, useRef } from 'react';
import { useLocation, useNavigationType } from 'react-router-dom';
import { isSheetHistoryEntry } from '../../components/ui/primitives/sheetHistory';

type Range = { from: number; to: number; signature: string };
type Anchor = { pathname: string; top: number; page?: number };
type Position = { y: number; anchor?: Anchor };
type Entry = { url: string; range?: Range; position?: Position };
type Location = ReturnType<typeof useLocation>;

const entries = new Map<string, Entry>();
const LIMIT = 40;
const links = '[data-product-shop] a[href]';
// Only the active POP entry is protected against the browser clamping the scroll
// to the height of a loading shell, including while its lazy route chunk arrives.
let protectedEntry: { key: string; url: string; cancelled: boolean } | undefined;

function protectedFor(key: string, url: string) {
  return protectedEntry?.key === key && protectedEntry.url === url ? protectedEntry : undefined;
}

export function readListingAnchorPage(key: string, url: string) {
  return read(key, url)?.position?.anchor?.page;
}

function read(key: string, url: string) {
  const entry = entries.get(key);
  return entry?.url === url ? entry : undefined;
}

function write(key: string, url: string, update: Omit<Partial<Entry>, 'url'>) {
  if (typeof window === 'undefined') return;
  const entry = { ...read(key, url), ...update, url };
  entries.delete(key);
  entries.set(key, entry);
  const oldest = entries.keys().next().value;
  if (entries.size > LIMIT && oldest !== undefined) entries.delete(oldest);
}

export function readListingRange(key: string, url: string) {
  return read(key, url)?.range;
}

export function writeListingRange(key: string, url: string, range: Range) {
  write(key, url, { range });
}

function urlOf({ pathname, search, hash }: Pick<Location, 'pathname' | 'search' | 'hash'>) {
  return pathname + search + hash;
}

function isListing(pathname: string) {
  return /^\/(?:search\/?$|(?:catalog|rooms)\/[^/])/.test(pathname);
}

function isProduct(pathname: string) {
  return /^\/product\/[^/]+\/?$/.test(pathname);
}

function isLocked() {
  return (
    isSheetHistoryEntry() ||
    document.documentElement.style.overflow === 'hidden' ||
    document.body.style.overflow === 'hidden' ||
    document.body.style.position === 'fixed'
  );
}

function listenForScrollIntent(callback: () => void) {
  const onIntent = () => {
    if (!isLocked()) callback();
  };
  const onKey = (event: KeyboardEvent) => {
    // Enter also opens mobile dialogs, which must not resume a pending page correction.
    if (/^(?:ArrowUp|ArrowDown|PageUp|PageDown|Home|End|Tab|Enter| )$/.test(event.key)) onIntent();
  };
  window.addEventListener('wheel', onIntent, { passive: true });
  window.addEventListener('touchmove', onIntent, { passive: true });
  window.addEventListener('pointerdown', onIntent, { passive: true });
  window.addEventListener('keydown', onKey, true);
  return () => {
    window.removeEventListener('wheel', onIntent);
    window.removeEventListener('touchmove', onIntent);
    window.removeEventListener('pointerdown', onIntent);
    window.removeEventListener('keydown', onKey, true);
  };
}

// The reviewed R04 cases delay real layout work up to 3 s. Leave room for
// delivering the resulting observer callback and animation frame, then stop.
const MAX_CORRECTION_WINDOW_MS = 3200;

function jump(top: number) {
  window.scrollTo({ top, left: 0, behavior: 'instant' });
}

function viewportBounds() {
  const header = document.querySelector('header.sticky')?.getBoundingClientRect();
  const bottomBar = document
    .querySelector('nav[aria-label="Нижнее меню"]')
    ?.getBoundingClientRect();
  return {
    top: header?.height && header.top <= 0 ? Math.max(0, header.bottom) : 0,
    bottom: bottomBar?.height ? bottomBar.top : window.innerHeight,
  };
}

function cardFor(link: HTMLAnchorElement) {
  // The title link's pseudo-element covers the card, but its DOM rect is only the title.
  return link.closest('[data-product-shop] > *') ?? link;
}

function anchorFrom(link: HTMLAnchorElement): Anchor | undefined {
  if (link.origin !== window.location.origin || !isProduct(link.pathname)) return;
  const card = cardFor(link);
  const { top, bottom } = card.getBoundingClientRect();
  const page = Number(card.getAttribute('data-listing-page'));
  if (top < window.innerHeight && bottom > 0) {
    return {
      pathname: link.pathname,
      top,
      page: Number.isSafeInteger(page) && page > 0 ? page : undefined,
    };
  }
}

function visibleAnchor() {
  // At scrollend only: avoid traversing the product list every frame.
  const { top, bottom } = viewportBounds();
  for (const link of document.querySelectorAll<HTMLAnchorElement>(links)) {
    const anchor = anchorFrom(link);
    if (anchor && anchor.top >= top && anchor.top < bottom) return anchor;
  }
}

export function useRouteHistoryScroll() {
  const location = useLocation();
  const navigationType = useNavigationType();
  const previous = useRef<Location | null>(null);
  const url = urlOf(location);
  const { key, pathname } = location;

  useLayoutEffect(() => {
    const prior = previous.current;
    previous.current = location;
    // Sheet history entries copy the same React Router key and URL.
    if (!prior || (prior.key === key && urlOf(prior) === url) || isSheetHistoryEntry()) return;
    protectedEntry =
      navigationType === 'POP' && read(key, url)?.position
        ? { key, url, cancelled: false }
        : undefined;
    if (navigationType === 'POP') return;
    const newSearch =
      /^\/search\/?$/.test(pathname) &&
      new URLSearchParams(prior.search).get('q') !== new URLSearchParams(location.search).get('q');
    if (!location.hash && (prior.pathname !== pathname || newSearch) && !isLocked()) jump(0);
  }, [location, navigationType, key, url, pathname]);

  useLayoutEffect(() => {
    const listing = isListing(pathname);
    if (!listing && !isProduct(pathname)) return;
    const save = (anchor?: Anchor) => {
      if (
        !isLocked() &&
        urlOf(window.location) === url &&
        (window.history.state?.key ?? 'default') === key
      ) {
        write(key, url, { position: { y: window.scrollY, anchor } });
      }
    };
    const canCapture = () => {
      const restore = protectedFor(key, url);
      return !restore || restore.cancelled;
    };
    const onScroll = () => {
      if (canCapture()) save();
    };
    const onScrollEnd = () => {
      if (canCapture()) save(listing ? visibleAnchor() : undefined);
    };
    const stopListening = listenForScrollIntent(() => {
      const restore = protectedFor(key, url);
      if (restore) restore.cancelled = true;
    });
    const onClick = (event: MouseEvent) => {
      if (
        event.button !== 0 ||
        event.metaKey ||
        event.altKey ||
        event.ctrlKey ||
        event.shiftKey ||
        !(event.target instanceof Element)
      )
        return;
      const link = event.target.closest<HTMLAnchorElement>(links);
      if (link && (!link.target || link.target === '_self') && isProduct(link.pathname)) {
        const selected = anchorFrom(link);
        if (selected) save(selected);
      }
    };

    window.addEventListener('scroll', onScroll, { passive: true });
    window.addEventListener('scrollend', onScrollEnd);
    if (listing) document.addEventListener('click', onClick, true);
    return () => {
      stopListening();
      window.removeEventListener('scroll', onScroll);
      window.removeEventListener('scrollend', onScrollEnd);
      if (listing) document.removeEventListener('click', onClick, true);
    };
  }, [key, pathname, url]);
}

export function useListingScrollRestoration(
  ready: boolean,
  route: 'listing' | 'product' = 'listing',
) {
  const location = useLocation();
  const navigationType = useNavigationType();
  const { key } = location;
  const url = urlOf(location);
  // Capture before the browser or a loading shell dispatches scroll for the returning entry.
  const pendingRef = useRef<{
    key: string;
    url: string;
    position?: Position;
    done: boolean;
    deadline?: number;
    remainingCorrections: number;
  } | null>(null);
  if (pendingRef.current?.key !== key || pendingRef.current.url !== url) {
    pendingRef.current = {
      key,
      url,
      position:
        navigationType === 'POP' &&
        (route === 'product' ? isProduct(location.pathname) : isListing(location.pathname))
          ? read(key, url)?.position
          : undefined,
      done: false,
      remainingCorrections: 16,
    };
  }
  const pending = pendingRef.current;

  useLayoutEffect(() => {
    const position = pending.position;
    if (!ready || !position || pending.done) return;
    pending.deadline ??= performance.now() + MAX_CORRECTION_WINDOW_MS;
    let frame = 0;
    let marked = false;
    let disposed = false;
    const anchor = position.anchor;
    let anchorLink: HTMLAnchorElement | undefined;
    const restore = () => {
      frame = 0;
      if (
        protectedFor(key, url)?.cancelled ||
        urlOf(window.location) !== url ||
        performance.now() >= (pending.deadline ?? 0)
      ) {
        finish();
        return;
      }
      if (!isLocked()) {
        if (anchor && !anchorLink?.isConnected) {
          anchorLink = Array.from(document.querySelectorAll<HTMLAnchorElement>(links)).find(
            (link) => link.origin === window.location.origin && link.pathname === anchor.pathname,
          );
        }
        let target = position.y;
        if (anchorLink && anchor) {
          const card = cardFor(anchorLink).getBoundingClientRect();
          const viewport = viewportBounds();
          // Keep the relative top, except where fixed chrome would hide the card.
          const visible = Math.min(32, card.height, Math.max(0, viewport.bottom - viewport.top));
          const desired = Math.min(
            Math.max(anchor.top, viewport.top + visible - card.height),
            viewport.bottom - visible,
          );
          target = window.scrollY + card.top - desired;
        }
        const max = Math.max(0, document.documentElement.scrollHeight - window.innerHeight);
        const scroll = Math.min(max, Math.max(0, target));
        if (Math.abs(window.scrollY - scroll) > 1) {
          jump(scroll);
          if (--pending.remainingCorrections === 0) finish();
        }
        if (!marked) {
          performance.mark('a06:restored');
          marked = true;
        }
      }
    };
    const schedule = () => {
      if (!frame && !pending.done) frame = requestAnimationFrame(restore);
    };
    // Observe real geometry/content changes after the route is ready. This does
    // not poll for stability or guess how long facets, fonts or images may take.
    const shell = document.querySelector('.page-transition-wrapper') ?? document.body;
    const resize = typeof ResizeObserver === 'undefined' ? undefined : new ResizeObserver(schedule);
    resize?.observe(shell);
    const mutations = new MutationObserver(schedule);
    mutations.observe(shell, { childList: true, subtree: true });
    window.addEventListener('resize', schedule);
    window.addEventListener('load', schedule, true);
    document.fonts?.addEventListener('loadingdone', schedule);
    document.fonts?.addEventListener('loadingerror', schedule);
    const stopListening = listenForScrollIntent(finish);
    const expiry = window.setTimeout(finish, Math.max(0, pending.deadline - performance.now()));
    function finish() {
      pending.done = true;
      if (protectedFor(key, url)) protectedEntry = undefined;
      dispose();
    }
    function dispose() {
      if (disposed) return;
      disposed = true;
      window.clearTimeout(expiry);
      stopListening();
      if (frame) cancelAnimationFrame(frame);
      resize?.disconnect();
      mutations.disconnect();
      window.removeEventListener('resize', schedule);
      window.removeEventListener('load', schedule, true);
      document.fonts?.removeEventListener('loadingdone', schedule);
      document.fonts?.removeEventListener('loadingerror', schedule);
    }
    schedule();
    return dispose;
  }, [key, pending, ready, url]);
}
