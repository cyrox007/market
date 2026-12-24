import { afterEach, describe, expect, it, vi } from 'vitest';
import { api } from './api';

const ok = (body: unknown) => ({
  ok: true,
  status: 200,
  json: async () => body,
  headers: { get: () => 'application/json' },
});
const unavailable = () => ({
  ok: false,
  status: 503,
  json: async () => ({ message: 'Адресный справочник временно недоступен.' }),
  headers: { get: () => 'application/json' },
});
const urls = (fetchMock: ReturnType<typeof vi.fn>) => fetchMock.mock.calls.map(([url]) => String(url));

describe('пункт справочника в карточке и на главной', () => {
  afterEach(() => vi.unstubAllGlobals());

  it('карточка товара — region_id и directory_external_id', async () => {
    const fetchMock = vi.fn().mockResolvedValue(ok({ product: {} }));
    vi.stubGlobal('fetch', fetchMock);
    await api.products.get('divan', { region_id: 7, directory_external_id: 'eacb5f15' });
    expect(urls(fetchMock)[0]).toContain('/products/divan?region_id=7&directory_external_id=eacb5f15');
  });

  it('binds product request headers to the selected offer even if the URL changes', async () => {
    const originalUrl = window.location.href;
    window.history.replaceState(null, '', '?offer=99');
    const fetchMock = vi.fn().mockResolvedValue(ok({ product: {} }));
    vi.stubGlobal('fetch', fetchMock);
    try {
      await api.products.get('divan', { region_id: 7 }, '42');
      await api.products.get('divan', { region_id: 7 });
      expect(fetchMock).toHaveBeenCalledTimes(2);
      expect(new Headers(fetchMock.mock.calls[0][1].headers).get('X-Private-Price-Context')).toBe('42');
      expect(new Headers(fetchMock.mock.calls[1][1].headers).has('X-Private-Price-Context')).toBe(false);
      expect(urls(fetchMock)).toEqual([expect.stringContaining('/products/divan?region_id=7'), expect.stringContaining('/products/divan?region_id=7')]);
    } finally {
      window.history.replaceState(null, '', originalUrl);
    }
  });

  it('хиты на главной — region_id и directory_external_id', async () => {
    const fetchMock = vi.fn().mockResolvedValue(ok({ data: [] }));
    vi.stubGlobal('fetch', fetchMock);
    await api.products.featured({ region_id: 7, directory_external_id: 'eacb5f15' });
    expect(urls(fetchMock)[0]).toContain('/products/featured?region_id=7&directory_external_id=eacb5f15');
  });

  it('справочник недоступен (503) — карточка не подменяет населённый пункт', async () => {
    const fetchMock = vi.fn().mockResolvedValue(unavailable());
    vi.stubGlobal('fetch', fetchMock);
    await expect(api.products.get('divan', { region_id: 7, directory_external_id: 'eacb5f15' }))
      .rejects.toMatchObject({ status: 503 });
    expect(fetchMock).toHaveBeenCalledTimes(1);
    expect(urls(fetchMock)[0]).toContain('directory_external_id=eacb5f15');
  });
});
