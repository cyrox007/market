import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import LocationModal from './LocationModal';
import { api } from '../lib/api';

const { selectLocality, saved } = vi.hoisted(() => ({
  selectLocality: vi.fn(),
  saved: { locality: null as null | { externalId: string; name: string; label: string; source: string } },
}));
vi.mock('../hooks/useRegion', () => ({ useRegion: () => ({ locality: saved.locality, selectLocality }) }));
vi.mock('../lib/api', () => ({
  api: {
    localities: { detect: vi.fn(), get: vi.fn() },
    addressDirectory: { regions: vi.fn(), localities: vi.fn() },
  },
}));
const city = { externalId: '01234567-1234-1234-1234-012345678901', name: 'Липецк', label: 'обл. Липецкая, г. Липецк', source: 'gar' };
const lipetskaya = { externalId: '1490490e-49c5-421c-9572-5673ba5d80c8', name: 'Липецкая', label: 'обл. Липецкая' };
const regions = [
  { externalId: 'd8327a56-80de-4df2-815c-4f6ab1224c50', name: 'Адыгея', label: 'респ. Адыгея' },
  lipetskaya,
  { externalId: '29251dcf-00a1-4e34-98d4-5c47484a36d4', name: 'Московская', label: 'обл. Московская' },
];

beforeEach(() => {
  vi.clearAllMocks();
  saved.locality = null;
  vi.mocked(api.addressDirectory.regions).mockResolvedValue({ data: regions });
});

/** Выбираем регион для ограничения поиска. */
async function pickRegion(name = 'обл. Липецкая') {
  fireEvent.change(await screen.findByLabelText('Регион'), { target: { value: 'Лип' } });
  fireEvent.click(await screen.findByRole('button', { name }));
}
afterEach(cleanup);

describe('LocationModal locality selection', () => {
  it('retains the focused input and main actions across delayed directory and search updates', async () => {
    let finishRegions!: (value: { data: typeof regions }) => void;
    vi.mocked(api.addressDirectory.regions).mockReturnValueOnce(new Promise((resolve) => { finishRegions = resolve; }));
    vi.mocked(api.addressDirectory.localities).mockResolvedValueOnce({ data: [city] });
    const close = vi.fn();
    render(<LocationModal isOpen onClose={close} />);
    const heading = screen.getByRole('heading', { name: 'Выберите город доставки' });
    const input = screen.getByRole('textbox', { name: 'Населённый пункт' });
    const later = screen.getByRole('button', { name: 'Выбрать позже' });
    const detection = screen.getByRole('button', { name: 'Определить моё местоположение' });
    expect(input).toHaveFocus();
    fireEvent.change(input, { target: { value: 'Липецк' } });
    finishRegions({ data: regions });
    expect(await screen.findByRole('button', { name: /г\. Липецк/ })).toBeVisible();
    expect(screen.getByRole('textbox', { name: 'Населённый пункт' })).toBe(input);
    expect(screen.getByRole('heading', { name: 'Выберите город доставки' })).toBe(heading);
    expect(screen.getByRole('button', { name: 'Выбрать позже' })).toBe(later);
    expect(screen.getByRole('button', { name: 'Определить моё местоположение' })).toBe(detection);
    expect(input).toHaveFocus();
    expect(input).toHaveValue('Липецк');
    fireEvent.click(later);
    expect(close).toHaveBeenCalledOnce();
  });
  it('does not cancel detection when the parent changes its close callback', async () => {
    Object.defineProperty(navigator, 'geolocation', { configurable: true, value: {
      getCurrentPosition: vi.fn((success) => success({ coords: { latitude: 52.6, longitude: 39.6 } })),
    } });
    let finish!: (value: { data: typeof city[] }) => void;
    vi.mocked(api.localities.detect).mockReturnValue(new Promise((resolve) => { finish = resolve; }));
    const view = render(<LocationModal isOpen onClose={() => undefined} />);
    fireEvent.click(screen.getByRole('button', { name: 'Определить моё местоположение' }));
    const signal = vi.mocked(api.localities.detect).mock.calls[0][2];
    view.rerender(<LocationModal isOpen onClose={() => undefined} />);
    expect(signal?.aborted).toBe(false);
    expect(screen.getByRole('button', { name: 'Определяем…' })).toBeDisabled();
    finish({ data: [city] });
    expect(await screen.findByText('Ближайшие населённые пункты. Подтвердите ваш:')).toBeInTheDocument();
    view.rerender(<LocationModal isOpen={false} onClose={() => undefined} />);
    expect(signal?.aborted).toBe(true);
  });
  it('ищет город по всей стране при вводе в английской раскладке', async () => {
    vi.mocked(api.addressDirectory.localities).mockResolvedValue({ data: [city] });
    render(<LocationModal isOpen onClose={vi.fn()} />);
    fireEvent.change(screen.getByLabelText('Населённый пункт'), { target: { value: 'kbgtwr' } });
    expect(await screen.findByRole('button', { name: /г\. Липецк/ })).toBeInTheDocument();
    expect(api.addressDirectory.localities).toHaveBeenCalledWith(
      { parentExternalId: undefined, q: 'липецк', limit: 50 },
      expect.any(AbortSignal),
    );
  });

  it('исправляет раскладку в фильтре регионов', async () => {
    render(<LocationModal isOpen onClose={vi.fn()} />);
    fireEvent.change(await screen.findByLabelText('Регион'), { target: { value: 'kbg' } });
    expect(screen.getByRole('button', { name: 'обл. Липецкая' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'респ. Адыгея' })).not.toBeInTheDocument();
  });

  it('регионы не загрузились — сообщение и повтор', async () => {
    vi.mocked(api.addressDirectory.regions).mockRejectedValueOnce(new Error('503'));
    render(<LocationModal isOpen onClose={vi.fn()} />);
    expect(await screen.findByRole('alert')).toHaveTextContent('Не удалось загрузить регионы');
    fireEvent.click(screen.getByRole('button', { name: 'Повторить' }));
    expect(await screen.findByLabelText('Регион')).toBeInTheDocument();
  });

  it('searches the classifier and saves a locality even without a warehouse location', async () => {
    vi.mocked(api.addressDirectory.localities).mockResolvedValue({ data: [city] });
    vi.mocked(api.localities.get).mockResolvedValue({ data: city, shippingLocation: null });
    const close = vi.fn();
    render(<LocationModal isOpen onClose={close} />);
    await pickRegion();
    fireEvent.change(screen.getByLabelText('Населённый пункт'), { target: { value: 'Лип' } });
    fireEvent.click(await screen.findByRole('button', { name: /г\. Липецк/ }));
    expect(api.addressDirectory.localities).toHaveBeenCalledWith(
      { parentExternalId: lipetskaya.externalId, q: 'Лип', limit: 50 },
      expect.any(AbortSignal),
    );
    await waitFor(() => expect(selectLocality).toHaveBeenCalledWith(city, null));
    expect(close).toHaveBeenCalled();
  });

  it('повторно запрашивает координаты после таймаута и показывает точную причину сбоя', async () => {
    const getCurrentPosition = vi.fn((_success, failure) => failure({ code: 3 }));
    Object.defineProperty(navigator, 'geolocation', { configurable: true, value: { getCurrentPosition } });
    render(<LocationModal isOpen onClose={vi.fn()} />);
    await screen.findByLabelText('Регион');
    fireEvent.click(screen.getByRole('button', { name: 'Определить моё местоположение' }));
    expect(getCurrentPosition).toHaveBeenCalledTimes(2);
    expect(screen.getByText(/Браузер не успел определить местоположение/)).toBeInTheDocument();
    expect(screen.getByLabelText('Населённый пункт')).toBeEnabled();
    expect(api.localities.detect).not.toHaveBeenCalled();
  });

  it('не запрашивает разрешение повторно после отказа', async () => {
    const getCurrentPosition = vi.fn((_success, failure) => failure({ code: 1 }));
    Object.defineProperty(navigator, 'geolocation', { configurable: true, value: { getCurrentPosition } });
    render(<LocationModal isOpen onClose={vi.fn()} />);
    await screen.findByLabelText('Регион');
    fireEvent.click(screen.getByRole('button', { name: 'Определить моё местоположение' }));
    expect(getCurrentPosition).toHaveBeenCalledTimes(1);
    expect(screen.getByText(/Доступ к геолокации запрещён/)).toBeInTheDocument();
    expect(api.localities.detect).not.toHaveBeenCalled();
  });

  it('requests nearby settlements and requires explicit confirmation', async () => {
    Object.defineProperty(navigator, 'geolocation', { configurable: true, value: {
      getCurrentPosition: vi.fn((success) => success({ coords: { latitude: 52.6, longitude: 39.6 } })),
    } });
    vi.mocked(api.localities.detect).mockResolvedValue({ data: [city] });
    render(<LocationModal isOpen onClose={vi.fn()} />);
    fireEvent.click(screen.getByRole('button', { name: 'Определить моё местоположение' }));
    expect(await screen.findByText('Ближайшие населённые пункты. Подтвердите ваш:')).toBeInTheDocument();
    expect(api.localities.detect).toHaveBeenCalledWith(52.6, 39.6, expect.any(AbortSignal));
    expect(selectLocality).not.toHaveBeenCalled();
  });

  it('explains denied permission without claiming the coordinates were found', async () => {
    Object.defineProperty(navigator, 'geolocation', { configurable: true, value: {
      getCurrentPosition: vi.fn((_success, failure) => failure({ code: 1 })),
    } });
    render(<LocationModal isOpen onClose={vi.fn()} />);
    fireEvent.click(screen.getByRole('button', { name: 'Определить моё местоположение' }));
    expect(await screen.findByText(/Доступ к геолокации запрещён/)).toBeInTheDocument();
    expect(api.localities.detect).not.toHaveBeenCalled();
  });

  it('keeps the previous choice when confirmation fails', async () => {
    vi.mocked(api.addressDirectory.localities).mockResolvedValue({ data: [city] });
    vi.mocked(api.localities.get).mockRejectedValue(new Error('unavailable'));
    render(<LocationModal isOpen onClose={vi.fn()} />);
    await pickRegion();
    fireEvent.change(screen.getByLabelText('Населённый пункт'), { target: { value: 'Липецк' } });
    fireEvent.click(await screen.findByRole('button', { name: /г\. Липецк/ }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Выбор не изменён');
    expect(selectLocality).not.toHaveBeenCalled();
  });
  it('shows a cooldown for geo 429 while keeping manual search available', async () => {
    Object.defineProperty(navigator, 'geolocation', { configurable: true, value: {
      getCurrentPosition: vi.fn((success) => success({ coords: { latitude: 52.6, longitude: 39.6 } })),
    } });
    vi.mocked(api.localities.detect).mockRejectedValue({ status: 429, retryAfter: 20 });
    vi.mocked(api.addressDirectory.localities).mockResolvedValue({ data: [city] });
    render(<LocationModal isOpen onClose={vi.fn()} />);
    fireEvent.click(screen.getByRole('button', { name: 'Определить моё местоположение' }));
    expect(await screen.findByRole('button', { name: 'Повторить через 20 с' })).toBeDisabled();
    expect(screen.queryByText(/справочник недоступен/)).not.toBeInTheDocument();
    await pickRegion();
    fireEvent.change(screen.getByLabelText('Населённый пункт'), { target: { value: 'Липецк' } });
    expect(await screen.findByRole('button', { name: /г\. Липецк/ })).toBeInTheDocument();
  });
});
