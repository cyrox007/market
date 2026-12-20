import { useLayoutEffect, useRef } from 'react';
import { useLocation, useNavigationType } from 'react-router-dom';
import { isSheetHistoryEntry } from '../../components/ui/primitives/sheetHistory';

type Range = { from: number; to: number; signature: string };
type Anchor = { pathname: string; top: number };
type Position = { y: number; anchor?: Anchor };
type Entry = { url: string; range?: Range; position?: Position };
type Location = ReturnType<typeof useLocation>;

const entries = new Map<string, Entry>();
const LIMIT = 40;
const links = '[data-product-shop] a[href]';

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
  const { top, bottom } = cardFor(link).getBoundingClientRect();
  if (top < window.innerHeight && bottom > 0) return { pathname: link.pathname, top };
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
    if (navigationType === 'POP') {
      // Listing restores after its data is ready, not from a pending route shell.
      const saved = isProduct(pathname) ? read(key, url)?.position : undefined;
      if (saved && !isLocked()) jump(saved.y);
      return;
    }
    const newSearch =
      /^\/search\/?$/.test(pathname) &&
      new URLSearchParams(prior.search).get('q') !== new URLSearchParams(location.search).get('q');
    if (!location.hash && (prior.pathname !== pathname || newSearch) && !isLocked()) jump(0);
  }, [location, navigationType, key, url, pathname]);

  useLayoutEffect(() => {
    const listing = isListing(pathname);
    if (!listing && !isProduct(pathname)) return;
    const save = (anchor?: Anchor) => {
      if (!isLocked() && urlOf(window.location) === url) {
        write(key, url, { position: { y: window.scrollY, anchor } });
      }
    };
    const onScroll = () => save();
    const onScrollEnd = () => save(listing ? visibleAnchor() : undefined);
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
      window.removeEventListener('scroll', onScroll);
      window.removeEventListener('scrollend', onScrollEnd);
      if (listing) document.removeEventListener('click', onClick, true);
    };
  }, [key, pathname, url]);
}

export function useListingScrollRestoration(ready: boolean) {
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
  } | null>(null);
  if (pendingRef.current?.key !== key || pendingRef.current.url !== url) {
    pendingRef.current = {
      key,
      url,
      position: navigationType === 'POP' ? read(key, url)?.position : undefined,
      done: false,
    };
  }
  const pending = pendingRef.current;

  useLayoutEffect(() => {
    if (!pending.position || pending.done) return;
    const stop = () => {
      pending.done = true;
    };
    const onKey = (event: KeyboardEvent) => {
      if (/^(?:ArrowUp|ArrowDown|PageUp|PageDown|Home|End| )$/.test(event.key)) stop();
    };
    window.addEventListener('wheel', stop, { passive: true });
    window.addEventListener('touchmove', stop, { passive: true });
    window.addEventListener('pointerdown', stop, { passive: true });
    window.addEventListener('keydown', onKey);
    return () => {
      window.removeEventListener('wheel', stop);
      window.removeEventListener('touchmove', stop);
      window.removeEventListener('pointerdown', stop);
      window.removeEventListener('keydown', onKey);
    };
  }, [pending]);

  useLayoutEffect(() => {
    const position = pending.position;
    if (!ready || !position || pending.done) return;
    let frame = 0;
    let marked = false;
    let stableFrames = 0;
    const deadline = performance.now() + 750;
    const anchor = position.anchor;
    let anchorLink: HTMLAnchorElement | undefined;
    const restore = () => {
      if (pending.done || urlOf(window.location) !== url) return;
      if (performance.now() > deadline) {
        pending.done = true;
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
          stableFrames = 0;
        } else {
          stableFrames++;
        }
        if (!marked) {
          performance.mark('a06:restored');
          marked = true;
        }
        if (stableFrames >= 2) {
          pending.done = true;
          return;
        }
      }
      frame = requestAnimationFrame(restore);
    };
    frame = requestAnimationFrame(restore);
    return () => cancelAnimationFrame(frame);
  }, [pending, ready, url]);
}
