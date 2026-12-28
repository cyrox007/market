import { afterEach, describe, expect, it, vi } from 'vitest';
import { api } from './api';

describe('room preparation API client', () => {
  afterEach(() => vi.unstubAllGlobals());
  it('sends multipart, exact SKU and CSRF/idempotency without private offer headers', async () => {
    const request = vi.fn(
      async () =>
        new Response(JSON.stringify({ id: 'job', product_id: 9 }), {
          status: 202,
          headers: { 'Content-Type': 'application/json' },
        }),
    );
    vi.stubGlobal('fetch', request);
    const photo = new File(['synthetic'], 'fixture.jpg', { type: 'image/jpeg' });
    const ref = {
      media_id: 11,
      source: 'own_catalog_photo' as const,
      sha256: 'a'.repeat(64),
      bytes: 10,
      mime_type: 'image/jpeg',
      width: 320,
      height: 300,
    };
    await api.roomPreparation.create(
      photo,
      9,
      ref,
      'pilot',
      'synthetic-csrf',
      'synthetic-idempotency',
    );
    const [url, options] = request.mock.calls[0] as unknown as [string, RequestInit];
    expect(url).toMatch(/\/interior-preparations$/);
    expect(options.credentials).toBe('include');
    expect(options.cache).toBe('no-store');
    const headers = new Headers(options.headers);
    expect(headers.has('Content-Type')).toBe(false);
    expect(headers.has('X-Private-Price-Context')).toBe(false);
    expect(headers.get('X-CSRF-TOKEN')).toBe('synthetic-csrf');
    expect(headers.get('Idempotency-Key')).toBe('synthetic-idempotency');
    expect((options.body as FormData).get('product_id')).toBe('9');
    expect((options.body as FormData).get('media_id')).toBe('11');
    expect((options.body as FormData).get('reference_sha256')).toBe(ref.sha256);
    expect((options.body as FormData).get('photo')).toBeInstanceOf(File);
  });
  it('rejects non-JPEG preview and accepts no-content cancellation', async () => {
    const request = vi
      .fn()
      .mockResolvedValueOnce(
        new Response('{}', { headers: { 'Content-Type': 'application/json' } }),
      )
      .mockResolvedValueOnce(
        new Response(new Uint8Array([1, 2]), { headers: { 'Content-Type': 'image/jpeg' } }),
      )
      .mockResolvedValueOnce(new Response(null, { status: 204 }));
    vi.stubGlobal('fetch', request);
    await expect(api.roomPreparation.photo('synthetic')).rejects.toBeTruthy();
    const preview = await api.roomPreparation.photo('synthetic');
    expect(preview.type).toBe('image/jpeg');
    expect(preview.size).toBe(2);
    const bytes =
      typeof preview.arrayBuffer === 'function'
        ? await preview.arrayBuffer()
        : await new Promise<ArrayBuffer>((resolve, reject) => {
            const reader = new FileReader();
            reader.onload = () => resolve(reader.result as ArrayBuffer);
            reader.onerror = reject;
            reader.readAsArrayBuffer(preview);
          });
    expect(Array.from(new Uint8Array(bytes))).toEqual([1, 2]);
    expect(await api.roomPreparation.cancel('synthetic', 'csrf')).toBeUndefined();
  });
  it('fetches a completed result separately, with the same private JPEG validation', async () => {
    const request = vi.fn()
      .mockResolvedValueOnce(new Response('not an image', {headers: {'Content-Type': 'text/html'}}))
      .mockResolvedValueOnce(new Response(new Uint8Array([3,4]), {headers: {'Content-Type': 'image/jpeg'}}));
    vi.stubGlobal('fetch',request);
    await expect(api.roomPreparation.result('synthetic')).rejects.toBeTruthy();
    const result = await api.roomPreparation.result('synthetic');
    expect(result.type).toBe('image/jpeg');
    expect(result.size).toBe(2);
    const [url, options] = request.mock.calls[1] as unknown as [string, RequestInit];
    expect(url).toMatch(/\/interior-preparations\/synthetic\/result$/);
    expect(options.credentials).toBe('include');
    expect(options.cache).toBe('no-store');
  });

});
