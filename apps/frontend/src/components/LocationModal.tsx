import { useEffect, useRef, useState } from 'react';
import { LoaderCircle, Search, X } from 'lucide-react';
import { useRegion } from '../hooks/useRegion';
import { api, type CustomerLocality, type DirectoryRegion } from '../lib/api';

interface LocationModalProps { isOpen: boolean; onClose: () => void; isFirstVisit?: boolean }

const LOCALITY_LIMIT = 50;
const SPINNER = 'size-4 shrink-0 motion-safe:animate-spin';
function normalizeSearch(value: string) {
  const query = value.trim();
  if (!/^[a-z[\];',.`\s-]+$/i.test(query)) return query;
  const latin = "qwertyuiop[]asdfghjkl;'zxcvbnm,.`";
  const cyrillic = 'йцукенгшщзхъфывапролджэячсмитьбюё';
  return Array.from(query.toLowerCase(), (char) => cyrillic[latin.indexOf(char)] ?? char).join('');
}

export default function LocationModal({ isOpen, onClose, isFirstVisit = false }: LocationModalProps) {
  const { locality, selectLocality } = useRegion();
  const [regions, setRegions] = useState<DirectoryRegion[]>([]);
  const [regionsFailed, setRegionsFailed] = useState(false);
  const [regionsAttempt, setRegionsAttempt] = useState(0);
  const [region, setRegion] = useState<DirectoryRegion | null>(null);
  const [regionFilter, setRegionFilter] = useState('');
  const [query, setQuery] = useState('');
  const [results, setResults] = useState<CustomerLocality[]>([]);
  const [candidates, setCandidates] = useState<CustomerLocality[]>([]);
  const [searching, setSearching] = useState(false);
  const [detecting, setDetecting] = useState(false);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const [geoMessage, setGeoMessage] = useState('');
  const [geoWait, setGeoWait] = useState(0);
  const [searchWait, setSearchWait] = useState(0);
  const searchPaused = searchWait > 0;
  useEffect(() => {
    if (!geoWait && !searchWait) return;
    const timer = setInterval(() => {
      setGeoWait((value) => Math.max(0, value - 1));
      setSearchWait((value) => Math.max(0, value - 1));
    }, 1000);
    return () => clearInterval(timer);
  }, [geoWait, searchWait]);
  const geoRequest = useRef<AbortController | null>(null);
  const autoAttempted = useRef(false);
  const active = useRef(false);
  const closeHandler = useRef(onClose);
  useEffect(() => { closeHandler.current = onClose; }, [onClose]);

  function detect() {
    if (geoWait || detecting) return;
    if (window.isSecureContext === false) {
      setGeoMessage('Для геолокации откройте сайт по HTTPS или выберите город вручную.');
      return;
    }
    const geolocation = navigator.geolocation;
    if (!geolocation) {
      setGeoMessage('Браузер не поддерживает геолокацию. Используйте поиск.');
      return;
    }
    geoRequest.current?.abort();
    const controller = new AbortController();
    geoRequest.current = controller;
    setDetecting(true);
    setCandidates([]);
    setGeoMessage('Получаем координаты браузера…');
    async function onPosition({ coords }: GeolocationPosition) {
      if (controller.signal.aborted) return;
      setGeoMessage('Координаты получены. Ищем ближайшие населённые пункты…');
      try {
        const response = await api.localities.detect(coords.latitude, coords.longitude, controller.signal);
        if (controller.signal.aborted) return;
        setCandidates(response.data);
        setGeoMessage(response.data.length ? 'Ближайшие населённые пункты. Подтвердите ваш:' : 'Координаты получены, но населённый пункт не найден. Используйте поиск.');
      } catch (failure) {
        if (controller.signal.aborted) return;
        const problem = failure as { status?: number; retryAfter?: number };
        if (problem.status === 429) {
          setGeoWait(problem.retryAfter || 60);
          setGeoMessage('Координаты получены. Слишком частые попытки определения — подождите или используйте поиск.');
        } else setGeoMessage('Координаты получены, но справочник недоступен. Попробуйте позже или используйте поиск.');
      } finally {
        if (!controller.signal.aborted) setDetecting(false);
      }
    }

    function requestPosition(retry = false) {
      geolocation.getCurrentPosition(onPosition, (failure) => {
        if (controller.signal.aborted) return;
        if (!retry && (failure.code === 2 || failure.code === 3)) {
          setGeoMessage('Координаты пока недоступны. Пробуем ещё раз…');
          requestPosition(true);
          return;
        }

        setDetecting(false);
        if (failure.code === 1) {
          setGeoMessage('Доступ к геолокации запрещён. Разрешите его в браузере или выберите город вручную.');
        } else if (failure.code === 3) {
          setGeoMessage('Браузер не успел определить местоположение. Повторите попытку или выберите город вручную.');
        } else {
          setGeoMessage('Браузер не смог определить местоположение. Проверьте службы геолокации устройства или выберите город вручную.');
        }
      }, { enableHighAccuracy: retry, timeout: retry ? 15000 : 10000, maximumAge: 300000 });
    }

    requestPosition();
  }

  useEffect(() => {
    active.current = isOpen;
    if (!isOpen) return;
    setDetecting(false);
    setGeoMessage('');
    setCandidates([]);
    const previous = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    const escape = (event: KeyboardEvent) => { if (event.key === 'Escape') closeHandler.current(); };
    window.addEventListener('keydown', escape);
    return () => {
      active.current = false;
      document.body.style.overflow = previous;
      window.removeEventListener('keydown', escape);
      geoRequest.current?.abort();
    };
  }, [isOpen]);

  useEffect(() => {
    if (!isOpen || regions.length) return;
    const controller = new AbortController();
    setRegionsFailed(false);
    api.addressDirectory.regions(controller.signal).then((response) => {
      if (controller.signal.aborted) return;
      const list = [...response.data].sort((a, b) => a.name.localeCompare(b.name, 'ru'));
      setRegions(list);
    }).catch(() => { if (!controller.signal.aborted) setRegionsFailed(true); });
    return () => controller.abort();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [isOpen, regionsAttempt]);

  useEffect(() => {
    if (!isOpen || !isFirstVisit || locality || autoAttempted.current) return;
    const timer = setTimeout(() => { autoAttempted.current = true; void detect(); }, 0);
    return () => clearTimeout(timer);
    // One automatic attempt; explicit button allows retries.
  }, [isOpen, isFirstVisit, locality]);

  const searchQuery = normalizeSearch(query);
  const hasSearch = searchQuery.length >= 2;

  useEffect(() => {
    if (!isOpen) return;
    setResults([]);
    setError('');
    if (!hasSearch || searchPaused) { setSearching(false); return; }
    const controller = new AbortController();
    setSearching(true);
    const timer = setTimeout(async () => {
      try {
        const response = await api.addressDirectory.localities(
          { parentExternalId: region?.externalId, q: searchQuery, limit: LOCALITY_LIMIT },
          controller.signal,
        );
        if (!controller.signal.aborted) setResults(response.data.filter((item) => /^(?:\d{13}|[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})$/i.test(item.externalId)));
      } catch (failure) {
        if (controller.signal.aborted) return;
        const problem = failure as { status?: number; retryAfter?: number };
        if (problem.status === 429) setSearchWait(problem.retryAfter || 60);
        else setError('Не удалось загрузить населённые пункты. Измените запрос или попробуйте позже.');
      } finally {
        if (!controller.signal.aborted) setSearching(false);
      }
    }, 400);
    return () => { clearTimeout(timer); controller.abort(); };
  }, [isOpen, region, searchQuery, hasSearch, searchPaused]);

  async function choose(item: CustomerLocality) {
    if (saving || searchPaused) return;
    setSaving(true);
    setError('');
    try {
      const response = await api.localities.get(item.externalId);
      if (!active.current) return;
      selectLocality(response.data, response.shippingLocation);
      onClose();
    } catch (failure) {
      if (!active.current) return;
      const problem = failure as { status?: number; retryAfter?: number };
      if (problem.status === 429) {
        setSearchWait(problem.retryAfter || 60);
        setError('Слишком частые запросы. Дождитесь окончания паузы и подтвердите выбор ещё раз.');
      } else setError('Не удалось подтвердить населённый пункт в справочнике. Выбор не изменён.');
    } finally { setSaving(false); }
  }

  if (!isOpen) return null;
  const rows = hasSearch ? results : candidates;
  const filter = normalizeSearch(regionFilter).toLocaleLowerCase('ru');
  const shownRegions = filter
    ? regions.filter((r) => r.label.toLocaleLowerCase('ru').includes(filter))
    : regions;
  const chooseRegion = (next: DirectoryRegion | null) => {
    setRegion(next);
    setRegionFilter('');
  };
  const detectLabel = locality ? 'Определить заново' : 'Определить моё местоположение';
  const detectStateLabel = geoWait ? `Повторить через ${geoWait} с` : detecting ? 'Определяем…' : detectLabel;
  return (
    <div className="fixed inset-0 z-[100] flex items-start justify-center bg-black/50 px-4 pb-4 pt-[clamp(0.5rem,5dvh,3rem)]" onClick={onClose}>
      <div role="dialog" aria-modal="true" aria-labelledby="locality-title" className="relative max-h-[calc(100dvh-clamp(0.5rem,5dvh,3rem)-1rem)] w-full max-w-2xl overflow-y-auto overscroll-contain rounded-2xl bg-white p-4 scroll-thin sm:p-8" onClick={(event) => event.stopPropagation()}>
        <button type="button" aria-label="Закрыть" onClick={onClose} className="absolute right-4 top-4 text-gray-400 sm:right-6 sm:top-6"><X /></button>
        <h2 id="locality-title" className="mb-2 pr-8 text-2xl font-bold">Выберите город доставки</h2>
        <p className="mb-4 text-sm text-gray-600">Введите название населённого пункта. Регион можно выбрать для уточнения.</p>
        <div className="relative mb-3">
          <Search className="absolute left-3 top-3 text-gray-400" size={20} />
          <input aria-label="Населённый пункт" value={query} onChange={(event) => setQuery(event.target.value)} placeholder="Город, посёлок или село…" className="w-full rounded-lg border border-gray-300 py-3 pl-10 pr-4 text-sm" autoFocus />
        </div>
        <div className="mb-3 grid grid-cols-1 items-start gap-2 min-[375px]:grid-cols-[minmax(0,1fr)_auto] sm:gap-3">
          <button type="button" disabled={detecting || saving || geoWait > 0} onClick={() => void detect()} className="grid min-w-0 max-w-full items-start justify-self-start rounded-lg border border-gray-300 px-2 py-2 text-sm disabled:opacity-50 sm:px-4">
            <span aria-hidden="true" className="invisible min-w-0 break-words [grid-area:1/1]">{detectLabel}</span>
            <span className="flex min-w-0 items-center gap-1 break-words text-left [grid-area:1/1]">
              {detecting && <LoaderCircle aria-hidden="true" className={SPINNER} />}
              {detectStateLabel}
            </span>
          </button>
          <button type="button" onClick={onClose} className="justify-self-start px-1 py-2 text-sm text-gray-500">Выбрать позже</button>
        </div>
        {locality && <p className="mb-3 break-words border-t pt-3 text-sm text-gray-600 [overflow-wrap:anywhere]">Текущий выбор: {locality.label || locality.name}</p>}
        <p role="status" className={`break-words text-sm text-gray-600 ${isFirstVisit || geoMessage ? 'mb-3 min-h-[3lh] sm:min-h-[2lh]' : ''}`}>{geoMessage}</p>
        {regionsFailed ? (
          <p role="alert" className="rounded-lg bg-red-50 p-3 text-sm text-red-600">
            Не удалось загрузить регионы.{' '}
            <button type="button" onClick={() => setRegionsAttempt((n) => n + 1)} className="font-medium underline">Повторить</button>
          </p>
        ) : region ? (
          <div className="flex items-start justify-between gap-3 rounded-lg bg-gray-50 px-4 py-3 text-sm">
            <span className="min-w-0 break-words [overflow-wrap:anywhere]"><span className="text-gray-500">Регион: </span><span className="font-medium">{region.label}</span></span>
            <button type="button" aria-label="Изменить регион" onClick={() => chooseRegion(null)} className="shrink-0 text-gray-600 underline">Изменить</button>
          </div>
        ) : regions.length ? (
          <div>
            <div className="relative mb-2">
              <Search className="absolute left-3 top-3 text-gray-400" size={20} />
              <input aria-label="Регион" value={regionFilter} onChange={(event) => setRegionFilter(event.target.value)} placeholder="Фильтр по региону" className="w-full rounded-lg border border-gray-300 py-3 pl-10 pr-4 text-sm" />
            </div>
            {(!hasSearch || filter) && <div className="max-h-56 space-y-1 overflow-y-auto overscroll-contain">
              {shownRegions.map((item) => <button key={item.externalId} type="button" onClick={() => chooseRegion(item)} className="w-full break-words rounded-lg px-4 py-2 text-left text-sm [overflow-wrap:anywhere] hover:bg-gray-50">{item.label}</button>)}
              {!shownRegions.length && <p className="px-4 py-2 text-sm text-gray-500">Регион не найден.</p>}
            </div>}
          </div>
        ) : (
          <p role="status" className="flex items-center gap-2 text-sm text-gray-600">
            <LoaderCircle aria-hidden="true" className={SPINNER} /> Загружаем регионы…
          </p>
        )}
        {searchWait > 0 && <p role="status" className="mt-3 text-sm text-gray-600">Поиск можно повторить через {searchWait} с. Запрос сохранён.</p>}
        {error && <p role="alert" className="mt-3 rounded-lg bg-red-50 p-3 text-sm text-red-600">{error}</p>}
        {searching ? <p role="status" className="mt-3 flex items-center gap-2 text-sm text-gray-600">
          <LoaderCircle aria-hidden="true" className={SPINNER} /> Ищем населённые пункты…
        </p> : (rows.length > 0 || (hasSearch && !error && !searchWait)) && (
          <div className="mt-3 space-y-2">
            {rows.map((item) => <button key={item.externalId} type="button" disabled={saving} onClick={() => void choose(item)} className="w-full break-words rounded-lg border border-gray-200 px-4 py-3 text-left [overflow-wrap:anywhere] hover:bg-gray-50 disabled:opacity-50"><span className="block font-medium">{item.name}</span><span className="text-sm text-gray-500">{item.label}</span></button>)}
            {hasSearch && !rows.length && !error && !searchWait && <p className="text-sm text-gray-500">Ничего не найдено. Уточните название.</p>}
          </div>
        )}
        {saving && <p role="status" className="mt-3 flex items-center gap-2 text-sm">
          <LoaderCircle aria-hidden="true" className={SPINNER} /> Сохраняем выбор…
        </p>}
      </div>
    </div>
  );
}
