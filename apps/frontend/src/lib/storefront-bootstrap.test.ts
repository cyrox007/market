import { beforeEach, expect, it, vi } from 'vitest';
import type { StorefrontBootstrap } from './api';
import { createStorefrontReader } from './storefront-bootstrap';
import { resetSessionQueue, runSessionRead, runSessionTask } from './session-queue';
import { deferred } from '../test/deferred';

const snapshot: StorefrontBootstrap = {
  user: null, counters: { cart: 0, wishlist: 0, compare: 0 },
  cart: { items: [], subtotal: 0, item_count: 0, is_empty: true },
  wishlist: { data: [] }, compare: { products: [], count: 0 },
};
beforeEach(resetSessionQueue);

it('shares startup data across all five consumers and never reuses it on refresh', async () => {
  const load = vi.fn().mockResolvedValue(snapshot);
  const read = createStorefrontReader(load);
  const fallback = vi.fn().mockResolvedValue(snapshot.cart);
  const results = await Promise.all([
    read('user', x => x, async () => null),
    read('counters', x => x, async () => snapshot.counters),
    read('cart', x => x, fallback),
    read('wishlist', x => x, async () => snapshot.wishlist),
    read('compare', x => x, async () => snapshot.compare),
  ]);
  expect(results).toEqual([snapshot.user, snapshot.counters, snapshot.cart, snapshot.wishlist, snapshot.compare]);
  expect(load).toHaveBeenCalledTimes(1);
  expect(fallback).not.toHaveBeenCalled();
  await read('cart', x => x, fallback);
  expect(fallback).toHaveBeenCalledTimes(1);
});

it('does not use a previous snapshot across a queued mutation or a region change', async () => {
  const gate = deferred<StorefrontBootstrap>();
  const read = createStorefrontReader(() => gate.promise);
  const fresh = { ...snapshot.cart, subtotal: 100 };
  const fallback = vi.fn(() => runSessionRead(async () => fresh));
  const first = read('counters', x => x, async () => snapshot.counters);
  const cart = read('cart', x => x, fallback, 42);
  expect(fallback).not.toHaveBeenCalled(); // first session read still pending
  const write = runSessionTask(async () => undefined);
  const wishlist = vi.fn(async () => ({ data: [] }));
  const later = read('wishlist', x => x, wishlist);
  gate.resolve(snapshot);
  await Promise.all([first, write, later]);
  expect(await cart).toEqual(fresh);
  expect(fallback).toHaveBeenCalledOnce();
  expect(wishlist).toHaveBeenCalledOnce();
});

it('falls back to the existing endpoint if bootstrap is unavailable', async () => {
  const read = createStorefrontReader(async () => { throw new Error('404'); });
  const fallback = vi.fn(async () => snapshot.cart);
  expect(await read('cart', x => x, fallback)).toEqual(snapshot.cart);
  expect(fallback).toHaveBeenCalledOnce();
});

it('starts a new shared snapshot after session change, using the last cart region', async () => {
  const fresh = { ...snapshot, counters: { cart: 2, wishlist: 1, compare: 0 } };
  const load = vi.fn().mockResolvedValueOnce(snapshot).mockResolvedValueOnce(fresh);
  const read = createStorefrontReader(load);
  await read('cart', x => x, async () => snapshot.cart, 42);
  await runSessionTask(async () => undefined);
  read.restart();
  const fallback = vi.fn(async () => snapshot.cart);
  const [counts] = await Promise.all([
    read('counters', x => x, async () => snapshot.counters),
    read('cart', x => x, fallback, 42),
    read('user', x => x, async () => null),
  ]);
  expect(counts).toEqual(fresh.counters);
  expect(load.mock.calls).toEqual([[42], [42]]);
  expect(fallback).not.toHaveBeenCalled();
});
