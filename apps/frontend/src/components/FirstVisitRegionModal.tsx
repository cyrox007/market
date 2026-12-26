import { useCallback, useEffect, useRef, useState, useSyncExternalStore } from 'react';
import { MapPin, X } from 'lucide-react';
import { useRegion } from '@/hooks/useRegion';
import { api, type CustomerLocality, type ShippingLocation } from '../lib/api';
import { STOREFRONT_CONTAINER } from '../lib/layout';
import { cn } from '../lib/cn';
import { transitionMs, usePresence } from './ui/primitives/usePresence';
import { isLocalityCommerceHeld, localityCommerceRevision, subscribeLocalityCommerce } from '../lib/locality-commerce';

const ATTEMPT_KEY = 'customer_locality_initial_attempt';
const LEGACY_KEY = 'region_first_visit_modal_shown';
const GEO_LIMIT = 8000;
const LOOKUP_LIMIT = 5000;
const NOTICE_MS = 6000;
const NOTICE_MOTION = { enterMs: 200, leaveMs: 200 };
const LOCALITY_ID = /^(?:\d{13}|[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})$/i;
const normalize = (value: string) => value.trim().toLocaleLowerCase('ru');

type Destination = { data: CustomerLocality; shippingLocation: ShippingLocation | null };

// A saved explicit choice must win even before the provider has restored its legacy region.
function priorChoice() {
  try {
    const saved = JSON.parse(localStorage.getItem('customer_locality') || 'null');
    const region = JSON.parse(localStorage.getItem('selected_region_data') || 'null');
    return Boolean(saved?.locality?.externalId && saved.locality.name || region?.id || localStorage.getItem('selected_region_id'));
  } catch { return false; }
}

// A native prompt is at most once. Interrupted attempts stay pending: resume the
// existing default lookup without requesting permission a second time (even after reload).
// Old `1` markers did not distinguish completed from interrupted, so safely resume default.
function beginAttempt(): 'geo' | 'default' | null {
  try {
    const previous = localStorage.getItem(ATTEMPT_KEY);
    if (previous === 'complete' || localStorage.getItem(LEGACY_KEY)) return null;
    localStorage.setItem(ATTEMPT_KEY, 'pending');
    return previous ? 'default' : 'geo';
  } catch {
    // With no durable storage, don't request a permission repeatedly on reload.
    try {
      if (sessionStorage.getItem(ATTEMPT_KEY) === 'complete') return null;
      sessionStorage.setItem(ATTEMPT_KEY, 'pending');
    } catch { /* No persistent storage; one default lookup per mount. */ }
    return 'default';
  }
}

function completeAttempt() {
  try { localStorage.setItem(ATTEMPT_KEY, 'complete'); }
  catch { try { sessionStorage.setItem(ATTEMPT_KEY, 'complete'); } catch { /* Storage disabled. */ } }
}

const isSensitivePath = (path: string) => /^\/(?:cart|checkout|account|payment|orders?|login|register|forgot-password|reset-password|verify-email|offer)(?:\/|$)/.test(path);
const selectionKeys = new Set(['customer_locality', 'selected_region_id', 'selected_region_data']);

/** A bounded attempt even if the native permission dialogue or device never responds. */
function browserPosition(signal: AbortSignal): Promise<GeolocationPosition | null> {
  return new Promise(resolve => {
    let done = false;
    const finish = (position: GeolocationPosition | null) => {
      if (done) return;
      done = true;
      clearTimeout(timer);
      signal.removeEventListener('abort', stop);
      resolve(position);
    };
    const stop = () => finish(null);
    const timer = setTimeout(stop, GEO_LIMIT);
    signal.addEventListener('abort', stop, { once: true });
    if (signal.aborted || window.isSecureContext === false || !navigator.geolocation) { stop(); return; }
    void (async () => {
      try {
        const permission = await navigator.permissions?.query({ name: 'geolocation' });
        if (permission?.state === 'denied') { stop(); return; }
      } catch { /* Older browsers use their normal native consent dialogue. */ }
      if (done || signal.aborted) return;
      try {
        navigator.geolocation.getCurrentPosition(finish, stop, { enableHighAccuracy: false, timeout: GEO_LIMIT, maximumAge: 300000 });
      } catch { stop(); }
    })();
  });
}

function boundedLookup<T>(parent: AbortSignal, action: (signal: AbortSignal) => Promise<T>): Promise<T | null> {
  if (parent.aborted) return Promise.resolve(null);
  return new Promise(resolve => {
    const controller = new AbortController();
    let done = false;
    const finish = (value: T | null) => {
      if (done) return;
      done = true;
      clearTimeout(timer);
      parent.removeEventListener('abort', stop);
      controller.abort();
      resolve(value);
    };
    const stop = () => finish(null);
    const timer = setTimeout(stop, LOOKUP_LIMIT);
    parent.addEventListener('abort', stop, { once: true });
    Promise.resolve().then(() => controller.signal.aborted ? null : action(controller.signal)).then(finish, stop);
  });
}

async function confirmed(candidate: CustomerLocality | undefined, signal: AbortSignal) {
  if (signal.aborted || !candidate || !LOCALITY_ID.test(candidate.externalId)) return null;
  const result = await api.localities.get(candidate.externalId, signal);
  return result.data.externalId === candidate.externalId && result.shippingLocation?.id && result.data.name ? result : null;
}

async function resolveDestination(mode: 'geo' | 'default', signal: AbortSignal): Promise<Destination | null> {
  if (mode === 'geo') {
    const position = await browserPosition(signal);
    if (position && !signal.aborted) {
      const detected = await boundedLookup(signal, async lookupSignal => {
        const { latitude, longitude } = position.coords;
        if (!Number.isFinite(latitude) || !Number.isFinite(longitude)) return null;
        const response = await api.localities.detect(latitude, longitude, lookupSignal);
        // The directory already ranks and bounds nearby results. Do not select a different
        // (potentially remote) supported city when the nearest itself is unsupported.
        return confirmed(response.data[0], lookupSignal);
      });
      if (detected) return detected;
    }
  }
  return boundedLookup(signal, async lookupSignal => {
    const response = await api.localities.search('Липецк', lookupSignal);
    const matches = response.data.filter(item => normalize(item.name) === 'липецк' && LOCALITY_ID.test(item.externalId));
    // No guessed warehouse ID or fuzzy city name; resolver must confirm a live destination.
    if (matches.length !== 1) return null;
    const result = await confirmed(matches[0], lookupSignal);
    return result && normalize(result.data.name) === 'липецк' ? result : null;
  });
}

interface Props { pathname: string; paused?: boolean; onChoose: () => void }

/** Initial city toast anchored to the existing sticky header. No layout shift, modal, scroll lock or autofocus. */
export default function FirstVisitRegionModal({ pathname, paused = false, onChoose }: Props) {
  const { locality, region, locationReady, selectLocality } = useRegion();
  const [notice, setNotice] = useState<{ city: string | null } | null>(null);
  const [noticeOpen, setNoticeOpen] = useState(false);
  const [hovered, setHovered] = useState(false);
  const [focused, setFocused] = useState(false);
  const remaining = useRef(NOTICE_MS);
  const noticeVisible = useRef(false);
  const hideNotice = useCallback(() => { noticeVisible.current = false; setNoticeOpen(false); }, []);
  const finished = useRef(false);
  const isSensitive = isSensitivePath(pathname);
  const commerceRevision = useSyncExternalStore(subscribeLocalityCommerce, localityCommerceRevision, () => 0);
  const eligible = useRef(false);
  eligible.current = locationReady && !locality && !region && !paused && !isSensitive;

  useEffect(() => {
    if (!eligible.current || priorChoice() || finished.current || isLocalityCommerceHeld()) return;
    const controller = new AbortController();
    const abort = () => controller.abort();
    const offCommerce = subscribeLocalityCommerce(() => { if (isLocalityCommerceHeld()) abort(); });
    const storageChanged = (event: StorageEvent) => {
      if ((event.key === null || selectionKeys.has(event.key)) && priorChoice()) abort();
    };
    window.addEventListener('region-changed', abort);
    window.addEventListener('storage', storageChanged);
    const timer = setTimeout(() => {
      if (controller.signal.aborted || !eligible.current || isLocalityCommerceHeld() || isSensitivePath(window.location.pathname) || priorChoice()) return;
      const mode = beginAttempt();
      if (!mode) return;
      void resolveDestination(mode, controller.signal).then(result => {
        if (controller.signal.aborted || !eligible.current || isLocalityCommerceHeld() || isSensitivePath(window.location.pathname) || priorChoice()) return;
        finished.current = true;
        completeAttempt();
        if (result) selectLocality(result.data, result.shippingLocation);
        noticeVisible.current = true;
        remaining.current = NOTICE_MS;
        setNotice({ city: result?.data.name ?? null });
        setNoticeOpen(true);
      });
    }, 0);
    return () => {
      clearTimeout(timer);
      abort();
      offCommerce();
      window.removeEventListener('region-changed', abort);
      window.removeEventListener('storage', storageChanged);
    };
    // Do not depend on pathname itself: ordinary storefront navigation is safe.
  }, [locationReady, locality, region, selectLocality, paused, isSensitive, commerceRevision]);

  useEffect(() => {
    if (paused || isSensitive || isLocalityCommerceHeld()) hideNotice();
  }, [paused, isSensitive, commerceRevision, hideNotice]);

  const open = noticeOpen && !paused && !isSensitive;
  const { rendered, shown, leaving } = usePresence(open, NOTICE_MOTION.leaveMs);
  useEffect(() => {
    if (!open || !shown || hovered || focused) return;
    const started = Date.now();
    const timer = setTimeout(hideNotice, remaining.current);
    return () => {
      clearTimeout(timer);
      remaining.current = Math.max(0, remaining.current - (Date.now() - started));
    };
  }, [open, shown, hovered, focused, hideNotice]);

  // Install before any async notice appears so Escape also closes the first
  // painted frame; own selectLocality emits region-changed before setNotice.
  useEffect(() => {
    const close = (event: KeyboardEvent) => {
      if (event.key === 'Escape' && noticeVisible.current && !document.querySelector('[aria-modal="true"]')) hideNotice();
    };
    const changed = () => { if (noticeVisible.current) hideNotice(); };
    document.addEventListener('keydown', close);
    window.addEventListener('region-changed', changed);
    return () => { document.removeEventListener('keydown', close); window.removeEventListener('region-changed', changed); };
  }, [hideNotice]);

  if (!notice || !rendered) return null;
  return (
    <div className="pointer-events-none absolute inset-x-0 top-full z-40" aria-hidden={!open} inert={!open}>
      <div className={cn(STOREFRONT_CONTAINER, 'flex justify-start pt-2')}>
        <div
          data-city-notice=""
          className={cn('flex w-fit max-w-full items-center gap-2 rounded-card border border-surface-border bg-surface px-3 py-2 text-xs text-ink shadow-card sm:text-sm',
            'transition-[opacity,transform] motion-reduce:transition-none ease-out',
            shown ? 'translate-y-0 opacity-100' : '-translate-y-2 opacity-0',
            open ? 'pointer-events-auto' : 'pointer-events-none')}
          style={transitionMs(NOTICE_MOTION, leaving)}
          onMouseEnter={() => setHovered(true)}
          onMouseLeave={() => setHovered(false)}
          onFocusCapture={() => setFocused(true)}
          onBlurCapture={event => { if (!event.currentTarget.contains(event.relatedTarget)) setFocused(false); }}
        >
          <MapPin aria-hidden="true" className="size-4 shrink-0 text-ink-secondary" />
          <p role="status" aria-live="polite" className="min-w-0 flex-1 break-words [overflow-wrap:anywhere]">
            {notice.city ? <>Ваш город: <strong>{notice.city}</strong></> : 'Город не определён'}
          </p>
          <button type="button" className="min-h-8 shrink-0 font-medium underline underline-offset-2" onClick={() => { hideNotice(); onChoose(); }}>
            {notice.city ? 'Изменить' : 'Выбрать город'}
          </button>
          <button type="button" aria-label="Закрыть подсказку о городе" className="flex size-8 shrink-0 items-center justify-center rounded-full hover:bg-gray-200" onClick={hideNotice}><X aria-hidden="true" className="size-4" /></button>
        </div>
      </div>
    </div>
  );
}
