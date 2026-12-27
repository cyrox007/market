import { RegionContext } from '../../../contexts/region-context';
﻿import { isOnlineCardPaymentMethod } from '../../../utils/paymentUtils';
import { useCallback, useContext, useEffect, useMemo, useRef, useState, type FormEvent } from 'react';
import { useLocation, useNavigate, useSearchParams } from 'react-router-dom';
import {
  api,
  type Address,
  type BundlePricedComponent,
  type Cart,
  type PaymentMethod,
  type PickupOption,
  type ProductDetail,
  type PreparedOfferQuote,
  type PreparedOfferItem,
  type ProductColorRow,
  type WarehouseQuote,
  type User,
} from '../../../lib/api';
import { useCart } from '../../../hooks/useCart';
import { useAuth } from '../../../hooks/useAuth';
import { runSessionRead, runSessionTask } from '../../../lib/session-queue';
import { cartPanelTotals } from '../../../components/cart/cartPanelModel';
import type { CheckoutContact } from '../components/CheckoutContacts';
import { checkoutContactErrors, normalizeCheckoutPhone } from '../contactValidation';

export const selectable = (method?: PaymentMethod) =>
  !!method && method.is_active !== false && !method.is_coming_soon && method.selectable !== false;
type Prepared = {
  mode?: 'prepared_offer_checkout';
  offer_id?: number;
  colors?: ProductColorRow[];
  items: Array<{ product_id: number; quantity: number }>;
  subtotal: number;
  unit_price?: number;
  priced_components?: BundlePricedComponent[];
  offer_items?: PreparedOfferItem[];
  pricing_signature?: string;
};
const contactFrom = (user: User | null | undefined, phone: string, email: string): CheckoutContact => {
  return {
    lastName: user?.last_name ?? '',
    firstName: user?.first_name ?? '',
    middleName: user?.patronymic ?? '',
    phone,
    email,
  };
};

/** Quote rows must correspond to the entire local cart, not just its subtotal.
 * The server signature also distinguishes a changed saved offer or bundle composition. */
export function matchesCartQuote(cart: Cart | null | undefined, quote: WarehouseQuote): boolean {
  const rows = quote.priced_cart_items;
  if (quote.cart_composition_signature && quote.cart_composition_signature !== cart?.cart_composition_signature) return false;
  if (!rows) return !quote.cart_composition_signature; // Compatibility with pre-signature responses.
  const items = cart?.items ?? [];
  return rows.length === items.length && new Set(rows.map(row => row.id)).size === rows.length
    && rows.every(row => items.some(item => item.id === row.id && item.quantity === row.quantity
      && (row.product_id === undefined || row.product_id === item.product_id)
      && (row.private_offer_id === undefined || row.private_offer_id === (item.private_offer_id ?? null))));
}

export function useWarehouseCheckout() {
  const { cart, reloadCart, isLoading, error: cartError } = useCart();
  const { user } = useAuth();
  const [search] = useSearchParams();
  const navigate = useNavigate();
  const location = useLocation();
  const regionContext = useContext(RegionContext);
  const locality = regionContext?.locality;
  const regionId = regionContext?.getRegionId() ?? undefined;
  const rawOffer = search.get('offer');
  const offerContext = rawOffer && /^\d+$/.test(rawOffer) ? rawOffer : null;
  const product = Number(search.get('product_id'));
  const bundleId = Number(search.get('bundle_id'));
  const primarySkuId = Number(search.get('primary_sku_id'));
  const quantity = Number(search.get('quantity') || 1);
  const isPreparedOffer = search.get('prepared') === '1';
  const preparedOfferId = Number(offerContext);
  const isBundle = !isPreparedOffer && Number.isSafeInteger(bundleId) && bundleId > 0;
  const direct = isPreparedOffer || isBundle || (Number.isSafeInteger(product) && product > 0);
  const directKey = `${isPreparedOffer}:${product}:${bundleId}:${primarySkuId}:${quantity}:${offerContext || ''}:${regionId ?? ''}`;
  const [preparation, setPreparation] = useState<{ key: string; data: Prepared } | null>(null);
  const prepared = preparation?.key === directKey ? preparation.data : null;
  const setPrepared = (data: Prepared) => setPreparation({ key: directKey, data });
  const prepare = useCallback<() => Promise<Prepared>>(
    () =>
      isPreparedOffer
        ? (Number.isSafeInteger(preparedOfferId) && preparedOfferId > 0 ? api.orders.prepareOffer(preparedOfferId, regionId) : Promise.reject(new Error('Invalid prepared offer')))
        : isBundle
        ? api.orders.prepareBundle(bundleId, primarySkuId, quantity, regionId, offerContext)
        : api.orders.prepare(product, quantity, regionId, offerContext),
    [isPreparedOffer, preparedOfferId, isBundle, bundleId, primarySkuId, product, quantity, regionId, offerContext],
  );
  const [directProduct, setDirectProduct] = useState<ProductDetail | null>(null);
  const items = useMemo(
    () =>
      direct
        ? prepared?.items || []
        : (cart?.items || []).map((item) => ({
            product_id: item.product_id,
            quantity: item.quantity,
          })),
    [direct, prepared, cart?.items],
  );
  const itemsKey = JSON.stringify(items);
  const cartCompositionKey = !direct ? JSON.stringify([cart?.cart_composition_signature, cart?.items.map(item => [item.id, item.product_id, item.quantity, item.private_offer_id])]) : null;
  const [methods, setMethods] = useState<PaymentMethod[]>([]);
  const [payment, setPayment] = useState('');
  const [mode, setMode] = useState<'delivery' | 'pickup'>('delivery');
  const [building, setBuilding] = useState<string | null>(null);
  const [addressId, setAddressId] = useState<number | null>(null);
  const [points, setPoints] = useState<{ key: string; data: PickupOption[] | null } | null>(null);
  const [pickupAttempt, setPickupAttempt] = useState(0);
  const pickupFrom = locality?.externalId || building || null;
  const preparedPickupMode = isPreparedOffer ? mode : null;
  const pickupKey = JSON.stringify([pickupFrom, itemsKey, pickupAttempt, isPreparedOffer ? directKey : null, isPreparedOffer ? prepared?.pricing_signature : null, preparedPickupMode]);
  const pickupResult = points?.key === pickupKey ? points : null;
  const pickup = pickupResult?.data ?? [];
  const pickupLoading = !!pickupFrom && items.length > 0 && !pickupResult;
  const pickupFailed = pickupResult?.data === null;
  const [point, setPoint] = useState('');
  const pickupPoint = pickup.find((p) => `${p.warehouse_id}:${p.store_id || ''}` === point);
  const crossSourcePickup = mode === 'pickup' && !!pickupPoint?.requires_source_confirmation;
  const availableMethods = crossSourcePickup ? methods.filter(method => method.code === 'cash') : methods;
  useEffect(() => {
    if (crossSourcePickup && payment !== 'cash') setPayment(availableMethods.find(selectable)?.code || '');
  }, [crossSourcePickup, payment, methods]);
  const [warehouse, setWarehouse] = useState<number | null>(null);
  const [assembly, setAssembly] = useState(false);
  const [handling, setHandling] = useState<number | null>(null);
  const [floor, setFloor] = useState(1);
  const [additional, setAdditional] = useState<number[]>([]);
  const [details, setDetails] = useState({ apartment: '', entrance: '', intercom: '' });
  const oneClick = (
    location.state as { oneClick?: { name?: string; phone?: string; comment?: string } } | null
  )?.oneClick;
  const [contact, setContact] = useState(() =>
    contactFrom(
      oneClick?.name ? null : user,
      oneClick?.phone || user?.phone || '',
      user?.email || '',
    ),
  );
  const editedContact = useRef(false);
  const [contactValidationAttempted, setContactValidationAttempted] = useState(false);
  const updateContact = (value: CheckoutContact) => {
    editedContact.current = true;
    setContact(value);
  };
  useEffect(() => {
    if (user && !editedContact.current && !oneClick)
      setContact(contactFrom(user, user.phone || '', user.email || ''));
  }, [user, oneClick]);
  const [marketingOptIn, setMarketingOptIn] = useState(false);
  const [comment, setComment] = useState(oneClick?.comment || '');
  const [busy, setBusy] = useState(false);
  const submitting = useRef(false);
  const [quoteRevision, setQuoteRevision] = useState(0);
  const [failedQuoteKey, setFailedQuoteKey] = useState<string | null>(null);
  const [refreshFailed, setRefreshFailed] = useState(false);
  const reconcileAttempts = useRef(0);
  const [error, setError] = useState('');
  const [acceptedPrice, setAcceptedPrice] = useState<string | null>(null);
  const [forcedReview, setForcedReview] = useState(false);
  const [pickupReview, setPickupReview] = useState(false);
  const destination = useMemo(
    () => (addressId ? { address_id: addressId } : { directory_external_id: building }),
    [addressId, building],
  );
  const quoteKey = JSON.stringify([
    mode,
    addressId,
    building,
    direct,
    direct ? directKey : null,
    isPreparedOffer ? prepared?.pricing_signature : null,
    regionId,
    itemsKey,
    cartCompositionKey,
    warehouse,
    assembly,
    handling,
    floor,
    additional,
    quoteRevision,
  ]);
  const [calculation, setCalculation] = useState<{ key: string; data: WarehouseQuote } | null>(
    null,
  );
  const quote = calculation?.key === quoteKey && (direct || matchesCartQuote(cart, calculation.data)) ? calculation.data : null;
  const [calculatingKey, setCalculatingKey] = useState<string | null>(null);
  const calculating = mode === 'delivery' && calculatingKey === quoteKey;
  const selected = quote?.available ? quote.selected : null;
  const services = selected?.service_options;
  const subtotal = direct ? prepared?.subtotal || 0 : cart?.subtotal || 0;
  const effectiveSubtotal = quote?.subtotal ?? subtotal;
  const fulfillment =
    mode === 'delivery' ? (selected?.total_fulfillment_cost ?? null) : pickupPoint ? 0 : null;
  const total = effectiveSubtotal + (fulfillment ?? 0);
  const baseSignature = direct ? prepared?.pricing_signature : cart?.pricing_signature;
  const effectiveSignature = quote?.pricing_signature ?? baseSignature;
  // Signature covers line identities/unit prices, not just subtotal.
  const basePriceKey = items.length ? `${subtotal}:${baseSignature ?? ''}` : null;
  const effectivePriceKey = items.length ? `${effectiveSubtotal}:${effectiveSignature ?? ''}` : null;
  useEffect(() => {
    if (basePriceKey !== null) setAcceptedPrice(previous => previous ?? basePriceKey);
  }, [basePriceKey]);
  const priceReady = !!effectivePriceKey && (!isPreparedOffer || !!effectiveSignature) && !calculating && !busy && !refreshFailed
    && (mode === 'delivery' ? !!selected : !!pickupPoint);
  const needsReview = forcedReview || (acceptedPrice !== null && effectivePriceKey !== null && acceptedPrice !== effectivePriceKey);
  function confirmNewPrice() {
    if (!priceReady || !needsReview || !effectivePriceKey) return;
    setAcceptedPrice(effectivePriceKey);
    setForcedReview(false);
    setPickupReview(false);
  }
  const hasUnavailable = !direct && cartPanelTotals(cart?.items ?? []).hasUnavailable;

  useEffect(() => {
    let active = true;
    api.paymentMethods
      .list()
      .then((response) => {
        if (active) {
          const checkoutMethods = response.data.filter(
            (method) =>
              method.code === 'cash' ||
              isOnlineCardPaymentMethod(method.code) ||
              method.is_coming_soon,
          );
          setMethods(checkoutMethods);
          setPayment(checkoutMethods.find(selectable)?.code || '');
        }
      })
      .catch(() => {
        if (active) setError('Не удалось загрузить способы оплаты.');
      });
    return () => {
      active = false;
    };
  }, []);
  useEffect(() => {
    if (!direct) return;
    let active = true;
    setDirectProduct(null);
    runSessionTask(prepare)
      .then((response) => {
        if (active) {
          if (isPreparedOffer && (!('offer_id' in response) || response.offer_id !== preparedOfferId || !response.pricing_signature || !('offer_items' in response))) {
            setPreparation(null);setError('Предложение недоступно.');return;
          }
          setPreparation({ key: directKey, data: response });
          setError('');
        }
      })
      .catch(() => {
        if (active) setError(isPreparedOffer ? 'Персональное предложение недоступно. Обратитесь к менеджеру.' : 'Товар или состав комплекта недоступен или изменился.');
      });
    // Метаданные нужны только для строки в деталях, цены берём из подготовки/расчёта.
    if (!isPreparedOffer && api.products?.get)
      api.products
        .get(String(isBundle ? primarySkuId || bundleId : product))
        .then((response) => {
          if (active) setDirectProduct(response.product);
        })
        .catch(() => {});
    return () => {
      active = false;
    };
  }, [direct, directKey, prepare, isPreparedOffer, isBundle, bundleId, primarySkuId, product]);
  useEffect(() => {
    let active = true;
    setPoint('');
    if (items.length && pickupFrom && (!isPreparedOffer || preparedPickupMode === 'pickup'))
      runSessionRead(() => isPreparedOffer ? api.shipping.pickupPreparedOffer(preparedOfferId, pickupFrom) : api.shipping.pickupOptions(items, pickupFrom))
        .then((response) => {
          if (active) {
            if (isPreparedOffer) {
              const latest = 'prepared_offer' in response ? response.prepared_offer as PreparedOfferQuote : null;
              if (!latest || latest.offer_id !== preparedOfferId || !latest.pricing_signature) { setPoints({key:pickupKey,data:null}); return; }
              if (latest.pricing_signature !== prepared?.pricing_signature) {
                setForcedReview(true);
                if (++reconcileAttempts.current>2) {setRefreshFailed(true);setPoints({key:pickupKey,data:null});setError('Предложение изменяется. Повторите расчёт.');return;}
                setPreparation({key:directKey,data:latest});
                setCalculation(null);
                return;
              }
            }
            if (isPreparedOffer) {reconcileAttempts.current=0;setRefreshFailed(false);}
            setPoints({ key: pickupKey, data: response.pickup });
          }
        })
        .catch(() => {
          if (active) setPoints({ key: pickupKey, data: null });
        });
    return () => {
      active = false;
    };
  }, [pickupKey, pickupFrom, items, isPreparedOffer, preparedOfferId, directKey, prepared?.pricing_signature, preparedPickupMode]);
  useEffect(() => {
    if (mode !== 'delivery' || (!building && !addressId) || !items.length) {
      setCalculatingKey(null);
      return;
    }
    let active = true;
    setCalculatingKey(quoteKey);
    setCalculation(null);
    setFailedQuoteKey(null);
    const quoteRequest = {
        ...destination,
        region_id: regionId,
        ...(isPreparedOffer ? { prepared_offer_id: preparedOfferId } : direct ? { items } : {}),
        ...(isBundle ? { bundle_id: bundleId, primary_sku_id: primarySkuId, bundle_quantity: quantity } : {}),
        warehouse_id: warehouse,
        requires_assembly: assembly,
        delivery_handling_type_id: handling,
        delivery_floor: floor,
        additional_services: additional.map((id) => ({ id })),
    };
    // A cart changed in another tab must be reloaded, not patched by price.
    async function reconcileCart() {
      setForcedReview(true);
      setCalculation(null);
      if (++reconcileAttempts.current > 2) {
        setRefreshFailed(true);
        setFailedQuoteKey(quoteKey);
        setError('Состав корзины изменился. Повторите расчёт.');
        return;
      }
      try {
        await reloadCart();
        if (active) {
          setRefreshFailed(false);
          setQuoteRevision(revision => revision + 1);
        }
      } catch {
        if (active) {
          setRefreshFailed(true);
          setFailedQuoteKey(quoteKey);
          setError('Не удалось обновить корзину. Повторите расчёт.');
        }
      }
    }
    runSessionRead(() => direct && offerContext ? api.shipping.quote(quoteRequest, offerContext) : api.shipping.quote(quoteRequest))
      .then(async (response) => {
        if (active) {
          if (!direct && !matchesCartQuote(cart, response)) { await reconcileCart(); return; }
          if (isPreparedOffer) {
            const latest=response.prepared_offer;
            if (!latest || latest.offer_id !== preparedOfferId || !latest.pricing_signature || response.pricing_signature !== latest.pricing_signature) {
              setRefreshFailed(true);setFailedQuoteKey(quoteKey);setError('Не удалось подтвердить состав предложения. Повторите расчёт.');return;
            }
            if (latest.pricing_signature !== prepared?.pricing_signature) {
              setForcedReview(true);setCalculation(null);
              if (++reconcileAttempts.current>2) {setRefreshFailed(true);setFailedQuoteKey(quoteKey);setError('Предложение изменяется. Повторите расчёт.');return;}
              setPreparation({key:directKey,data:latest});
              return;
            }
          }
          reconcileAttempts.current = 0;
          setRefreshFailed(false);
          setCalculation({ key: quoteKey, data: response });
          setError(
            response.available
              ? ''
              : response.reason_code === 'address_point_unknown'
                ? 'Не удалось найти адрес на карте. Уточните адрес.'
                : 'Доставка по выбранному адресу недоступна для всего заказа.',
          );
        }
      })
      .catch(async (problem) => {
        if (!active) return;
        if (!direct && problem?.status === 422 && (problem.data?.errors?.cart ||
            (Array.isArray(problem.data?.priced_cart_items) && !matchesCartQuote(cart, problem.data)))) {
          await reconcileCart(); return;
        }
        setCalculation(null);
        setFailedQuoteKey(quoteKey);
        if (problem?.status === 422 && problem?.data?.available === false && Number.isFinite(problem.data.subtotal) && Array.isArray(problem.data.options)) {
          if (direct || matchesCartQuote(cart, problem.data)) setCalculation({ key: quoteKey, data: problem.data });
        }
        setError(problem?.data?.reason || problem?.data?.message || 'Не удалось рассчитать доставку.');
      })
      .finally(() => {
        if (active) setCalculatingKey(null);
      });
    return () => {
      active = false;
    };
  }, [
    quoteKey,
    mode,
    building,
    addressId,
    items,
    destination,
    direct,
    isBundle,
    isPreparedOffer,
    preparedOfferId,
    directKey,
    prepared?.pricing_signature,
    bundleId,
    primarySkuId,
    quantity,
    regionId,
    offerContext,
    warehouse,
    assembly,
    handling,
    floor,
    additional,
    reloadCart,
  ]);

  function selectBuilding(id: string | null) {
    setAddressId(null);
    setBuilding(id);
    setWarehouse(null);
    setHandling(null);
    setAdditional([]);
    setAssembly(false);
  }
  function selectAddress(address: Address) {
    setAddressId(address.id > 0 ? address.id : null);
    setBuilding(address.directory_external_id || null);
    setDetails({
      apartment: address.apartment || '',
      entrance: address.entrance || '',
      intercom: address.intercom || '',
    });
    setFloor(Math.max(1, Number(address.floor) || 1));
    setWarehouse(null);
    setHandling(null);
    setAdditional([]);
    setAssembly(false);
  }
  const canSubmit =
    !refreshFailed &&
    !needsReview &&
    acceptedPrice !== null &&
    (!isPreparedOffer || !!effectiveSignature) &&
    (direct || !cartError) &&
    !busy &&
    !calculating &&
    !!items.length &&
    !hasUnavailable &&
    selectable(availableMethods.find((method) => method.code === payment)) &&
    (mode === 'delivery' ? !!selected && !!(building || addressId) : !!pickupPoint);
  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!canSubmit || submitting.current) return;
    setContactValidationAttempted(true);
    const contactErrors = checkoutContactErrors(contact);
    const firstInvalid = Object.keys(contactErrors)[0];
    if (firstInvalid) {
      event.currentTarget.querySelector<HTMLInputElement>(`input[name="${firstInvalid}"]`)?.focus();
      return;
    }
    submitting.current = true;
    setBusy(true);
    setError('');
    try {
      const payload = {
          contact_name: [contact.lastName, contact.firstName, contact.middleName]
            .map((part) => part.trim())
            .filter(Boolean)
            .join(' '),
          contact_phone: normalizeCheckoutPhone(contact.phone),
          contact_email: contact.email.trim(),
          payment_method: payment,
          delivery_type: mode,
          expected_subtotal: effectiveSubtotal,
          ...(effectiveSignature ? { expected_pricing_signature: effectiveSignature, expected_fulfillment_cost: fulfillment ?? 0 } : {}),
          region_id: regionId,
          ...(comment.trim() ? { comment: comment.trim() } : {}),
          ...(isPreparedOffer ? { prepared_offer_id: preparedOfferId } : direct ? { items } : {}),
          ...(isBundle
            ? { bundle_id: bundleId, primary_sku_id: primarySkuId, bundle_quantity: quantity }
            : {}),
          accept_offer: true,
          accept_personal_data: true,
          ...(!user && marketingOptIn ? { marketing_opt_in: true } : {}),
          ...(mode === 'delivery'
            ? {
                ...destination,
                warehouse_id: selected!.warehouse_id,
                delivery_details: details,
                requires_assembly: assembly || !!services?.assembly.required,
                delivery_handling_type_id: handling,
                delivery_floor: floor,
                additional_services: additional.map((id) => ({ id })),
              }
            : { warehouse_id: pickupPoint!.warehouse_id, store_id: pickupPoint!.store_id, pickup_directory_external_id: pickupFrom!,
                ...(pickupPoint!.pickup_signature ? { expected_pickup_signature: pickupPoint!.pickup_signature } : {}) }),
      };
      const response = await runSessionTask(() => direct && offerContext ? api.orders.create(payload, offerContext) : api.orders.create(payload));
      if (!response.order) throw new Error('Заказ не получен.');
      navigate(`/orders/${response.order.id}${response.order.can_pay ? '?openPayment=1' : ''}`);
      if (!direct) void reloadCart().catch(() => {});
    } catch (problem) {
      const p = problem as {
        status?: number;
        data?: { message?: string; code?: string; errors?: Record<string, string[]> };
      };
      if (p.status === 409) {
        setForcedReview(true);
        setCalculation(null);
        if (mode === 'pickup') {
          setPoint('');
          setPoints(null);
          setPickupAttempt((attempt) => attempt + 1);
          if (p.data?.code === 'pickup_changed') setPickupReview(true);
        }
        try {
          if (direct) setPrepared(await runSessionTask(prepare));
          else await reloadCart();
          setRefreshFailed(false);
        } catch {
          setPreparation(null);
          setRefreshFailed(true);
        }
        setWarehouse(null);
        setQuoteRevision((revision) => revision + 1);

      } else {
        if (isPreparedOffer && (p.status === 404 || (p.status === 422 && p.data?.errors?.offer_items))) {setPreparation(null);setCalculation(null);setPoint('');setRefreshFailed(true);}
        if (p.status === 503) {
          setCalculation(null);
          setFailedQuoteKey(quoteKey);
          setPoints({ key: pickupKey, data: null });
          setPoint('');
        }
        setError(
          Object.values(p.data?.errors || {})
            .flat()
            .join(' ') ||
            p.data?.message ||
            'Не удалось создать заказ.',
        );
      }
    } finally {
      submitting.current = false;
      setBusy(false);
    }
  }
  return {
    cart,
    user,
    isLoading,
    direct,
    isPreparedOffer,
    isBundle,
    prepared,
    directProduct,
    items,
    methods: availableMethods,
    payment,
    setPayment,
    mode,
    setMode,
    building,
    addressId,
    selectBuilding,
    selectAddress,
    pickup,
    pickupFrom,
    pickupLoading,
    pickupFailed,
    retryPickup: () => {if(isPreparedOffer){reconcileAttempts.current=0;setRefreshFailed(false);}setPickupAttempt((attempt) => attempt + 1);},
    pickupPoint,
    point,
    setPoint,
    quote,
    selected,
    services,
    subtotal: effectiveSubtotal,
    total,
    fulfillment,
    warehouse,
    setWarehouse,
    assembly,
    setAssembly,
    handling,
    setHandling,
    floor,
    setFloor,
    additional,
    setAdditional,
    contact,
    legacyContactName: oneClick?.name || (!user?.first_name && !user?.last_name ? user?.name : undefined),
    contactValidationAttempted,
    setContact: updateContact,
    comment,
    setComment,
    marketingOptIn,
    setMarketingOptIn,
    details,
    setDetails,
    busy,
    calculating,
    error: [!direct && cartError, error, needsReview ? (pickupReview ? 'Срок самовывоза изменился. Проверьте новые условия и подтвердите заказ повторно.' : 'Цена изменилась. Проверьте сумму и подтвердите заказ повторно.') : ''].filter(Boolean).join(' '),
    needsReview,
    pickupReview,
    canConfirmPrice: priceReady,
    confirmNewPrice,
    quoteFailed: mode === 'delivery' && failedQuoteKey === quoteKey,
    retryQuote: () => { reconcileAttempts.current = 0; setRefreshFailed(false); setQuoteRevision((revision) => revision + 1); },
    hasUnavailable,
    canSubmit,
    submit,
  };
}
export type CheckoutState = ReturnType<typeof useWarehouseCheckout>;
