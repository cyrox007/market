import { afterEach, expect, it, vi } from 'vitest';
import { api } from './api';

afterEach(() => vi.unstubAllGlobals());
it('loads directory regions through the current locality API', async () => {
  const data = [{ externalId: 'region-guid', name: 'Липецкая', label: 'обл. Липецкая' }];
  const fetch = vi.fn().mockResolvedValue({ ok: true, json: async () => ({ data }) });
  vi.stubGlobal('fetch', fetch);
  expect(await api.addressDirectory.regions()).toEqual({ data });
  expect(fetch.mock.calls[0][0]).toMatch(/\/api\/v1\/localities\/regions$/);
});

it('does not silently retry a detail or featured request without locality', async () => {
  const fetch = vi.fn().mockResolvedValue({
    ok: false, status: 503, statusText: 'Unavailable',
    headers: { get: (name: string) => name === 'content-type' ? 'application/json' : null },
    json: async () => ({ code: 'address_directory_unavailable' }),
  });
  vi.stubGlobal('fetch', fetch);
  for (const load of [() => api.products.get('stol', { directory_external_id: 'city' }),
    () => api.products.featured({ directory_external_id: 'city' })]) {
    await expect(load()).rejects.toMatchObject({ status: 503, data: { code: 'address_directory_unavailable' } });
  }
  expect(fetch).toHaveBeenCalledTimes(2);
  expect(fetch.mock.calls.every(([url]) => String(url).includes('directory_external_id=city'))).toBe(true);
});
