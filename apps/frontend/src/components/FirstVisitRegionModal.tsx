import { useCallback, useEffect, useRef, useState } from 'react';
import { MapPin, X } from 'lucide-react';
import { useRegion } from '@/hooks/useRegion';
import { api, type CustomerLocality, type ShippingLocation } from '../lib/api';
import { STOREFRONT_CONTAINER } from '../lib/layout';
import { cn } from '../lib/cn';

const ATTEMPT_KEY = 'customer_locality_initial_attempt';
const LEGACY_KEY = 'region_first_visit_modal_shown';
const GEO_LIMIT = 8000;
const LOOKUP_LIMIT = 5000;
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

// Mark BEFORE invoking the browser. StrictMode's discarded effect never reaches this timer.
function beginAttempt(): 'geo' | 'default' | null {
  try {
    if (localStorage.getItem(ATTEMPT_KEY)) return null;
    const legacy = localStorage.getItem(LEGACY_KEY);
    localStorage.setItem(ATTEMPT_KEY, '1');
    // Existing visitors who dismissed the old prompt should not receive another permission prompt.
    return legacy ? null : 'geo';
  } catch {
    // With no durable storage, don't request a permission repeatedly on reload.
    try {
      if (sessionStorage.getItem(ATTEMPT_KEY)) return null;
      sessionStorage.setItem(ATTEMPT_KEY, '1');
      return 'default';
    } catch { return 'default'; }
  }
}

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

/** Initial city hint in the existing header. No overlay, scroll lock, autofocus or modal. */
export default function FirstVisitRegionModal({ pathname, paused = false, onChoose }: Props) {
  const { locality, region, locationReady, selectLocality } = useRegion();
  const [notice, setNotice] = useState<{ city: string | null } | null>(null);
  const noticeVisible = useRef(false);
  const hideNotice = useCallback(() => { noticeVisible.current = false; setNotice(null); }, []);
  const attempted = useRef(false);
  const previousPath = useRef(pathname);
  const isSensitive = /^\/(?:cart|checkout|account|payment|order)(?:\/|$)/.test(pathname);

  useEffect(() => {
    if (!locationReady || locality || region || priorChoice() || attempted.current || paused || isSensitive) return;
    const controller = new AbortController();
    const abort = () => controller.abort();
    const timer = setTimeout(() => {
      attempted.current = true;
      const mode = beginAttempt();
      if (!mode) return;
      // Any deliberate interaction or location selection invalidates the background proposal.
      // In particular, never alter active purchase/cart contexts after the visitor starts using them.
      document.addEventListener('pointerdown', abort, true);
      document.addEventListener('keydown', abort, true);
      window.addEventListener('region-changed', abort);
      window.addEventListener('storage', abort);
      void resolveDestination(mode, controller.signal).then(result => {
        if (controller.signal.aborted || priorChoice()) return;
        if (result) selectLocality(result.data, result.shippingLocation);
        noticeVisible.current = true;
        setNotice({ city: result?.data.name ?? null });
      }).finally(() => {
        document.removeEventListener('pointerdown', abort, true);
        document.removeEventListener('keydown', abort, true);
        window.removeEventListener('region-changed', abort);
        window.removeEventListener('storage', abort);
      });
    }, 0);
    return () => { clearTimeout(timer); abort(); };
  }, [locationReady, locality, region, selectLocality, pathname, paused, isSensitive]);

  useEffect(() => {
    if (paused || isSensitive || previousPath.current !== pathname) hideNotice();
    previousPath.current = pathname;
  }, [pathname, paused, isSensitive, hideNotice]);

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

  if (!notice || paused || isSensitive) return null;
  return (
    <div className="border-b border-gray-200 bg-surface-grey text-ink">
      <div className={cn(STOREFRONT_CONTAINER, 'flex min-h-9 items-center gap-2 py-1 text-xs sm:text-sm')}>
        <MapPin aria-hidden="true" className="size-4 shrink-0" />
        <p role="status" className="min-w-0 flex-1 break-words [overflow-wrap:anywhere]">
          {notice.city ? <>Ваш город: <strong>{notice.city}</strong></> : 'Город не определён'}
        </p>
        <button type="button" className="min-h-8 shrink-0 font-medium underline underline-offset-2" onClick={() => { hideNotice(); onChoose(); }}>
          {notice.city ? 'Изменить' : 'Выбрать город'}
        </button>
        <button type="button" aria-label="Закрыть подсказку о городе" className="flex size-8 shrink-0 items-center justify-center rounded-full hover:bg-gray-200" onClick={hideNotice}><X aria-hidden="true" className="size-4" /></button>
      </div>
    </div>
  );
}
