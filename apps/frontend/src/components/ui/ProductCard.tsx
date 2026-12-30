import { memo, useEffect, useRef, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { ArrowLeftRight, ChevronsRight, Heart, ShoppingCart, Star } from 'lucide-react';
import ProductLink from './ProductLink';
import { Badge, IconButton, Tooltip } from './primitives';
import { ColorSwatches, Price, QuantityStepper } from './composites';
import type { ColorSwatch } from './composites';
import type { Product } from '../../lib/api';
import { isUnconfiguredKit, isVariableParent, needsVariantChoice } from '../../utils/cartProduct';
import { availabilityOf } from '../../lib/availability';
import { cn } from '../../lib/cn';
import { formatRating } from '../../pages/product/lib/productText';
import { plural } from '../../lib/plural';
import { useCartPanel } from '../../contexts/cart-panel-context';
import { PRODUCT_CARD_LAYOUT } from './product-card-layout';
import { ProductCardGallery, sameCardGallery, useProductCardGallery } from './ProductCardGallery';

interface ProductCardProps {
  product: Product;
  listingPage?: number;
  onAddToCart?: (productId: number) => void | Promise<void>;
  onIncreaseCart?: (productId: number) => void | Promise<void>;
  onDecreaseCart?: (productId: number) => void | Promise<void>;
  onToggleFavorite?: (product: Product) => void;
  onToggleCompare?: (product: Product) => void;
  cartQuantity?: number;
  isFavorite?: boolean;
  isInCompare?: boolean;
  className?: string;
  /** Первый ряд карточек — загрузка изображения с высоким приоритетом для быстрого LCP */
  priority?: boolean;
  availabilityUnconfirmed?: boolean;
}

/** Кнопки лежат поверх растянутой ссылки, иначе клик по ним уводил бы на товар */
const OVERLAY = 'relative z-10';

/**
 * Кнопка «в корзине»: белая пилюля с корзиной и шевронами, ведёт в корзину.
 * 72 × 40, отступы 16 / 12 — в Figma рамка отражена, поэтому слева больше. market-docs/30
 */
const IN_CART_BUTTON = cn(
  'inline-flex h-10 w-[72px] shrink-0 items-center gap-1 rounded-full bg-surface pl-4 pr-3 text-ink shadow-btn outline-none',
  'transition-colors motion-reduce:transition-none',
  'focus-visible:ring-2 focus-visible:ring-brand-green focus-visible:ring-offset-2',
  '[@media(hover:hover)]:hover:bg-brand-green [@media(hover:hover)]:hover:text-ink-inverse',
);

function toSwatches(product: Product): ColorSwatch[] {
  if (product.palette?.length) {
    const solutions = new Map<number, ColorSwatch>();
    for (const group of product.palette) {
      for (const solution of group.solutions) {
        if (!solutions.has(solution.id))
          solutions.set(solution.id, {
            value: solution.slug,
            title: [group.element?.name, solution.name].filter(Boolean).join(': '),
            solution,
          });
      }
    }
    return [...solutions.values()];
  }
  return (product.colors ?? []).flatMap((color) =>
    color.solution
      ? [
          {
            value: color.solution.slug,
            title: [color.element?.name, color.solution.name].filter(Boolean).join(': '),
            solution: color.solution,
          },
        ]
      : color.code
        ? [{ value: color.code, title: color.name ?? undefined }]
        : [],
  );
}
function ProductCard({
  product,
  listingPage,
  onAddToCart,
  onIncreaseCart,
  onDecreaseCart,
  onToggleFavorite,
  onToggleCompare,
  cartQuantity = 0,
  isFavorite = false,
  isInCompare = false,
  className = '',
  priority = false,
  availabilityUnconfirmed = false,
}: ProductCardProps) {
  const navigate = useNavigate();
  const { openCart } = useCartPanel();
  const [showNavigationLoader, setShowNavigationLoader] = useState(false);
  const navigationLoaderTimerRef = useRef<number | null>(null);

  useEffect(() => {
    return () => {
      if (navigationLoaderTimerRef.current !== null) {
        window.clearTimeout(navigationLoaderTimerRef.current);
      }
    };
  }, []);

  const variableParent = isVariableParent(product);
  // Вариант без подсказки сервера выбирается на странице товара; иначе кладём первый доступный
  const choiceRequired = needsVariantChoice(product);
  const inCart = !availabilityUnconfirmed && cartQuantity > 0 && !choiceRequired;
  // image_hd в списке товаров API отдаёт null намеренно — в цепочке он лишний
  const gallery = useProductCardGallery(product.id, product.thumbnail || product.image, product.card_gallery);
  const swatches = toSwatches(product);
  const availability = availabilityOf(product);
  const unavailable = availabilityUnconfirmed || (!variableParent && availability.status === 'out');
  // Как в Price: зачёркнутая цена видна, когда old_price задан
  const onSale = product.old_price != null;
  const unified = product.review_summary;
  const hasUnified = unified !== undefined;
  const displayRating = hasUnified ? unified?.rating ?? 0 : product.rating;
  const incomplete = hasUnified && unified?.count == null;
  const validCount = (value: number | null | undefined) => typeof value === 'number' && Number.isSafeInteger(value) && value >= 0 ? value : 0;
  const displayCount = hasUnified ? unified?.count ?? unified?.published_count
    ?? (validCount(product.selected_reviews_count) + validCount(product.reviews_count)) : product.reviews_count;
  const hasRating = !availabilityUnconfirmed && displayCount > 0 && Number.isFinite(displayRating) && displayRating >= 1 && displayRating <= 5;
  // The selected marketplace subset supplies a count, never a substitute
  // average. Don't expose a partial total when either source is unknown, or
  // transfer a sibling's selection to a variable parent card.
  const selectedCount = product.selected_reviews_count;
  const totalCount = hasUnified ? (!availabilityUnconfirmed && displayCount > 0 ? displayCount : null) : !variableParent && !availabilityUnconfirmed
    && typeof selectedCount === 'number' && Number.isSafeInteger(selectedCount) && selectedCount > 0
    && Number.isSafeInteger(product.reviews_count) && product.reviews_count >= 0
    && Number.isSafeInteger(selectedCount + product.reviews_count)
    ? selectedCount + product.reviews_count : null;

  const handleCartClick = (e: React.MouseEvent) => {
    e.preventDefault();
    e.stopPropagation();

    if (choiceRequired) {
      navigate(`/product/${product.slug}`);
      return;
    }
    // Уже в корзине — кнопка ведёт в неё, количество меняется счётчиком слева
    if (inCart) {
      openCart();
      return;
    }
    void onAddToCart?.(product.id);
  };

  // Не блокируем и не ждём сервер: количество приходит из кэша, клики копятся в useCart. market-docs/32
  const handleQuantityChange = (next: number) => {
    if (next > cartQuantity) void (onIncreaseCart ?? onAddToCart)?.(product.id);
    else if (next < cartQuantity) void onDecreaseCart?.(product.id);
  };

  // Тексты — из макета, они же подпись кнопки для читалки
  const favoriteLabel = isFavorite ? 'Удалить из избранного' : 'Добавить в избранное';
  const compareLabel = isInCompare ? 'Удалить из сравнения' : 'Добавить в сравнение';

  const handleFavoriteClick = (e: React.MouseEvent) => {
    e.preventDefault();
    e.stopPropagation();
    onToggleFavorite?.(product);
  };

  const handleCompareClick = (e: React.MouseEvent) => {
    e.preventDefault();
    e.stopPropagation();
    onToggleCompare?.(product);
  };

  const handleProductLinkClick = (e: React.MouseEvent<HTMLAnchorElement>) => {
    if (e.defaultPrevented) return;
    // Открытие в новой вкладке оставляем стандартным и без индикатора
    if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button !== 0) return;
    // Индикатор только если переход реально долгий, иначе лишнее мигание
    navigationLoaderTimerRef.current = window.setTimeout(() => {
      setShowNavigationLoader(true);
    }, 180);
  };

  return (
    <div
      data-listing-page={listingPage}
      {...gallery.eventHandlers}
      className={cn(
        'storefront-listing-card group relative isolate',
        // Приподнятая карточка идёт поверх соседних — иначе её тень подрезает следующая
        '[@media(hover:hover)]:hover:z-10',
        className,
      )}
    >
      {/* Под курсором карточка приподнимается целиком — вместе с названием и ценой.
          Двигаем обёртку, а не корень: место карточки в сетке остаётся на месте, соседние
          не разъезжаются, и курсор у нижней кромки не выпадает из неё (иначе дрожь). */}
      <div
        className={cn(
          PRODUCT_CARD_LAYOUT.stack,
          'transition-transform duration-slow ease-out motion-reduce:transition-none',
          '[@media(hover:hover)_and_(prefers-reduced-motion:no-preference)]:group-hover:-translate-y-1.5',
        )}
      >
        {/* Наведение: тень глубже обычной — карточка поднялась над страницей (market-docs/53) */}
        <div
          className={cn(
            PRODUCT_CARD_LAYOUT.media,
            'border-surface-stroke/[0.08] transition-shadow duration-slow ease-out motion-reduce:transition-none [@media(hover:hover)]:group-hover:shadow-lifted',
          )}
          ref={gallery.media}
        >
          <ProductCardGallery gallery={gallery} priority={priority} />

          <div className={cn(OVERLAY, 'flex items-start justify-between')}>
            {availabilityUnconfirmed ? (
              <Badge variant="info" size="sm" className="storefront-card-stock">Наличие уточняется</Badge>
            ) : product.stock_label ? (
              <Badge variant="info" size="sm" className="storefront-card-stock">
                {product.stock_label}
              </Badge>
            ) : (
              <span />
            )}

            {/* relative: обе подсказки встают по правому краю пары кнопок — иначе на узкой
                карточке подсказка сравнения уходит за левый край фото */}
            <div className="storefront-card-stock-actions relative flex items-center gap-2">
              {onToggleCompare && (
                <Tooltip text={compareLabel} alignToParent>
                  {/* Нажатое сравнение по макету не красится — состояние видно по подписи */}
                  <IconButton
                    label={compareLabel}
                    variant="card"
                    elevated
                    onClick={handleCompareClick}
                  >
                    <ArrowLeftRight className="size-5" />
                  </IconButton>
                </Tooltip>
              )}
              {onToggleFavorite && (
                <Tooltip text={favoriteLabel} alignToParent>
                  <IconButton
                    label={favoriteLabel}
                    variant="card"
                    isActive={isFavorite}
                    elevated
                    onClick={handleFavoriteClick}
                  >
                    <Heart className="size-5" />
                  </IconButton>
                </Tooltip>
              )}
            </div>
          </div>

          <div className={cn(OVERLAY, 'flex items-center justify-between gap-1')}>
            {inCart ? (
              <QuantityStepper
                className="storefront-card-quantity"
                value={cartQuantity}
                min={0}
                max={availability.maxQuantity}
                onChange={handleQuantityChange}
              />
            ) : (
              <span />
            )}

            {inCart ? (
              <button
                type="button"
                aria-label="Перейти в корзину"
                onClick={handleCartClick}
                className={IN_CART_BUTTON}
              >
                <ShoppingCart className="size-5" aria-hidden="true" />
                <ChevronsRight className="size-5" aria-hidden="true" />
              </button>
            ) : (
              (onAddToCart || choiceRequired) && (
                <IconButton
                  label={choiceRequired ? 'Выбрать вариант' : 'В корзину'}
                  variant="yellow"
                  elevated
                  disabled={unavailable}
                  onClick={handleCartClick}
                >
                  <ShoppingCart className="size-5" />
                </IconButton>
              )
            )}
          </div>

          {showNavigationLoader && (
            <div className="pointer-events-none absolute inset-0 z-20 flex items-center justify-center bg-surface/45">
              <div className="size-8 animate-spin rounded-full border-2 border-surface-border border-t-brand-green" />
            </div>
          )}
        </div>

        <div className={PRODUCT_CARD_LAYOUT.body}>
          {/* after:inset-0 растягивает ссылку на всю карточку, не вкладывая в неё кнопки */}
          <div className="flex items-center gap-2">
          <ProductLink
            to={`/product/${product.slug}`}
            onClick={handleProductLinkClick}
            onClickCapture={gallery.onLinkClickCapture}
            onKeyDown={gallery.onLinkKeyDown}
            aria-keyshortcuts={gallery.hydrated && gallery.sources.length > 1 ? 'ArrowLeft ArrowRight' : undefined}
            className={cn(
              PRODUCT_CARD_LAYOUT.title,
              'min-w-0 flex-1 peer/title text-ink outline-none after:absolute after:inset-0 focus-visible:underline',
            )}
          >
            {gallery.hydrated && gallery.sources.length > 1 && (
              <span aria-hidden="true" data-card-gallery-gesture
                className="absolute inset-x-0 top-0 z-[1] aspect-square [touch-action:pan-y_pinch-zoom]"
                {...gallery.gestureHandlers} />
            )}
            <span className="relative z-10 block w-fit max-w-full truncate" data-product-title>{product.name}</span>
          </ProductLink>
          {hasRating && <span role="img" aria-label={`Средняя оценка ${formatRating(displayRating)} из 5`}
            data-product-rating className="inline-flex shrink-0 items-center gap-1 text-14 font-semibold tabular-nums text-ink">
            <Star aria-hidden="true" className="size-4 fill-brand-yellow text-brand-yellow" />
            {formatRating(displayRating)}
          </span>}
          <span
            aria-hidden="true"
            className={cn(
              'pointer-events-none invisible absolute inset-x-0 z-30 mt-7 translate-y-1 break-words rounded-lg bg-brand-green px-3 py-2 text-12 text-ink-inverse',
              'opacity-0 transition-[opacity,transform,visibility] duration-150 motion-reduce:transform-none motion-reduce:duration-0',
              '[@media(hover:hover)]:peer-has-[[data-product-title]:hover]/title:visible',
              '[@media(hover:hover)]:peer-has-[[data-product-title]:hover]/title:translate-y-0',
              '[@media(hover:hover)]:peer-has-[[data-product-title]:hover]/title:opacity-100',
              '[@media(hover:hover)]:peer-has-[[data-product-title]:hover]/title:delay-500',
              'peer-focus-visible/title:visible peer-focus-visible/title:translate-y-0 peer-focus-visible/title:opacity-100 peer-focus-visible/title:delay-500',
            )}
          >
            {product.name}
          </span>
          </div>

          {totalCount !== null && (
            <span data-product-review-count className="text-12 leading-none text-ink-secondary tabular-nums">
              {totalCount} {plural(totalCount, incomplete ? ['доступная оценка', 'доступные оценки', 'доступных оценок'] : ['оценка', 'оценки', 'оценок'])}
            </span>
          )}

          <div className={PRODUCT_CARD_LAYOUT.pricing}>
            {availabilityUnconfirmed || isUnconfiguredKit(product) ? (
              <span className="text-16 font-medium text-ink-secondary">Цена уточняется</span>
            ) : (
              <Price
                value={product.price}
                oldValue={product.old_price ?? undefined}
                from={variableParent}
                shrinkOnNarrowDesktop
              />
            )}
            {swatches.length > 0 && (
              <ColorSwatches
                colors={swatches}
                limit={onSale ? 2 : 4}
                mobileLimit={onSale ? 2 : 3}
                className="shrink-0"
              />
            )}
          </div>
        </div>
      </div>
    </div>
  );
}

function areEqual(prev: ProductCardProps, next: ProductCardProps): boolean {
  return (
    prev.availabilityUnconfirmed === next.availabilityUnconfirmed &&
    prev.product.id === next.product.id &&
    prev.product.price === next.product.price &&
    prev.product.rating === next.product.rating &&
    prev.product.reviews_count === next.product.reviews_count &&
    prev.product.selected_reviews_count === next.product.selected_reviews_count &&
    prev.product.review_summary?.rating === next.product.review_summary?.rating &&
    prev.product.review_summary?.count === next.product.review_summary?.count &&
    prev.product.review_summary?.published_count === next.product.review_summary?.published_count &&
    (prev.product.review_summary === undefined) === (next.product.review_summary === undefined) &&
    prev.product.is_bundle_configured === next.product.is_bundle_configured &&
    prev.product.old_price === next.product.old_price &&
    prev.product.in_stock === next.product.in_stock &&
    prev.product.available_to_order === next.product.available_to_order &&
    prev.product.is_variable === next.product.is_variable &&
    prev.product.is_variant === next.product.is_variant &&
    prev.product.first_available_variant_id === next.product.first_available_variant_id &&
    prev.product.stock === next.product.stock &&
    prev.product.stock_label === next.product.stock_label &&
    prev.product.thumbnail === next.product.thumbnail &&
    prev.product.image === next.product.image &&
    sameCardGallery(prev.product.card_gallery, next.product.card_gallery) &&
    prev.product.colors === next.product.colors &&
    prev.product.palette === next.product.palette &&
    prev.cartQuantity === next.cartQuantity &&
    prev.isFavorite === next.isFavorite &&
    prev.isInCompare === next.isInCompare &&
    prev.className === next.className &&
    prev.priority === next.priority
  );
}

export default memo(ProductCard, areEqual);
