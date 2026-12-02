import { useCallback, useEffect, useRef } from 'react';
import useSWR, { useSWRConfig } from 'swr';
import type { Cache, ScopedMutator } from 'swr';
import { api } from '../lib/api';
import { onIdle, runSessionRead, runSessionTask } from '../lib/session-queue';
import { createIntentSync } from '../lib/intent-sync';
import type { Cart, CartItem, LocationParams } from '../lib/api';
import { useCounters } from './useCounters';
import { useRegion } from './useRegion';
import { useCartToast } from '../contexts/cart-toast-context';
import { getCartErrorMessage } from '../utils/cartErrors';
import {
  findCartLineForProduct,
  cartLineWithQuantity,
  withTotals,
  mergeCartItem,
  mergeServerLine,
  patchCartQuantity,
  setLineQuantity,
} from '../utils/cartProduct';

interface CartSync {
  quantities: ReturnType<typeof createIntentSync<number>>;
  previews: Map<number, Partial<CartItem>>;
  /** id строки на сервере: экран может уже не показывать строку, а удалить её надо */
  lineIds: Map<number, number>;
  /** Stable intent keys for independently priced lines; server ids can change after PUT. */
  lineKeys: Map<number, number>;
  lines: Map<number, CartItem>;
  /** Были изменения — когда очередь опустеет, сверить корзину с сервером */
  dirty: boolean;
  /** Значения последнего рендера хука: ключ кэша зависит от региона */
  context: {
    cartKey: string;
    regionId: number | null;
    localityId?: string;
    showCartToast: (message: string, type?: 'success' | 'error') => void;
  };
}

/** 404 на удаление — строки уже нет, этого и хотели */
async function ensureRemoved(request: Promise<unknown>): Promise<void> {
  try {
    await request;
  } catch (error) {
    if ((error as { status?: number }).status !== 404) throw error;
  }
}

/**
 * Количество в корзине по товару: экран сразу, на сервер — итог по очереди сессии.
 * Один синхронизатор на кэш SWR. market-docs/32
 */
const cartSyncs = new WeakMap<Cache, CartSync>();

function cartLocation(regionId: number | null, localityId?: string): LocationParams | undefined {
  return regionId || localityId ? {
    ...(regionId ? { region_id: regionId } : {}),
    ...(localityId ? { directory_external_id: localityId } : {}),
  } : undefined;
}

function replacePricedLine(
  cart: Cart | undefined,
  id: number,
  replacement?: CartItem,
): Cart | undefined {
  if (!cart) return cart;
  const exists = cart.items.some((item) => item.id === id);
  const items = cart.items.flatMap((item) =>
    item.id === id ? (replacement ? [replacement] : []) : [item],
  );
  if (!exists && replacement) items.push(replacement);
  return { ...cart, ...withTotals(items) };
}

function getCartSync(cache: Cache, mutate: ScopedMutator): CartSync {
  const existing = cartSyncs.get(cache);
  if (existing) return existing;

  const updateCart = (updater: (cart: Cart | undefined) => Cart | null | undefined) =>
    void mutate<Cart>(sync.context.cartKey, (cart) => updater(cart) ?? cart, { revalidate: false });

  const sync: CartSync = {
    previews: new Map(),
    lineIds: new Map(),
    lineKeys: new Map(),
    lines: new Map(),
    dirty: false,
    context: { cartKey: '/api/cart', regionId: null, showCartToast: () => {} },
    quantities: createIntentSync<number>({
      send: async (productId, quantity, confirmed) => {
        sync.dirty = true;
        const regionId = sync.context.regionId ?? undefined;
        const localityId = sync.context.localityId;
        const location = localityId ? { directory_external_id: localityId } : {};
        if (productId < 0) {
          const previous = sync.lines.get(productId)!;
          if (quantity === 0) {
            await ensureRemoved(localityId ? api.cart.remove(previous.id, cartLocation(sync.context.regionId, localityId)) : api.cart.remove(previous.id));
            return 0;
          }
          const result = await api.cart.update(previous.id, { quantity, region_id: regionId, ...location });
          sync.lines.set(productId, result.item);
          sync.lineKeys.set(result.item.id, productId);
          updateCart((cart) => {
            const shown = cart?.items.find((item) => item.id === previous.id);
            if (!shown) return cart;
            return replacePricedLine(
              cart,
              previous.id,
              cartLineWithQuantity(result.item, shown.quantity),
            );
          });
          if (result.was_adjusted) sync.context.showCartToast(result.message, 'success');
          return result.item.quantity;
        }
        // Сервер пересоздаёт строку на каждое изменение — id берём из последнего ответа
        const lineId = sync.lineIds.get(productId) ?? 0;
        if (quantity === 0) {
          if (lineId > 0) await ensureRemoved(localityId ? api.cart.remove(lineId, cartLocation(sync.context.regionId, localityId)) : api.cart.remove(lineId));
          sync.lineIds.delete(productId);
          return 0;
        }
        // POST суммирует с тем, что уже в корзине, PUT ставит количество
        const result =
          lineId > 0
            ? await api.cart.update(lineId, { quantity, region_id: regionId, ...location })
            : await api.cart.add({
                product_id: productId,
                quantity: quantity - confirmed,
                region_id: regionId,
                ...location,
              });
        sync.lineIds.set(productId, result.item.id);
        if (result.was_adjusted) sync.context.showCartToast(result.message, 'success');
        updateCart((cart) => mergeServerLine(cart, result.item));
        return result.item.quantity;
      },
      apply: (productId, quantity) =>
        updateCart((cart) => {
          if (productId >= 0)
            return setLineQuantity(cart, productId, quantity, sync.previews.get(productId));
          const line = sync.lines.get(productId)!;
          return replacePricedLine(
            cart,
            line.id,
            quantity > 0 ? cartLineWithQuantity(line, quantity) : undefined,
          );
        }),
      onError: (_productId, error) =>
        sync.context.showCartToast(getCartErrorMessage(error), 'error'),
    }),
  };
  onIdle(() => {
    if (!sync.dirty) return;
    sync.dirty = false;
    const { cartKey, regionId, localityId } = sync.context;
    runSessionRead(() => api.cart.get(cartLocation(regionId, localityId)))
      .then((fresh) => {
        // Пока шла сверка, успели кликнуть — после их отправки будет новая сверка
        if (sync.quantities.hasPending()) return;
        sync.lineIds = new Map(
          fresh.items.filter((i) => i.id > 0).map((i) => [i.product_id, i.id]),
        );
        void mutate(cartKey, fresh, { revalidate: false });
      })
      .catch(() => {});
  });
  cartSyncs.set(cache, sync);
  return sync;
}

export function useCart() {
  const { setCartCount } = useCounters();
  const { getRegionId, locality } = useRegion();
  const localityId = locality?.externalId;
  const localityIdRef = useRef<string | undefined>(undefined);
  localityIdRef.current = localityId;
  const regionIdRef = useRef<number | null>(null);
  regionIdRef.current = getRegionId();

  const regionId = regionIdRef.current;
  const locationQuery = new URLSearchParams();
  if (regionId) locationQuery.set('region_id', String(regionId));
  if (localityId) locationQuery.set('directory_external_id', localityId);
  const cartKey = locationQuery.size ? `/api/cart?${locationQuery}` : '/api/cart';
  const { cache, mutate } = useSWRConfig();
  const cartSync = getCartSync(cache, mutate);
  cartSync.context.cartKey = cartKey;
  cartSync.context.regionId = regionId;
  cartSync.context.localityId = localityId;
  cartSync.context.showCartToast = useCartToast().showCartToast;

  const {
    data: cart,
    error,
    isLoading,
    mutate: mutateCart,
  } = useSWR(
    cartKey,
    () => runSessionRead(() => api.cart.get(cartLocation(regionId, localityId))),
    {
      revalidateOnFocus: false,
      revalidateOnReconnect: true,
      revalidateIfStale: false,
      keepPreviousData: true,
      dedupingInterval: 5000,
    },
  );

  useEffect(() => {
    if (typeof cart?.item_count === 'number') {
      setCartCount(cart.item_count);
    }
  }, [cart?.item_count, setCartCount]);

  const syncCartFromServer = useCallback(async () => {
    const rid = regionIdRef.current;
    const fresh = await api.cart.get(cartLocation(rid, localityIdRef.current));
    await mutateCart(fresh, { revalidate: false });
    return fresh;
  }, [mutateCart]);

  const applyCartToCache = useCallback(
    async (updater: (current: Cart | undefined) => Cart | null | undefined) => {
      return mutateCart(
        (current) => {
          const next = updater(current);
          if (next === undefined || next === null) return current;
          return next;
        },
        { revalidate: false },
      );
    },
    [mutateCart],
  );

  const addToCart = useCallback(
    (
      productId: number,
      quantity: number = 1,
      variationAttributes?: { attribute_slug: string; value_slug: string }[],
      preview?: Partial<CartItem>,
    ) =>
      runSessionTask(async () => {
        await applyCartToCache((current) =>
          patchCartQuantity(current ?? null, productId, quantity, preview),
        );

        try {
          const rid = regionIdRef.current;
          const result = await api.cart.add({
            product_id: productId,
            quantity,
            region_id: rid ?? undefined,
            ...(localityIdRef.current ? { directory_external_id: localityIdRef.current } : {}),
            ...(variationAttributes?.length ? { variation_attributes: variationAttributes } : {}),
          });

          await applyCartToCache((current) => mergeCartItem(current ?? null, result.item));
          await syncCartFromServer();

          return result;
        } catch (err) {
          await syncCartFromServer();
          throw err;
        }
      }),
    [applyCartToCache, syncCartFromServer],
  );

  const updateQuantity = useCallback(
    (itemId: number, quantity: number) =>
      runSessionTask(async () => {
        await applyCartToCache((current) => {
          const item = current?.items?.find((i) => i.id === itemId);
          if (!item) return current;
          const delta = quantity - item.quantity;
          if (delta === 0) return current;
          return current?.items.filter((i) => i.product_id === item.product_id).length === 1
            ? patchCartQuantity(current ?? null, item.product_id, delta)
            : current;
        });

        try {
          const rid = regionIdRef.current;
          const result = await api.cart.update(itemId, {
            quantity,
            region_id: rid ?? undefined,
            ...(localityIdRef.current ? { directory_external_id: localityIdRef.current } : {}),
          });
          await syncCartFromServer();
          return result;
        } catch (err) {
          await syncCartFromServer();
          throw err;
        }
      }),
    [applyCartToCache, syncCartFromServer],
  );

  const updateVariant = useCallback(
    (
      itemId: number,
      quantity: number,
      variationAttributes?: { attribute_slug: string; value_slug: string }[],
    ) =>
      runSessionTask(async () => {
        try {
          const rid = regionIdRef.current;
          const result = await api.cart.update(itemId, {
            quantity,
            region_id: rid ?? undefined,
            ...(localityIdRef.current ? { directory_external_id: localityIdRef.current } : {}),
            ...(variationAttributes?.length ? { variation_attributes: variationAttributes } : {}),
          });
          await syncCartFromServer();
          return result;
        } catch (err) {
          await syncCartFromServer();
          throw err;
        }
      }),
    [applyCartToCache, syncCartFromServer],
  );

  const removeFromCart = useCallback(
    (itemId: number) =>
      runSessionTask(async () => {
        await applyCartToCache((current) => {
          const item = current?.items?.find((i) => i.id === itemId);
          if (!item) return current;
          return current?.items.filter((i) => i.product_id === item.product_id).length === 1
            ? patchCartQuantity(current ?? null, item.product_id, -item.quantity)
            : current;
        });

        try {
          const destination = cartLocation(regionIdRef.current, localityIdRef.current);
          if (localityIdRef.current) await api.cart.remove(itemId, destination);
          else await api.cart.remove(itemId);
          await syncCartFromServer();
        } catch (err) {
          await syncCartFromServer();
          throw err;
        }
      }),
    [applyCartToCache, syncCartFromServer],
  );

  const clearCart = useCallback(() => {
    // Пока запрос количества в полёте, новые клики могли накопиться в intent-sync.
    // После очистки их целью должен стать 0, иначе отложенный PUT/POST вернёт товар.
    const current = cache.get(cartKey)?.data as Cart | undefined;
    for (const [key, line] of cartSync.lines) {
      if (cartSync.quantities.isPending(key)) cartSync.quantities.set(key, 0, line.quantity);
    }
    for (const item of current?.items ?? []) {
      if (cartSync.quantities.isPending(item.product_id)) {
        cartSync.quantities.set(item.product_id, 0, item.quantity);
      }
    }
    return runSessionTask(async () => {
      await applyCartToCache(() => ({
        items: [],
        subtotal: 0,
        item_count: 0,
        is_empty: true,
      }));

      try {
        await api.cart.clear();
        cartSync.lineIds.clear();
        cartSync.lineKeys.clear();
        cartSync.lines.clear();
      } catch (err) {
        await syncCartFromServer();
        throw err;
      }
    });
  }, [applyCartToCache, syncCartFromServer, cache, cartKey, cartSync]);

  /** Поставить количество товара; клики копятся, на сервер уходит итог — market-docs/32 */
  const setCartQuantity = useCallback(
    (
      productId: number,
      quantity: number,
      options?: { preview?: Partial<CartItem>; /** остаток; нет — без ограничения */ max?: number },
    ) => {
      const target = Math.max(
        0,
        options?.max === undefined ? quantity : Math.min(quantity, options.max),
      );
      if (options?.preview) cartSync.previews.set(productId, options.preview);
      const shown = findCartLineForProduct(cache.get(cartKey)?.data as Cart | undefined, productId);
      if (shown && shown.id > 0) cartSync.lineIds.set(productId, shown.id);
      const current = shown?.quantity ?? 0;
      cartSync.quantities.set(productId, target, current);
    },
    [cache, cartKey, cartSync],
  );

  /** «+» / «−»: от того, что сейчас на экране, включая ещё не отправленные клики */
  const adjustCartQuantity = useCallback(
    (productId: number, delta: number, options?: { preview?: Partial<CartItem>; max?: number }) => {
      const shown = findCartLineForProduct(cache.get(cartKey)?.data as Cart | undefined, productId);
      setCartQuantity(productId, (shown?.quantity ?? 0) + delta, options);
    },
    [cache, cartKey, setCartQuantity],
  );

  const setCartLineQuantity = useCallback(
    (itemId: number, quantity: number, options?: { max?: number }) => {
      const current = cache.get(cartKey)?.data as Cart | undefined;
      const key = cartSync.lineKeys.get(itemId) ?? -itemId;
      const known = cartSync.lines.get(key);
      const shown = current?.items.find((item) => item.id === (known?.id ?? itemId));
      if (!shown && !known) return;
      if (
        !known &&
        shown &&
        current?.items.filter((item) => item.product_id === shown.product_id).length === 1
      ) {
        setCartQuantity(shown.product_id, quantity, options);
        return;
      }
      if (!known || !cartSync.quantities.isPending(key)) cartSync.lines.set(key, shown ?? known!);
      cartSync.lineKeys.set(itemId, key);
      const target = Math.max(
        0,
        options?.max === undefined ? quantity : Math.min(quantity, options.max),
      );
      cartSync.quantities.set(key, target, shown?.quantity ?? 0);
    },
    [cache, cartKey, cartSync, setCartQuantity],
  );

  // Вне мутации — через очередь; внутри задач syncCartFromServer зовётся напрямую
  const loadCart = useCallback(async () => {
    await runSessionRead(syncCartFromServer);
  }, [syncCartFromServer]);

  return {
    cart: cart || null,
    isLoading,
    error: error ? (error instanceof Error ? error.message : 'Ошибка загрузки корзины') : null,
    addToCart,
    adjustCartQuantity,
    setCartQuantity,
    setCartLineQuantity,
    updateQuantity,
    updateVariant,
    removeFromCart,
    clearCart,
    reloadCart: loadCart,
  };
}
