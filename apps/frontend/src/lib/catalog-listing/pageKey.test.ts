import { describe, expect, it } from 'vitest';
import type { CatalogScope } from '../catalog-query';
import { listingCacheIsFresh, pageKey } from './pageKey';

describe('catalog cache identity', () => {
  it('separates commercial scope, offer, region, delivery point and nearby availability', () => {
    const scope: CatalogScope = { scope: 'category', slug: 'chairs', regionId: 1, localityId: 'p1', pricingKey: 'buyer:1' };
    const key = pageKey(scope, { page: 1 });
    for (const change of [{ pricingKey: 'buyer:2' }, { offer: '42' }, { regionId: 2 }, { localityId: 'p2' }, { nearby: true }]) {
      expect(pageKey({ ...scope, ...change }, { page: 1 })).not.toEqual(key);
    }
  });

  it('only considers timestamps in the deduping window fresh', () => {
    expect(listingCacheIsFresh({ loadedAt: 1 }, 15_000)).toBe(true);
    expect(listingCacheIsFresh({ loadedAt: 1 }, 15_001)).toBe(false);
    expect(listingCacheIsFresh({ loadedAt: 10 }, 9)).toBe(false);
    expect(listingCacheIsFresh(undefined, 9)).toBe(false);
  });
});
