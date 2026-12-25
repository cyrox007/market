import { cleanup, renderHook } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vitest';
import type { ProductDetail } from '../../../lib/api';
import { useProductCartActions } from './useProductCartActions';

const state = vi.hoisted(() => ({
  cart: { items: [
    { id: 11, product_id: 78, quantity: 1, price_source: 'catalog' },
    { id: 22, product_id: 78, quantity: 2, price_source: 'private_link', private_offer_id: 2 },
    { id: 33, product_id: 78, quantity: 3, price_source: 'private_link', private_offer_id: 3 },
  ] },
  addToCart: vi.fn(), updateQuantity: vi.fn(), removeFromCart: vi.fn(),
}));
vi.mock('../../../hooks/useCart', () => ({ useCart: () => state }));
afterEach(cleanup);
const product = (private_offer_id: number | null) => ({id:78, is_variant:true, is_sellable_bundle:true, private_offer_id, stock:10, in_stock:true, available_to_order:true} as ProductDetail);
it('product quantity controls select only the exact authorized private line, never the ordinary or another grant', () => {
  const {result,rerender}=renderHook(({offer})=>useProductCartActions({product:product(offer),selectedVariant:null,cartAttributes:()=>undefined}),{initialProps:{offer:2 as number|null}});
  expect(result.current.quantity).toBe(2);
  rerender({offer:3});expect(result.current.quantity).toBe(3);
  rerender({offer:null});expect(result.current.quantity).toBe(1);
  rerender({offer:4});expect(result.current.quantity).toBe(0);
});
