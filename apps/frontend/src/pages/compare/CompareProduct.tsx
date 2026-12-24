import { ImageIcon } from 'lucide-react';
import type { Product } from '../../lib/api';
import { canOrder } from '../../lib/availability';
import {
  getCartQuantityForProduct,
  isUnconfiguredKit,
  isVariableParent,
} from '../../utils/cartProduct';
import { useCartActions } from '../../hooks/useCartActions';
import { useCartPanel } from '../../contexts/cart-panel-context';
import ProductLink from '../../components/ui/ProductLink';
import Button from '../../components/ui/primitives/Button';
import close from './assets/imgFiX.svg';

export default function CompareProduct({
  product,
  remove,
}: {
  product: Product;
  remove: () => void;
}) {
  const { cart, addProductToCart } = useCartActions();
  const { openCart } = useCartPanel();
  const quantity = getCartQuantityForProduct(cart?.items, product);
  const url = `/product/${product.slug}`;
  const image = product.thumbnail || product.image;
  const variable = isVariableParent(product);
  const unconfigured = isUnconfiguredKit(product);
  return (
    <article className="flex h-full flex-col gap-2 text-left font-normal md:max-w-[224px]">
      <div className="relative">
        <ProductLink
          to={url}
          aria-label={product.name}
          className="grid h-[168px] place-items-center overflow-hidden rounded-btn bg-surface-grey"
        >
          {image ? (
            <img src={image} alt="" className="size-full object-cover" />
          ) : (
            <ImageIcon className="text-ink-secondary" />
          )}
        </ProductLink>
        <button
          type="button"
          aria-label={`Убрать из сравнения: ${product.name}`}
          onClick={remove}
          className="absolute right-2 top-2 grid size-8 place-items-center rounded-full bg-surface hover:bg-surface-grey"
        >
          <img src={close} alt="" />
        </button>
      </div>
      <ProductLink to={url} className="mb-auto text-14 font-medium hover:text-brand-green">
        {product.name}
      </ProductLink>
      <span className="font-semibold">
        {unconfigured
          ? 'Цена уточняется'
          : `${variable ? 'от ' : ''}${Number(product.price).toLocaleString('ru-RU')} ₽`}
      </span>
      {variable ? (
        <Button to={url} shape="rounded" className="shadow-card md:h-[52px]">
          Выбрать
        </Button>
      ) : (
        <Button
          type="button"
          shape="rounded"
          className="shadow-card md:h-[52px]"
          disabled={!quantity && (unconfigured || !canOrder(product))}
          onClick={() => (quantity ? openCart() : void addProductToCart(product, 1))}
        >
          {quantity
            ? `В корзине (${quantity})`
            : canOrder(product) && !unconfigured
              ? 'В корзину'
              : 'Недоступно'}
        </Button>
      )}
    </article>
  );
}
