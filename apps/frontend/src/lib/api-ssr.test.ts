import { describe, expect, it, vi, beforeEach } from 'vitest';
import { createSSRApi } from './api-ssr';

describe('createSSRApi', () => {
  beforeEach(() => {
    vi.restoreAllMocks();
  });

  it('uses sort_order and attributes[] in product list request', async () => {
    const fetchMock = vi.fn().mockResolvedValue({
      ok: true,
      json: async () => ({ data: [], meta: {} }),
      headers: { get: () => 'application/json' },
    });
    vi.stubGlobal('fetch', fetchMock as any);

    const api = createSSRApi({ headers: { cookie: 'a=b' } } as any);
    await api.products.list({
      category_slug: 'chairs',
      sort_by: 'price',
      sort_order: 'asc',
      attributes: { material: ['wood'] },
      region_id: 10,
    });

    const calledUrl = String(fetchMock.mock.calls[0][0]);
    expect(calledUrl).toContain('/products?');
    expect(calledUrl).toContain('sort_by=price');
    expect(calledUrl).toContain('sort_order=asc');
    expect(calledUrl).toContain('attributes%5Bmaterial%5D%5B%5D=wood');
    expect(calledUrl).toContain('region_id=10');
    expect(calledUrl).not.toContain('&order=');
    expect(calledUrl).not.toContain('attr_material=');
  });

  it('fetches the private storefront summary in one request with session cookies', async () => {
    const fetchMock = vi.fn().mockResolvedValue({ ok: true, json: async () => ({ user: null, counters: { cart: 0, wishlist: 0, compare: 0 } }) });
    vi.stubGlobal('fetch', fetchMock);
    await createSSRApi({ headers: { cookie: 'laravel-session=guest' } } as any).storefront.summary();
    expect(fetchMock).toHaveBeenCalledTimes(1);
    expect(String(fetchMock.mock.calls[0][0])).toContain('/storefront/bootstrap?summary=1');
    expect(fetchMock.mock.calls[0][1].headers.Cookie).toBe('laravel-session=guest');
  });

  it('reviews.list — одобренные отзывы товара по id', async () => {
    const fetchMock = vi.fn().mockResolvedValue({
      ok: true,
      json: async () => ({ data: [] }),
      headers: { get: () => 'application/json' },
    });
    vi.stubGlobal('fetch', fetchMock as any);

    await createSSRApi({ headers: {} } as any).reviews.list(82);
    expect(String(fetchMock.mock.calls[0][0])).toMatch(/\/products\/82\/reviews$/);
  });

  it('normalizes SSR 429 and exposes Retry-After without gateway HTML', async () => {
    const fetchMock = vi.fn().mockResolvedValue(
      new Response('<html>gateway details</html>', {
        status: 429,
        headers: { 'content-type': 'text/html', 'Retry-After': '45' },
      }),
    );
    vi.stubGlobal('fetch', fetchMock as any);

    const request = createSSRApi({ headers: {} } as any).reviews.list(82);
    const error = await request.catch((value: Error) => value);
    expect(error).toMatchObject({ status: 429, retryAfter: 45 });
    expect(error.message).not.toContain('<html>');
    expect(error.message).not.toContain('gateway details');
  });

});
