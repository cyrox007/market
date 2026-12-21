import { describe, expect, it } from 'vitest';
import {
  getHomeProductsKey,
  getProductKey,
  getSearchKey,
  ssrToSwrFallback,
} from './ssr-to-swr';

describe('ssr-to-swr utilities', () => {
  it('builds home key with region', () => {
    expect(getHomeProductsKey('featured', 77)).toBe('/api/products/featured?region_id=77');
    expect(getHomeProductsKey('new')).toBe('/api/products/new');
  });

  it('пункт справочника — в ключах главной и карточки', () => {
    expect(getHomeProductsKey('featured', 77, 'eacb5f15')).toBe(
      '/api/products/featured?region_id=77&directory_external_id=eacb5f15',
    );
    expect(getProductKey('divan', { region_id: 7, directory_external_id: 'eacb5f15' })).toBe(
      '/api/products/divan?region_id=7&directory_external_id=eacb5f15',
    );
  });

  it('builds search key with sort and region', () => {
    const key = getSearchKey('диван', {
      page: 3,
      sort_by: 'price',
      sort_order: 'desc',
      region_id: 9,
    });
    expect(key).toContain('q=%D0%B4%D0%B8%D0%B2%D0%B0%D0%BD');
    expect(key).toContain('sort_by=price');
    expect(key).toContain('sort_order=desc');
    expect(key).toContain('region_id=9');
  });

  it('does not expose a personalized search snapshot through a shared key', () => {
    const fallback = ssrToSwrFallback({
      authChecked: true, privateOfferContext: '7',
      search: { query: 'chair', sort: 'cheap', products: { data: [], meta: { current_page: 2 } } },
    } as Parameters<typeof ssrToSwrFallback>[0]);
    expect(Object.keys(fallback).some((key) => key.startsWith('/api/products/search'))).toBe(false);
  });

  it('hydrates regional home fallback keys', () => {
    const fallback = ssrToSwrFallback({
      region: { id: 2 } as any,
      home: {
        featuredProducts: [{ id: 1 }],
        newProducts: [{ id: 2 }],
        saleProducts: [{ id: 3 }],
      } as any,
    } as any);

    expect(fallback['/api/products/featured?region_id=2']).toBeTruthy();
    expect(fallback['/api/products/new?region_id=2']).toBeTruthy();
    expect(fallback['/api/products/sale?region_id=2']).toBeTruthy();
  });
  it('hydrates only the active homepage slider contract and not retired interior ideas', () => {
    const top = { main: [{ id: 1 }], right_top: null, right_bottom: null };
    const sliders = { top, bottom: [{ id: 2 }] };
    const fallback = ssrToSwrFallback({
      home: { sliders },
    } as any);

    expect(fallback['/api/sliders/home']).toEqual({ data: sliders });
    expect(fallback['/api/sliders']).toBeUndefined();
    expect(fallback['/api/interior-ideas']).toBeUndefined();
  });

  it.each([null, '7'])('does not put product snapshots in the global fallback, offer %s', (offer) => {
    const fallback = ssrToSwrFallback({
      privateOfferContext: offer, product: { product: { slug: 'chair', price: 1000 } },
      region: { id: 3 },
    });
    expect(Object.keys(fallback)).not.toContain('/api/products/chair');
    expect(Object.keys(fallback)).not.toContain(getProductKey('chair', { region_id: 3 }));
    expect(Object.keys(fallback).some(key => key.startsWith('/api/products/chair'))).toBe(false);
  });
});
