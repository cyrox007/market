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
    expect(calledUrl).toContain('include_filters=0');
    expect(calledUrl).not.toContain('&order=');
    expect(calledUrl).not.toContain('attr_material=');
  });

  it('fetches the private storefront summary in one request with session cookies', async () => {
    const fetchMock = vi.fn().mockResolvedValue({
      ok: true,
      json: async () => ({ user: null, counters: { cart: 0, wishlist: 0, compare: 0 } }),
    });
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

  it('сохраняет Retry-After в ошибке SSR-клиента', async () => {
    const fetchMock = vi.fn().mockResolvedValue({
      ok: false,
      status: 429,
      statusText: 'Too Many Requests',
      headers: {
        get: (name: string) => {
          if (name.toLowerCase() === 'content-type') return 'application/json';
          if (name.toLowerCase() === 'retry-after') return '45';
          return null;
        },
      },
      json: async () => ({ message: 'Слишком много запросов.', retry_after: 45 }),
    });
    vi.stubGlobal('fetch', fetchMock as any);

    await expect(createSSRApi({ headers: {} } as any).documents.get()).rejects.toMatchObject({
      status: 429,
      retryAfter: 45,
      retryAfterMs: 45_000,
    });
  });

  it('не передаёт HTML-заглушку как текст ошибки SSR', async () => {
    const fetchMock = vi.fn().mockResolvedValue({
      ok: true,
      status: 200,
      headers: { get: () => 'text/html' },
      json: async () => { throw new SyntaxError('Unexpected token < in JSON'); },
    });
    vi.stubGlobal('fetch', fetchMock as any);

    await expect(createSSRApi({ headers: {} } as any).documents.get()).rejects.toMatchObject({
      status: 502,
      code: 'invalid_api_response',
    });
  });
});
