import { useEffect, useRef, useState } from 'react';
import { useCart } from '../../../hooks/useCart';
import { apiErrorMessage } from '../../../lib/api-error';
import type { ProductDetail, ProductVariant } from '../../../lib/api';
import type { BuyBlockCart } from '../components/BuyBlock';
import { availabilityOf } from '../../../lib/availability';
import { isVariableParent } from '../lib/variants';

const ERROR_MS = 5000;

type CartAttributes = { attribute_slug: string; value_slug: string }[] | undefined;

interface Options {
  product: ProductDetail;
  /** Выбранный вариант: по нему наличие и строка корзины */
  selectedVariant: ProductVariant | null;
  cartAttributes: () => CartAttributes;
}

/** Корзина со страницы товара: добавить, ± количество (до остатка), сообщение об ошибке */
export function useProductCartActions({
  product,
  selectedVariant,
  cartAttributes,
}: Options): BuyBlockCart {
  const { cart, addToCart, updateQuantity, removeFromCart } = useCart();
  const [isBusy, setIsBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const timer = useRef<ReturnType<typeof setTimeout>>(undefined);
  useEffect(() => () => clearTimeout(timer.current), []);

  const showError = (message: string) => {
    setError(message);
    clearTimeout(timer.current);
    timer.current = setTimeout(() => setError(null), ERROR_MS);
  };

  const cartProductId = selectedVariant?.id ?? product.id;
  const visibleOfferId = selectedVariant
    ? selectedVariant.private_offer_id !== undefined
      ? selectedVariant.private_offer_id
      : selectedVariant.id === product.id ? product.private_offer_id : product.private_offer_id === undefined ? undefined : null
    : product.private_offer_id;
  const cartItem = (cart?.items ?? []).find((item) => item.product_id === cartProductId &&
    (visibleOfferId != null ? item.private_offer_id === visibleOfferId : item.price_source !== 'private_link'));
  const availability = availabilityOf(selectedVariant ?? product);

  const add = async () => {
    if (isVariableParent(product) && !selectedVariant) {
      return showError('Выберите доступную комбинацию параметров');
    }
    if (availability.status === 'out') return showError('Товар недоступен для заказа');

    try {
      setIsBusy(true);
      setError(null);
      const hasColorSolutions = Boolean(product.color_options?.length && selectedVariant);
      const concrete = hasColorSolutions || !!product.is_sellable_bundle;
      const args = [concrete ? cartProductId : product.id, 1, concrete ? undefined : cartAttributes()] as const;
      // A settled card's explicit scope must not change while the session queue waits.
      const result = visibleOfferId === undefined
        ? await addToCart(...args)
        : await addToCart(...args, undefined, visibleOfferId === null ? null : String(visibleOfferId));
      if (result.was_adjusted) showError(result.message);
    } catch (err: any) {
      console.error('Failed to add to cart:', err);
      const fallback =
        err?.status === 404
          ? 'Выбранная комбинация недоступна. Проверьте параметры.'
          : err?.status === 422
            ? 'Товар недоступен для заказа'
            : 'Ошибка добавления в корзину';
      showError(apiErrorMessage(err, fallback));
    } finally {
      setIsBusy(false);
    }
  };

  const changeQuantity = async (delta: 1 | -1) => {
    if (!cartItem) {
      if (delta > 0) await add();
      return;
    }
    const next = cartItem.quantity + delta;
    if (availability.maxQuantity !== undefined && next > availability.maxQuantity) return;
    try {
      setIsBusy(true);
      if (next <= 0) await removeFromCart(cartItem.id);
      else await updateQuantity(cartItem.id, next);
    } catch (err: any) {
      console.error('Failed to change cart quantity:', err);
      showError(apiErrorMessage(err, 'Ошибка изменения количества'));
    } finally {
      setIsBusy(false);
    }
  };

  return {
    quantity: cartItem?.quantity ?? 0,
    isBusy,
    error,
    add: () => void add(),
    increment: () => void changeQuantity(1),
    decrement: () => void changeQuantity(-1),
  };
}
