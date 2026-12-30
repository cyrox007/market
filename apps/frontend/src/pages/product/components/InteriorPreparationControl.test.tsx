import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import InteriorPreparationControl from './InteriorPreparationControl';
import type { RoomPreparation } from '../../../lib/api';

const service = vi.hoisted(() => ({
  availability: vi.fn(),
  references: vi.fn(),
  projects: vi.fn(),
  create: vi.fn(),
  get: vi.fn(),
  photo: vi.fn(),
  result: vi.fn(),
  cancel: vi.fn(),
}));
vi.mock('../../../lib/api', () => ({ api: { roomPreparation: service } }));
const prepared: RoomPreparation = {
  id: 'fixture-job',
  status: 'prepared',
  product_id: 9,
  media_id: 11,
  reference_sha256: 'a'.repeat(64),
  room: { width: 320, height: 300, bytes: 1024 },
  expires_at: '2026-12-29T00:00:00Z',
  failure_code: null,
  generation: 'unconfigured',
  generated: false,
  cleanup_pending: false,
};
let projects: RoomPreparation[];
const view = (skuId = 9, session = 0) => (
  <MemoryRouter>
    <InteriorPreparationControl
      key={`${skuId}:${session}`}
      skuId={skuId}
      productName="Дубовый стул"
      isAuthenticated
      isAuthLoading={false}
    />
  </MemoryRouter>
);
const open = () =>
  fireEvent.click(screen.getByRole('button', { name: 'Примерить в своей комнате' }));
const choose = () => {
  fireEvent.change(screen.getByLabelText('Фото вашей комнаты'), {
    target: { files: [new File(['fixture'], 'room.jpg', { type: 'image/jpeg' })] },
  });
  fireEvent.click(screen.getByRole('checkbox'));
};

describe('selected SKU room preparation', () => {
  beforeEach(() => {
    vi.resetAllMocks();
    projects = [];
    service.availability.mockResolvedValue({
      preparation_enabled: true,
      generation: 'unconfigured',
      csrf_token: 'csrf',
      consent_version: 'pilot',
      consent_description: 'Согласие на локальную подготовку',
    });
    service.references.mockImplementation(async (id: number) => ({
      product_id: id,
      sku: `SKU-${id}`,
      name: 'Выбранное ТП',
      status: 'candidate',
      references: [{ media_id: 11, sha256: 'a'.repeat(64) }],
    }));
    service.projects.mockImplementation(async (id: number) => ({
      data: projects.filter((p) => p.product_id === id),
    }));
    service.create.mockImplementation(async () => {
      projects = [prepared];
      return prepared;
    });
    service.get.mockResolvedValue(prepared);
    service.photo.mockResolvedValue(new Blob(['image'], { type: 'image/jpeg' }));
    service.cancel.mockImplementation(async () => {
      projects = [];
      return undefined;
    });
    vi.stubGlobal(
      'URL',
      Object.assign(class extends URL {}, {
        createObjectURL: vi.fn(() => 'blob:synthetic-private'),
        revokeObjectURL: vi.fn(),
      }),
    );
    vi.stubGlobal('matchMedia', (query: string) => ({
      matches: false,
      media: query,
      addEventListener: vi.fn(),
      removeEventListener: vi.fn(),
      addListener: vi.fn(),
      removeListener: vi.fn(),
    }));
  });
  afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
  });
  it('uses the exact SKU, requires consent, shows prepared input rather than generated result, restores and deletes', async () => {
    render(view());
    open();
    await screen.findByText('Артикул SKU-9');
    expect(screen.getByText(/Генерация пока не подключена/)).toBeVisible();
    expect(screen.getByRole('button', { name: 'Подготовить фото' })).toBeDisabled();
    choose();
    fireEvent.click(screen.getByRole('button', { name: 'Подготовить фото' }));
    await screen.findByText(/Фото подготовлено\. Это не результат генерации/);
    expect(service.create).toHaveBeenCalledWith(
      expect.any(File),
      9,
      expect.objectContaining({ media_id: 11, sha256: 'a'.repeat(64) }),
      'pilot',
      'csrf',
      expect.any(String),
      expect.any(AbortSignal),
    );
    await screen.findByAltText('Ваше подготовленное фото комнаты');
    fireEvent.click(screen.getByRole('button', { name: 'Закрыть' }));
    await waitFor(() => expect(URL.revokeObjectURL).toHaveBeenCalled());
    open();
    await screen.findByText(/Фото подготовлено\. Это не результат генерации/);
    await waitFor(() => expect(screen.getByRole('button', { name: 'Удалить фото' })).toBeEnabled());
    fireEvent.click(screen.getByRole('button', { name: 'Удалить фото' }));
    await screen.findByLabelText('Фото вашей комнаты');
    expect(service.cancel).toHaveBeenCalledWith('fixture-job', 'csrf', expect.any(AbortSignal));
    expect(service.create).toHaveBeenCalledTimes(1);
  });
  it('uses the same consented form for generation and renders original and completed result separately', async () => {
    service.availability.mockResolvedValue({ preparation_enabled: true, generation: 'available', csrf_token: 'csrf', consent_version: 'generation-scoped', consent_description: 'Согласие на внешнюю генерацию' });
    const completed = { ...prepared, generation: 'available', generation_status: 'completed', generated: true } as const;
    service.create.mockImplementation(async () => { projects = [completed]; return completed; });
    service.result.mockResolvedValue(new Blob(['synthetic result'], { type: 'image/jpeg' }));
    let urls = 0;
    vi.mocked(URL.createObjectURL).mockImplementation(() => 'blob:synthetic-'+(++urls));
    render(view());
    open();
    await screen.findByText('Артикул SKU-9');
    expect(screen.getByRole('button', { name: 'Создать визуализацию' })).toBeDisabled();
    choose();
    fireEvent.click(screen.getByRole('button', { name: 'Создать визуализацию' }));
    await screen.findByText('Визуализация готова');
    const original = (await screen.findByAltText('Ваше подготовленное фото комнаты')).getAttribute('src');
    const result = (await screen.findByAltText('Приблизительная визуализация выбранного товара в комнате')).getAttribute('src');
    expect(original).not.toBe(result);
    expect(service.create).toHaveBeenCalledTimes(1);
    expect(service.create).toHaveBeenCalledWith(expect.any(File), 9, expect.objectContaining({media_id: 11}), 'generation-scoped', 'csrf', expect.any(String), expect.any(AbortSignal));
    expect(service.result).toHaveBeenCalledWith('fixture-job', expect.any(AbortSignal));
    fireEvent.click(screen.getByRole('button', {name: 'Закрыть'}));
    await waitFor(() => { expect(URL.revokeObjectURL).toHaveBeenCalledWith(original); expect(URL.revokeObjectURL).toHaveBeenCalledWith(result); });
  });

  it('does not request generated bytes for an ambiguous attempt', async () => {
    projects = [{...prepared, generation: 'available', generation_status: 'unknown', generated: false}];
    render(view()); open();
    await screen.findByText(/Повтор автоматически не отправляется/);
    expect(service.result).not.toHaveBeenCalled();
    expect(screen.queryByAltText(/Приблизительная визуализация/)).not.toBeInTheDocument();
    expect(service.create).not.toHaveBeenCalled();
  });

  it('does not expose inherited photo, previous SKU or previous session on remount', async () => {
    projects = [prepared];
    const { rerender } = render(view());
    open();
    await screen.findByAltText('Ваше подготовленное фото комнаты');
    rerender(view(10, 1));
    await waitFor(() => expect(URL.revokeObjectURL).toHaveBeenCalled());
    service.references.mockResolvedValue({
      product_id: 10,
      sku: 'NEW',
      name: 'Другое ТП',
      status: 'inherited_photo_only',
      references: [],
    });
    open();
    await screen.findByText(/только общее фото/);
    expect(screen.queryByAltText('Ваше подготовленное фото комнаты')).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Подготовить фото' })).not.toBeInTheDocument();
    expect(service.create).not.toHaveBeenCalled();
  });
  it('does not submit when backend pilot is disabled', async () => {
    service.availability.mockResolvedValue({
      preparation_enabled: false,
      generation: 'disabled',
      csrf_token: 'csrf',
      consent_version: 'pilot',
    });
    render(view());
    open();
    await screen.findByText('Подготовка временно недоступна.');
    expect(screen.queryByRole('button', { name: 'Подготовить фото' })).not.toBeInTheDocument();
    expect(service.create).not.toHaveBeenCalled();
  });
  it('reuses an uncertain upload key and never performs a second automatic request', async () => {
    service.create.mockRejectedValueOnce(new Error('synthetic transport timeout'));
    render(view());
    open();
    await screen.findByLabelText('Фото вашей комнаты');
    choose();
    fireEvent.click(screen.getByRole('button', { name: 'Подготовить фото' }));
    await screen.findByRole('alert');
    await waitFor(() =>
      expect(screen.getByRole('button', { name: 'Подготовить фото' })).toBeEnabled(),
    );
    expect(service.create).toHaveBeenCalledTimes(1);
    const key = service.create.mock.calls[0][5];
    fireEvent.click(screen.getByRole('button', { name: 'Подготовить фото' }));
    await screen.findByText(/Фото подготовлено/);
    expect(service.create.mock.calls[1][5]).toBe(key);
  });
});
