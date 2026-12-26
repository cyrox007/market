import { StrictMode } from 'react';
import { MemoryRouter } from 'react-router-dom';
import { act, cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import FirstVisitRegionModal from './FirstVisitRegionModal';
import CookieConsentBanner from './CookieConsentBanner';
import { holdLocalityCommerce, runLocalityCartTask } from '../lib/locality-commerce';
import { RegionProvider } from '../contexts/RegionContext';
import { useRegion } from '../hooks/useRegion';
import { useLocationParams } from '../hooks/useLocationParams';
import { api, type CustomerLocality, type ShippingLocation } from '../lib/api';

vi.mock('../lib/api', () => ({ api: { localities: { search: vi.fn(), detect: vi.fn(), get: vi.fn() } } }));
const lipetsk: CustomerLocality = { externalId: '4800000100000', name: 'Липецк', label: 'Липецкая, Липецк', source: 'kladr' };
const voronezh: CustomerLocality = { externalId: '3600000100000', name: 'Воронеж', label: 'Воронежская, Воронеж', source: 'kladr' };
const li: ShippingLocation = { id: 17, name: 'Липецкая область', slug: 'lipetsk', type: 'region', parent_id: null };
const vo: ShippingLocation = { id: 83, name: 'Воронежская область', slug: 'voronezh', type: 'region', parent_id: null };
const choose = vi.fn();
const geolocation = vi.fn();
const permission = vi.fn();
const position = { coords: { latitude: 10, longitude: 20 }, timestamp: 0 } as GeolocationPosition;
function probe(pathname = '/', paused = false) {
  return <StrictMode><MemoryRouter><RegionProvider><Probe pathname={pathname} paused={paused} /></RegionProvider></MemoryRouter></StrictMode>;
}
function Probe({ pathname, paused }: { pathname: string; paused: boolean }) {
  const { locality, selectLocality } = useRegion();
  const { params } = useLocationParams();
  return <><FirstVisitRegionModal pathname={pathname} paused={paused} onChoose={choose} /><div>{locality?.name ?? 'Нет города'} / {params.region_id ?? '-'} / {params.directory_external_id ?? '-'}</div><button onClick={() => selectLocality(voronezh, vo)}>Ручной выбор</button><button>Каталог</button><CookieConsentBanner /></>;
}
const afterTick = async () => { await act(async () => { await new Promise(resolve => setTimeout(resolve, 20)); }); };
beforeEach(() => {
  localStorage.clear(); sessionStorage.clear(); vi.clearAllMocks();
  Object.defineProperty(navigator, 'geolocation', { configurable: true, value: { getCurrentPosition: geolocation } });
  Object.defineProperty(navigator, 'permissions', { configurable: true, value: { query: permission } });
  Object.defineProperty(window, 'isSecureContext', { configurable: true, value: true });
  permission.mockResolvedValue({ state: 'granted' });
  geolocation.mockImplementation(success => success(position));
  vi.mocked(api.localities.detect).mockResolvedValue({ data: [voronezh] });
  vi.mocked(api.localities.search).mockResolvedValue({ data: [lipetsk] });
  vi.mocked(api.localities.get).mockImplementation(async id => ({ data: id === lipetsk.externalId ? lipetsk : voronezh, shippingLocation: id === lipetsk.externalId ? li : vo }));
});
afterEach(() => { cleanup(); vi.useRealTimers(); });

describe('initial city, existing authoritative location context', () => {
  it('uses the confirmed detected city, never blocks, and notices only once across reload', async () => {
    const view = render(probe());
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    expect(document.body.style.overflow).not.toBe('hidden');
    expect(await screen.findByText('Воронеж / 83 / 3600000100000')).toBeInTheDocument();
    expect(screen.getByRole('status')).toHaveTextContent('Ваш город: Воронеж');
    expect(geolocation).toHaveBeenCalledOnce();
    expect(api.localities.detect).toHaveBeenCalledWith(10, 20, expect.any(AbortSignal));
    expect(api.localities.search).not.toHaveBeenCalled();
    expect(JSON.parse(localStorage.getItem('customer_locality')!).shippingLocation.id).toBe(83);
    expect(localStorage.getItem('customer_locality')).not.toContain('"latitude":10');
    const otherModal = document.createElement('div');
    otherModal.setAttribute('aria-modal','true'); document.body.append(otherModal);
    try {
      fireEvent.keyDown(document, { key: 'Escape' });
      expect(screen.getByRole('status')).toHaveTextContent('Ваш город: Воронеж');
    } finally { otherModal.remove(); }
    fireEvent.keyDown(document, { key: 'Escape' });
    expect(screen.queryByRole('status')).not.toBeInTheDocument();
    view.unmount(); render(probe());
    expect(await screen.findByText('Воронеж / 83 / 3600000100000')).toBeInTheDocument();
    await afterTick();
    expect(geolocation).toHaveBeenCalledOnce();
    expect(screen.queryByRole('status')).not.toBeInTheDocument();
  });
  it.each(['denied', 'native-denial', 'unsupported', 'insecure', 'timeout', 'lookup-error', 'empty', 'unsupported-city'])('falls back to confirmed Lipetsk for %s', async mode => {
    if (mode === 'denied') permission.mockResolvedValue({ state: 'denied' });
    if (mode === 'native-denial') { permission.mockResolvedValue({state:'prompt'}); geolocation.mockImplementation((_ok, fail) => fail({code:1})); }
    if (mode === 'unsupported') Object.defineProperty(navigator, 'geolocation', { configurable:true,value:undefined });
    if (mode === 'insecure') Object.defineProperty(window,'isSecureContext',{ configurable:true,value:false });
    if (mode === 'timeout') geolocation.mockImplementation((_ok, fail) => fail({code:3}));
    if (mode === 'lookup-error') vi.mocked(api.localities.detect).mockRejectedValue(new Error('unavailable'));
    if (mode === 'empty') vi.mocked(api.localities.detect).mockResolvedValue({data:[]});
    if (mode === 'unsupported-city') vi.mocked(api.localities.get).mockResolvedValueOnce({data:voronezh,shippingLocation:null});
    render(probe());
    expect(await screen.findByText('Липецк / 17 / 4800000100000')).toBeInTheDocument();
    expect(screen.getByRole('status')).toHaveTextContent('Ваш город: Липецк');
    expect(api.localities.search).toHaveBeenCalledWith('Липецк', expect.any(AbortSignal));
    expect(geolocation.mock.calls.length).toBeLessThanOrEqual(1);
    fireEvent.click(screen.getByRole('button',{name:'Изменить'}));
    expect(choose).toHaveBeenCalledOnce();
    expect(screen.queryByRole('status')).not.toBeInTheDocument();
  });
  it('does not prompt for a visitor who already dismissed the legacy dialog', async () => {
    localStorage.setItem('region_first_visit_modal_shown','true'); render(probe());
    await afterTick(); expect(geolocation).not.toHaveBeenCalled(); expect(api.localities.search).not.toHaveBeenCalled();
    expect(screen.queryByRole('status')).not.toBeInTheDocument();
  });
  it('does not fabricate a city/region when both directory results are unsupported', async () => {
    permission.mockResolvedValue({state:'denied'});
    vi.mocked(api.localities.get).mockResolvedValue({data:lipetsk,shippingLocation:null});
    render(probe());
    expect(await screen.findByText('Город не определён')).toBeInTheDocument();
    expect(screen.getByText('Нет города / - / -')).toBeInTheDocument();
    expect(localStorage.getItem('customer_locality')).toBeNull();
  });
  it('retains the saved manual locality even with no active shipping region', async () => {
    localStorage.setItem('customer_locality', JSON.stringify({locality:voronezh,shippingLocation:null}));
    render(probe()); expect(await screen.findByText('Воронеж / - / 3600000100000')).toBeInTheDocument();
    await afterTick(); expect(geolocation).not.toHaveBeenCalled(); expect(api.localities.search).not.toHaveBeenCalled();
  });
  it('retains a legacy explicit region and does not prompt', async () => {
    localStorage.setItem('selected_region_data', JSON.stringify(vo));
    render(probe()); expect(await screen.findByText('Нет города / 83 / -')).toBeInTheDocument();
    await afterTick(); expect(geolocation).not.toHaveBeenCalled();
  });
  it('continues pending detection through actual cookie consent, ordinary clicks, keyboard, storage and safe navigation', async () => {
    let late!: (p: GeolocationPosition) => void; geolocation.mockImplementation(ok => { late = ok; });
    const view = render(probe()); await waitFor(()=>expect(geolocation).toHaveBeenCalledOnce());
    const consent = screen.getByRole('button',{name:'Принять'});
    fireEvent.pointerDown(consent); fireEvent.click(consent);
    expect(localStorage.getItem('cookie_consent_v1')).toBe('accepted');
    fireEvent.pointerDown(screen.getByRole('button',{name:'Каталог'}));
    fireEvent.keyDown(document,{key:'Tab'});
    window.dispatchEvent(new StorageEvent('storage',{key:'cookie_consent_v1',newValue:'accepted'}));
    view.rerender(probe('/catalog/chairs'));
    await act(async()=>late(position));
    expect(await screen.findByText('Воронеж / 83 / 3600000100000')).toBeInTheDocument();
    expect(geolocation).toHaveBeenCalledOnce(); expect(api.localities.detect).toHaveBeenCalledOnce();
    expect(localStorage.getItem('customer_locality_initial_attempt')).toBe('complete');
  });
  it('does not apply during actual cart queue mutation and resumes fallback afterwards without a second prompt', async () => {
    let late!: (p: GeolocationPosition) => void; geolocation.mockImplementation(ok => { late = ok; });
    render(probe()); await waitFor(()=>expect(geolocation).toHaveBeenCalledOnce());
    let settle!: () => void;
    let task!: Promise<void>;
    act(()=>{ task=runLocalityCartTask(()=>new Promise<void>(resolve=>{ settle=resolve; })); });
    await waitFor(()=>expect(settle).toBeTypeOf('function'));
    await act(async()=>late(position)); await afterTick();
    expect(api.localities.detect).not.toHaveBeenCalled(); expect(api.localities.search).not.toHaveBeenCalled();
    expect(screen.getByText('Нет города / - / -')).toBeInTheDocument();
    expect(localStorage.getItem('customer_locality_initial_attempt')).toBe('pending');
    await act(async()=>{settle();await task;});
    expect(await screen.findByText('Липецк / 17 / 4800000100000')).toBeInTheDocument();
    expect(geolocation).toHaveBeenCalledOnce();
  });
  it('does not lose an interrupted attempt if an explicit commerce hold opens and closes in one tick', async () => {
    geolocation.mockImplementation(()=>{});
    render(probe()); await waitFor(()=>expect(geolocation).toHaveBeenCalledOnce());
    act(()=>{const release=holdLocalityCommerce(); release();});
    expect(await screen.findByText('Липецк / 17 / 4800000100000')).toBeInTheDocument();
    expect(geolocation).toHaveBeenCalledOnce();
  });
  it('does not apply while a manual city sheet is open and can resume after dismissal', async () => {
    let late!: (p: GeolocationPosition) => void; geolocation.mockImplementation(ok => { late = ok; });
    const view=render(probe()); await waitFor(()=>expect(geolocation).toHaveBeenCalledOnce());
    view.rerender(probe('/',true)); await act(async()=>late(position)); await afterTick();
    expect(screen.getByText('Нет города / - / -')).toBeInTheDocument();
    expect(api.localities.detect).not.toHaveBeenCalled(); expect(api.localities.search).not.toHaveBeenCalled();
    view.rerender(probe('/'));
    expect(await screen.findByText('Липецк / 17 / 4800000100000')).toBeInTheDocument();
    expect(geolocation).toHaveBeenCalledOnce();
  });
  it('ignores a late result after manual selection and retains the actual region and locality', async () => {
    let late!: (x:{data:CustomerLocality[]})=>void;
    vi.mocked(api.localities.detect).mockReturnValue(new Promise(resolve=>{ late=resolve; }));
    render(probe()); await waitFor(()=>expect(api.localities.detect).toHaveBeenCalledOnce());
    fireEvent.click(screen.getByRole('button',{name:'Ручной выбор'}));
    await act(async()=>late({data:[lipetsk]}));
    expect(await screen.findByText('Воронеж / 83 / 3600000100000')).toBeInTheDocument();
    expect(api.localities.get).not.toHaveBeenCalled(); expect(screen.queryByRole('status')).not.toBeInTheDocument();
  });
  it.each(['/cart','/checkout','/orders','/orders/42','/orders/42/payment','/login'])('does not start any initial lookup on direct sensitive path %s', async path => {
    render(probe(path)); await afterTick();
    expect(geolocation).not.toHaveBeenCalled(); expect(api.localities.search).not.toHaveBeenCalled();
    expect(localStorage.getItem('customer_locality_initial_attempt')).toBeNull();
  });
  it('interrupts pending geolocation for checkout, then resolves fallback on safe storefront without repeated permission', async () => {
    let late!: (p: GeolocationPosition) => void; geolocation.mockImplementation(ok => { late = ok; });
    const view=render(probe('/')); await waitFor(()=>expect(geolocation).toHaveBeenCalledOnce());
    view.rerender(probe('/checkout')); await act(async()=>late(position)); await afterTick();
    expect(api.localities.detect).not.toHaveBeenCalled(); expect(api.localities.search).not.toHaveBeenCalled();
    expect(screen.getByText('Нет города / - / -')).toBeInTheDocument();
    expect(localStorage.getItem('customer_locality_initial_attempt')).toBe('pending');
    view.rerender(probe('/catalog'));
    expect(await screen.findByText('Липецк / 17 / 4800000100000')).toBeInTheDocument();
    expect(geolocation).toHaveBeenCalledOnce();
  });
  it('resumes an unfinished visit after reload without another browser permission prompt', async () => {
    let late!: (p: GeolocationPosition)=>void; geolocation.mockImplementation(ok=>{ late=ok; });
    const view=render(probe()); await waitFor(()=>expect(geolocation).toHaveBeenCalledOnce());
    view.unmount(); render(probe()); await act(async()=>late(position));
    expect(await screen.findByText('Липецк / 17 / 4800000100000')).toBeInTheDocument();
    expect(geolocation).toHaveBeenCalledOnce(); expect(api.localities.detect).not.toHaveBeenCalled();
    expect(localStorage.getItem('customer_locality_initial_attempt')).toBe('complete');
  });
  it('auto-hides the floating notice after six visible seconds, pauses for hover/focus and exits smoothly', async () => {
    vi.useFakeTimers(); render(probe());
    await act(async()=>vi.advanceTimersByTimeAsync(50));
    const notice = document.querySelector<HTMLElement>('[data-city-notice]')!;
    expect(notice).toBeInTheDocument();
    await act(async()=>vi.advanceTimersByTimeAsync(100));
    expect(notice).toHaveClass('opacity-100');
    expect(notice.style.transitionDuration).toBe('200ms');
    await act(async()=>vi.advanceTimersByTimeAsync(5000));
    fireEvent.mouseEnter(notice);
    await act(async()=>vi.advanceTimersByTimeAsync(10000));
    expect(screen.getByRole('status')).toBeInTheDocument();
    const action=screen.getByRole('button',{name:'Изменить'});
    fireEvent.focus(action); fireEvent.mouseLeave(notice);
    await act(async()=>vi.advanceTimersByTimeAsync(10000));
    expect(screen.getByRole('status')).toBeInTheDocument();
    fireEvent.blur(action,{relatedTarget:document.body});
    await act(async()=>vi.advanceTimersByTimeAsync(1100));
    expect(screen.queryByRole('status')).not.toBeInTheDocument();
    // During the 200ms exit it is inert/aria-hidden (not an actionable overlay).
    if (document.querySelector('[data-city-notice]')) expect(notice).toHaveClass('opacity-0');
    await act(async()=>vi.advanceTimersByTimeAsync(300));
    expect(document.querySelector('[data-city-notice]')).toBeNull();
    expect(localStorage.getItem('customer_locality_initial_attempt')).toBe('complete');
  });
  it('bounds a browser that never answers then uses Lipetsk', async () => {
    vi.useFakeTimers(); geolocation.mockImplementation(()=>{});
    render(probe()); await act(async()=>vi.advanceTimersByTimeAsync(8001));
    expect(screen.getByText('Липецк / 17 / 4800000100000')).toBeInTheDocument();
    expect(geolocation).toHaveBeenCalledOnce();
  });
});
