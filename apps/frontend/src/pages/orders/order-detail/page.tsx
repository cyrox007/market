import { useState, useEffect, useCallback, useRef, useId } from 'react';
import { useParams, Link, useLocation, useSearchParams } from 'react-router-dom';
import { api, type Order } from '../../../lib/api';
import { consumeGuestOrderLink } from '../../../lib/guest-order-access';
import OrderStatusBadge from '../../../components/orders/OrderStatusBadge';
import OrderTracking from '../../../components/orders/OrderTracking';
import OrderProgress from '../../../components/orders/OrderProgress';
import OrderPaymentStatus from '../../../components/orders/OrderPaymentStatus';
import OrderItemsList from '../../../components/orders/OrderItemsList';
import { formatDate } from '../../../utils/orderUtils';
import { useAuth } from '../../../hooks/useAuth';
import { useCartPanel } from '../../../contexts/cart-panel-context';
import {
  buildPaymentUrl,
  closePaymentTab,
  isOnlineCardPaymentMethod,
  openPaymentInNewTab,
  preparePaymentTab,
  showPaymentTabError,
  type GatewayClientConfig,
} from '../../../utils/paymentUtils';
import Icon from '../../../components/ui/icons/Icon';
import { useSWRConfig } from 'swr';
import { apiErrorMessage } from '../../../lib/api-error';
import { runSessionTask } from '../../../lib/session-queue';
import backIcon from '../../../components/orders/assets/FiChevronLeft.svg';
import chevron from '../../../components/orders/assets/FiChevronRight.svg';
import truck from '../../../components/orders/assets/FiTruck.svg';
import person from '../../../components/orders/assets/FiUser.svg';
import clock from '../../../components/orders/assets/FiClock.svg';
import { Button, Modal } from '../../../components/ui/primitives';
import { PAGE_CONTAINER } from '../../../lib/layout';

export default function OrderDetail() {
  const search = useLocation().state?.ordersSearch;
  const ordersUrl = typeof search === 'string' && search.startsWith('?') ? `/orders${search}` : '/orders';
  const { openCart } = useCartPanel();
  const { mutate } = useSWRConfig();
  const reasonId = useId();
  const headingRef = useRef<HTMLHeadingElement>(null);
  const cancelPending = useRef(false);
  const repeatPending = useRef(false);
  const profilePending = useRef(false);
  const [isCancelling, setIsCancelling] = useState(false);
  const [isRepeating, setIsRepeating] = useState(false);
  const [cancelError, setCancelError] = useState('');
  const [reasonError, setReasonError] = useState('');
  const [profileError, setProfileError] = useState('');
  const [repeatError, setRepeatError] = useState('');
  const { id } = useParams<{ id: string }>();
  const [searchParams, setSearchParams] = useSearchParams();
  const { user, updateProfile } = useAuth();
  const [order, setOrder] = useState<Order | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [showCancelModal, setShowCancelModal] = useState(false);
  const [cancellationReason, setCancellationReason] = useState('');
  const [showSyncModal, setShowSyncModal] = useState(false);
  const [savedProfile, setSavedProfile] = useState(false);
  const [isUpdating, setIsUpdating] = useState(false);
  const [isPaymentLoading, setIsPaymentLoading] = useState(false);
  const [isPaymentChecking, setIsPaymentChecking] = useState(false);
  const [paymentError, setPaymentError] = useState<string | null>(null);
  const [secondsLeft, setSecondsLeft] = useState<number | null>(null);
  const openedPaymentRef = useRef(false);
  const paymentReturn = searchParams.get('payment') === 'success';
  const serverTimeOffsetRef = useRef(0);

  useEffect(() => {
    if (id) {
      const cleanUrl = consumeGuestOrderLink(Number(id), window.location.href);
      if (cleanUrl) window.history.replaceState(window.history.state, '', cleanUrl);
      if (!paymentReturn) void loadOrder(parseInt(id));
    }
  }, [id]);

  useEffect(() => {
    if (!id || !paymentReturn) return;
    let active = true;
    let retry: number | undefined;

    const check = async (attempt: number) => {
      try {
        const { order: verified } = await api.orders.refreshPaymentStatus(Number(id));
        if (!active) return;
        const serverTimeMs = Date.parse(verified.server_time ?? '');
        serverTimeOffsetRef.current = Number.isFinite(serverTimeMs) ? serverTimeMs - Date.now() : 0;
        setError(null);
        setOrder(verified);
        setIsLoading(false);
        if (verified.can_pay && attempt < 2) {
          retry = window.setTimeout(() => void check(attempt + 1), 11000);
          return;
        }
      } catch {
        if (active) void loadOrder(Number(id));
      }
      if (active) setIsPaymentChecking(false);
    };

    setIsPaymentChecking(true);
    void check(0);
    return () => {
      active = false;
      window.clearTimeout(retry);
      setIsPaymentChecking(false);
    };
  }, [id, paymentReturn]);

  useEffect(() => {
    if (!order || !(order.cooling_until || order.payment_deadline_at)) {
      setSecondsLeft(null);
      return;
    }

    const computeSecondsLeft = (): number => {
      const deadlineMs = Date.parse((order.cooling_until || order.payment_deadline_at) as string);
      const diffMs = deadlineMs - Date.now() - serverTimeOffsetRef.current;
      return Math.max(0, Math.floor(diffMs / 1000));
    };

    setSecondsLeft(computeSecondsLeft());

    const countdownTimer = window.setInterval(() => {
      setSecondsLeft(computeSecondsLeft());
    }, 1000);

    return () => window.clearInterval(countdownTimer);
  }, [order?.status, order?.id, order?.payment_deadline_at, order?.cooling_until]);

  useEffect(() => {
    if (isPaymentChecking || !order || !['awaiting_payment', 'manager_processing', 'assembling'].includes(order.status)) return;

    // Редкий heartbeat, чтобы не дёргать API слишком часто.
    const pollTimer = window.setInterval(() => {
      loadOrder(order.id, true);
    }, 30000);

    return () => window.clearInterval(pollTimer);
  }, [order?.status, order?.id, isPaymentChecking]);

  useEffect(() => {
    if (!order || !(order.cooling_until || order.payment_deadline_at)) return;

    // Точечное обновление в момент дедлайна (с небольшим буфером),
    // чтобы быстро увидеть переход в "Отменён" без частого polling.
    const deadlineMs = new Date((order.cooling_until || order.payment_deadline_at) as string).getTime();
    const nowMs = Date.now() + serverTimeOffsetRef.current;
    const delayMs = Math.max(0, deadlineMs - nowMs + 2000);

    const timeoutId = window.setTimeout(() => {
      loadOrder(order.id, true);
    }, delayMs);

    return () => window.clearTimeout(timeoutId);
  }, [order?.status, order?.id, order?.payment_deadline_at, order?.cooling_until]);

  // Проверяем данные синхронизации из sessionStorage
  useEffect(() => {
    const syncDataStr = sessionStorage.getItem('checkout_sync_data');
    if (syncDataStr && order && user) {
      try {
        const data = JSON.parse(syncDataStr);
        // Проверяем, что это данные для текущего заказа
        if (data.orderId === order.id) {
          setShowSyncModal(true);
          // Удаляем данные из sessionStorage
          sessionStorage.removeItem('checkout_sync_data');
        }
      } catch (e) {
        console.error('Failed to parse sync data:', e);
      }
    }
  }, [order, user]);

  const loadOrder = async (orderId: number, background = false) => {
    if (!background) {
      setIsLoading(true);
      setError(null);
    }
    try {
      const response = await api.orders.get(orderId);
      const serverTimeMs = Date.parse(response.order.server_time ?? '');
      serverTimeOffsetRef.current = Number.isFinite(serverTimeMs) ? serverTimeMs - Date.now() : 0;
      setOrder(response.order);
    } catch (err: any) {
      console.error('Failed to load order:', err);
      if (!background) setError('Не удалось загрузить заказ');
    } finally {
      if (!background) setIsLoading(false);
    }
  };

  /** Открыть страницу оплаты (эквайринг Райффайзен) для заказа с оплатой картой онлайн */
  const openPaymentPage = useCallback(async () => {
    if (!order?.id) return;
    const paymentTab = preparePaymentTab();
    setIsPaymentLoading(true);
    setPaymentError(null);
    try {
      const config = await api.orders.getPaymentConfig(order.id);
      const paymentUrl = buildPaymentUrl(
        config.gateway_client_config as GatewayClientConfig,
        config,
      );
      if (!openPaymentInNewTab(paymentUrl, paymentTab)) {
        const msg = 'Не удалось открыть вкладку оплаты. Разрешите всплывающие окна для сайта.';
        showPaymentTabError(paymentTab, msg);
        setPaymentError(msg);
      }
    } catch (err: any) {
      console.error('Failed to get payment config:', err);
      const msg = err?.data?.message || err?.message || 'Не удалось открыть оплату';
      showPaymentTabError(paymentTab, msg);
      closePaymentTab(paymentTab);
      setPaymentError(msg);
    } finally {
      setIsPaymentLoading(false);
    }
  }, [order?.id]);

  const canPayOnline = !isPaymentChecking &&
    (order?.can_pay ?? (isOnlineCardPaymentMethod(order?.payment_method) && order?.status === 'awaiting_payment'));

  const formatCountdown = (seconds: number | null) => {
    if (seconds === null) return '—';
    const mins = Math.floor(seconds / 60);
    const secs = seconds % 60;
    return `${mins}:${String(secs).padStart(2, '0')}`;
  };

  const shouldShowCountdown =
    order?.status === 'awaiting_payment' && secondsLeft !== null && secondsLeft > 0;

  // Авто-открытие оплаты после редиректа с чекаута (openPayment=1)
  useEffect(() => {
    if (!order || searchParams.get('openPayment') !== '1' || openedPaymentRef.current) return;
    if (!(order.can_pay ?? (isOnlineCardPaymentMethod(order.payment_method) && order.status === 'awaiting_payment'))) {
      setSearchParams((prev) => {
        const next = new URLSearchParams(prev);
        next.delete('openPayment');
        return next;
      });
      return;
    }
    openedPaymentRef.current = true;
    setSearchParams((prev) => {
      const next = new URLSearchParams(prev);
      next.delete('openPayment');
      return next;
    });
    openPaymentPage();
  }, [order, searchParams, setSearchParams, openPaymentPage]);

  const handleCancelOrder = async () => {
    if (!order || cancelPending.current) return;
    const reason = cancellationReason.trim();
    const request = !order.can_be_cancelled;
    if (request && reason.length < 3) {
      setReasonError('Укажите причину обращения — не менее 3 символов.');
      document.getElementById(reasonId)?.focus();
      return;
    }
    cancelPending.current = true;
    setIsCancelling(true);
    setCancelError('');
    try {
      if (request) {
        const response = await api.orders.requestCancellation(order.id, reason);
        setOrder({ ...order, cancellation_request: response.request });
      } else {
        const response = await api.orders.cancel(order.id, reason ? { comment: reason } : undefined);
        setOrder({ ...order, ...response.order });
      }
      setShowCancelModal(false);
      setCancellationReason('');
      headingRef.current?.focus();
      await loadOrder(order.id, true);
    } catch (problem) {
      const field = (problem as { data?: { errors?: { reason?: string[] } } })?.data?.errors?.reason?.[0];
      if (field) {
        setReasonError(field);
        document.getElementById(reasonId)?.focus();
      } else {
        setCancelError(apiErrorMessage(problem, 'Не удалось отменить заказ. Попробуйте ещё раз.'));
      }
    } finally {
      cancelPending.current = false;
      setIsCancelling(false);
    }
  };

  const handleRepeatOrder = async () => {
    if (!order || repeatPending.current) return;
    repeatPending.current = true;
    setIsRepeating(true);
    setRepeatError('');
    try {
      const response = await runSessionTask(() => api.orders.repeat(order.id));
      void mutate((key) => key === '/api/cart' || (typeof key === 'string' && key.startsWith('/api/cart?')));
      openCart(response.skipped_count > 0
        ? { notice: 'Некоторые товары из заказа пропущены, потому что они недоступны.' }
        : undefined);
    } catch (problem) {
      setRepeatError(apiErrorMessage(problem, 'Не удалось повторить заказ. Попробуйте ещё раз.'));
    } finally {
      repeatPending.current = false;
      setIsRepeating(false);
    }
  };

  const profileAddress = order?.address;
  const profileNeedsUpdate = !!(user && order && (
    (order.contact_name && user.name !== order.contact_name) ||
    (order.contact_phone && user.phone !== order.contact_phone)
  ));
  const canSaveProfile = user && !savedProfile && (profileNeedsUpdate || profileAddress?.directory_external_id);
  const handleUpdateProfile = async () => {
    if (!order || !user || profilePending.current) return;
    profilePending.current = true;
    setIsUpdating(true);
    setProfileError('');
    try {
      if (profileNeedsUpdate) {
        await updateProfile({
          ...(order.contact_name ? { name: order.contact_name } : {}),
          ...(order.contact_phone ? { phone: order.contact_phone } : {}),
        });
      }
      const directoryId = profileAddress?.directory_external_id;
      if (profileAddress && directoryId) {
        const address = profileAddress;
        const { data: saved } = await api.addresses.list();
        const alreadySaved = saved.some((entry) =>
          entry.id === address.id || (
            entry.directory_external_id === address.directory_external_id &&
            (entry.apartment ?? '') === (address.apartment ?? '') &&
            (entry.entrance ?? '') === (address.entrance ?? '')
          ),
        );
        if (!alreadySaved) {
          await api.addresses.create({
            title: 'Адрес доставки',
            directory_external_id: directoryId,
            apartment: address.apartment || undefined,
            entrance: address.entrance || undefined,
          });
        }
      }
      setShowSyncModal(false);
      setSavedProfile(true);
      headingRef.current?.focus();
    } catch (problem) {
      setProfileError(apiErrorMessage(problem, 'Не удалось сохранить данные в профиль. Попробуйте ещё раз.'));
    } finally {
      profilePending.current = false;
      setIsUpdating(false);
    }
  };

  if (isLoading) {
    return (
      <div className="min-h-screen bg-white">
        <div className="max-w-7xl mx-auto px-4 py-6">
          <div className="text-center py-12">
            <div className="inline-block animate-spin rounded-full h-12 w-12 border-b-2 border-yellow"></div>
            <p className="mt-4 text-gray-600">Загрузка заказа...</p>
          </div>
        </div>
      </div>
    );
  }

  if (error || !order) {
    return (
      <div className={`${PAGE_CONTAINER} py-12 max-vsm:py-8 text-ink`}>
          <div className="rounded-card bg-surface-grey p-10 max-md:p-6 max-vsm:p-5" role="alert">
            <h1 className="font-display text-32 max-vsm:text-24 font-bold mb-6">
              {error || 'Заказ не найден'}
            </h1>
            <div className="flex flex-wrap gap-3 max-vsm:flex-col">
              <Button to={ordersUrl} size="lg" className="max-vsm:w-full">
                Вернуться к заказам
              </Button>
              {error && (
                <Button
                  onClick={() => id && loadOrder(parseInt(id))}
                  variant="outline"
                  size="lg"
                  className="max-vsm:w-full"
                >
                  Попробовать снова
                </Button>
              )}
            </div>
          </div>
      </div>
    );
  }

  const managerAction = order.manager_contact?.primary_action;
  const pickup = order.delivery_type === 'pickup';
  const address = order.address;
  const deliveryAddress = address && [
    address.full_address || [address.city, address.street, address.house].filter(Boolean).join(', '),
    address.apartment && `кв. ${address.apartment}`,
    address.entrance && `подъезд ${address.entrance}`,
  ].filter(Boolean).join(', ');
  const fulfillmentAddress = pickup
    ? order.fulfillment?.address_directory?.label || order.fulfillment?.address
    : deliveryAddress;
  const deliverySchedule = [
    order.delivery_date && formatDate(order.delivery_date),
    order.delivery_time,
  ].filter(Boolean).join(', ');
  const itemCount = order.items?.reduce((count, item) => count + item.quantity, 0);
  const panel = 'rounded-popover bg-surface-grey p-6 max-vsm:p-4';

  return (
    <div className={`${PAGE_CONTAINER} flex flex-col gap-6 pb-16 pt-6 text-ink`}>
      <nav aria-label="Хлебные крошки" className="flex flex-wrap items-center gap-2 text-14 max-vsm:text-12">
        <Link to="/" className="hover:text-brand-green">Главная</Link>
        {user && <>
          <img src={chevron} alt="" />
          <Link to="/account" className="hover:text-brand-green">Профиль</Link>
        </>}
        <img src={chevron} alt="" />
        <Link to={ordersUrl} className="hover:text-brand-green">Мои заказы</Link>
        <img src={chevron} alt="" className="max-md:hidden" />
        <span aria-current="page" className="text-ink-secondary max-md:hidden">Заказ № {order.number}</span>
      </nav>

      <header className="flex flex-wrap items-center gap-x-3 gap-y-3">
        <div className="flex min-w-0 items-center gap-3 max-vsm:w-full">
          <Link to={ordersUrl} aria-label="Вернуться к заказам" className="grid size-6 shrink-0 place-items-center rounded-full focus-visible:ring-2 focus-visible:ring-brand-green">
            <img src={backIcon} alt="" />
          </Link>
          <h1 ref={headingRef} tabIndex={-1} className="break-words font-display text-36 font-bold tracking-tight max-vsm:text-24">Заказ № {order.number}</h1>
        </div>
        <div className="flex flex-wrap items-center gap-3 md:mr-auto vsm:max-md:ml-auto">
          {order.presentation ? (
            <span className={`rounded-pill px-2.5 py-1 text-12 font-medium ${order.presentation.group === 'cancelled' ? 'bg-brand-red/10 text-brand-red' : 'bg-brand-green/10 text-brand-green'}`}>
              {order.presentation.status.label}
            </span>
          ) : <OrderStatusBadge status={order.status} />}
          <time dateTime={order.created_at} className="text-14 text-ink-secondary">
            от {formatDate(order.created_at).replace(/\s*г\.$/, '')}
          </time>
        </div>
      </header>

      <div className="space-y-6 empty:hidden">
        {order.cooling_until && order.status === 'manager_processing' && (
          <div className="mb-6 rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-amber-900">
            <p>В обработке у менеджера. Период охлаждения: {formatCountdown(secondsLeft)}.</p>
            <p>До {new Date(order.cooling_until).toLocaleTimeString('ru-RU')} заказ можно отменить самостоятельно. Затем — через обращение в поддержку.</p>
            {order.payment_status === 'paid' ? <p>Оплата получена.</p> : isPaymentChecking ? <p role="status">Проверяем оплату в банке…</p> : order.can_pay ? <p>Оплатите заказ до окончания этого срока, иначе он будет отменён.</p> : null}
          </div>
        )}
        {order.cancellation_request && <p role="status" className="mb-4">{order.cancellation_request.status === 'resolved'
          ? 'Заявка на отмену рассмотрена. Статус заказа и возврата обновляется отдельно.'
          : order.cancellation_request.status === 'review' ? 'Заявка на отмену рассматривается менеджером.' : 'Обращение об отмене передано менеджеру.'}</p>}
        {!order.presentation?.payment.refund_label && order.refund_task && <p role="status" className="mb-4">{order.refund_task.status === 'completed' ? 'Обращение по возврату обработано. Состояние оплаты проверяйте отдельно.' : 'Возврат оплаты обрабатывается. Отмена заказа не означает мгновенного зачисления денег.'}</p>}

        {order.status === 'awaiting_payment' && (
          <div className="mb-6 rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-amber-900">
            {shouldShowCountdown ? (
              <p className="font-medium">
                Ожидаем оплату. До автоматической отмены: {formatCountdown(secondsLeft)}
              </p>
            ) : (
              <p className="font-medium">
                Ожидаем оплату. Оплата не поступила вовремя — сейчас идёт автоматическая отмена и
                возврат остатков.
              </p>
            )}
            <p className="text-sm mt-1">
              Если оплата не будет подтверждена в течение 10 минут, заказ будет переведён в
              «Отменён», а товары вернутся на склад.
            </p>
          </div>
        )}

        {order.status === 'cancelled' && order.cancelled_due_to_unpaid_timeout && (
          <div className="mb-6 rounded-lg border border-red-300 bg-red-50 px-4 py-3 text-red-800">
            Заказ аннулирован автоматически из-за неоплаты. Остатки товаров возвращены на склад.
          </div>
        )}

        {/* Tracking */}
        {order.presentation?.progress.length ? (
          <OrderProgress presentation={order.presentation} detail={!pickup ? deliverySchedule : undefined} />
        ) : order.status_history && order.status_history.length > 0 ? (
          <div className="mb-8">
            <h2 className="text-2xl font-bold mb-4">Отслеживание заказа</h2>
            <OrderTracking statusHistory={order.status_history} currentStatus={order.status} />
          </div>
        ) : null}
      </div>

      <div className="grid items-start gap-6 md:grid-cols-[minmax(0,1fr)_minmax(280px,320px)]">
        <div className="min-w-0 space-y-6">
          {/* Items */}
          {order.items && order.items.length > 0 && (
            <section className={panel}>
              <h2 className="mb-3 text-20 font-semibold">Состав заказа</h2>
              {order.bundle_snapshot && (
                <div className="mb-4 rounded-xl border border-red-100 bg-red-50 p-4 text-sm">
                  <strong>Комплект × {order.bundle_snapshot.bundle_quantity}</strong>
                  <p className="mt-1 text-gray-700">
                    Все перечисленные ниже SKU оформлены как один комплект. Состав и цены
                    зафиксированы на момент покупки и не изменяются при редактировании каталога.
                  </p>
                </div>
              )}
              <OrderItemsList items={order.items} />
            </section>
          )}

          <section className={panel}>
            <h2 className="mb-4 text-20 font-semibold">{pickup ? 'Самовывоз' : 'Доставка'}</h2>
            <dl className="space-y-4">
              <div className="flex items-start gap-3">
                <img src={truck} alt="" />
                <div>
                  <dt className="text-14 text-ink-secondary">{pickup ? 'Пункт самовывоза' : 'Курьером'}</dt>
                  {pickup && <dd>{order.fulfillment?.name || order.fulfillment?.warehouse_name}</dd>}
                  {fulfillmentAddress && <dd>{fulfillmentAddress}</dd>}
                </div>
              </div>
              <div className="flex items-start gap-3">
                <img src={person} alt="" />
                <div>
                  <dt className="text-14 text-ink-secondary">Получатель</dt>
                  <dd>{[order.contact_name, order.contact_phone].filter(Boolean).join(', ')}</dd>
                  {order.contact_email && <dd className="break-all text-14 text-ink-secondary">{order.contact_email}</dd>}
                </div>
              </div>
              {!pickup && deliverySchedule && (
                <div className="flex items-start gap-3">
                  <img src={clock} alt="" />
                  <div>
                    <dt className="text-14 text-ink-secondary">Дата доставки</dt>
                    <dd>{deliverySchedule}</dd>
                  </div>
                </div>
              )}
            </dl>
            {(order.shipping_location || order.shipping_method || order.delivery_handling_type ||
              order.requires_assembly || !!order.additional_services?.length || order.comment) && (
              <details className="mt-4">
                <summary className="cursor-pointer text-14 text-ink-secondary">Дополнительная информация</summary>
                <div className="mt-3 space-y-4 text-14">
                  {order.shipping_location && (
                    <div>
                      <span className="text-gray-600 block mb-1">Локация доставки:</span>
                      <p className="font-medium">{order.shipping_location.name}</p>
                    </div>
                  )}

                  {order.shipping_method && (
                    <div>
                      <span className="text-gray-600 block mb-1">Метод доставки:</span>
                      <p className="font-medium">
                        {order.shipping_method.carrier?.name &&
                          `${order.shipping_method.carrier.name} — `}
                        {order.shipping_method.name}
                      </p>
                    </div>
                  )}

                  {order.delivery_handling_type && (
                    <div>
                      <span className="text-gray-600 block mb-1">Тип обработки доставки:</span>
                      <p className="font-medium">{order.delivery_handling_type.name}</p>
                      {order.delivery_floor && (
                        <p className="text-sm text-gray-500 mt-1">Этаж: {order.delivery_floor}</p>
                      )}
                    </div>
                  )}

                  {order.shipping_method && (
                    <>
                      {order.shipping_method.delivery_days_min ||
                      order.shipping_method.delivery_days_max ? (
                        <div>
                          <span className="text-gray-600 block mb-1">Срок доставки:</span>
                          <p className="font-medium">
                            {order.shipping_method.delivery_days_min &&
                            order.shipping_method.delivery_days_max
                              ? `${order.shipping_method.delivery_days_min}-${order.shipping_method.delivery_days_max} дн.`
                              : order.shipping_method.delivery_days_min
                                ? `от ${order.shipping_method.delivery_days_min} дн.`
                                : `до ${order.shipping_method.delivery_days_max} дн.`}
                          </p>
                        </div>
                      ) : null}
                      {order.shipping_method.free_delivery_threshold && (
                        <div>
                          <span className="text-gray-600 block mb-1">Порог бесплатной доставки:</span>
                          <p className="font-medium">
                            от {order.shipping_method.free_delivery_threshold.toLocaleString('ru-RU')} ₽
                          </p>
                        </div>
                      )}
                    </>
                  )}

                  {order.requires_assembly && (
                    <div>
                      <span className="text-gray-600 block mb-1">Сборка:</span>
                      <p className="font-medium">Требуется</p>
                    </div>
                  )}

                  {order.additional_services && order.additional_services.length > 0 && (
                    <div>
                      <span className="text-gray-600 block mb-2">Дополнительные услуги:</span>
                      <div className="space-y-2">
                        {order.additional_services.map((service) => (
                          <div
                            key={service.id}
                            className="flex items-center justify-between bg-white rounded-lg p-3 border border-gray-200"
                          >
                            <div className="flex items-center gap-3">
                              {service.icon && (
                                <Icon name={service.icon} className="size-[1em] text-xl text-red-600" />
                              )}
                              <span className="font-medium">{service.name}</span>
                            </div>
                            <span className="font-medium text-gray-700">
                              {service.price_type === 'from'
                                ? `от ${service.price?.toLocaleString('ru-RU') || 0} ₽`
                                : service.price_type === 'custom'
                                  ? 'По договоренности'
                                  : `${service.price?.toLocaleString('ru-RU') || 0} ₽`}
                            </span>
                          </div>
                        ))}
                      </div>
                    </div>
                  )}

                  {order.comment && (
                    <div>
                      <span className="text-gray-600 block mb-1">Комментарий:</span>
                      <p className="font-medium">{order.comment}</p>
                    </div>
                  )}
                </div>
              </details>
            )}
          </section>
        </div>

        {/* Total */}
        <section className={panel}>
          <h2 className="mb-3 text-20 font-semibold">Сумма заказа</h2>
          <div className="space-y-3 text-14">
            <div className="flex justify-between">
              <span className="text-ink-secondary">Товары{itemCount ? `, ${itemCount} шт.` : ''}</span>
              <span className="font-medium">{order.subtotal.toLocaleString('ru-RU')} ₽</span>
            </div>
            {order.delivery_cost > 0 && (
              <div className="flex justify-between">
                <span className="text-ink-secondary">Доставка курьером</span>
                <span className="font-medium">{order.delivery_cost.toLocaleString('ru-RU')} ₽</span>
              </div>
            )}
            {order.assembly_cost > 0 && (
              <div className="flex justify-between">
                <span className="text-gray-600">Сборка:</span>
                <span className="font-medium">{order.assembly_cost.toLocaleString('ru-RU')} ₽</span>
              </div>
            )}
            {order.additional_services && order.additional_services.length > 0 && (
              <>
                {order.additional_services.map((service) => {
                  const servicePrice = service.price || 0;
                  if (servicePrice === 0 && service.price_type !== 'custom') return null;
                  return (
                    <div key={service.id} className="flex justify-between">
                      <span className="text-gray-600">{service.name}:</span>
                      <span className="font-medium">
                        {service.price_type === 'from'
                          ? `от ${servicePrice.toLocaleString('ru-RU')} ₽`
                          : service.price_type === 'custom'
                            ? 'По договоренности'
                            : `${servicePrice.toLocaleString('ru-RU')} ₽`}
                      </span>
                    </div>
                  );
                })}
              </>
            )}
            <div className="flex justify-between border-t border-surface-border pt-3">
              <span className="text-20 font-semibold">Итого</span>
              <span className="text-20 font-semibold">
                {order.total.toLocaleString('ru-RU')} ₽
              </span>
            </div>
            <OrderPaymentStatus order={order} />
          </div>

          {paymentError && <p role="alert" className="mt-3 text-14 text-brand-red">{paymentError}</p>}
          <div className="mt-3 flex flex-col gap-1">
            {canPayOnline && (
              <Button onClick={openPaymentPage} isLoading={isPaymentLoading} shape="rounded" size="lg" fullWidth>
                {isPaymentLoading ? 'Открываем оплату…' : 'Оплатить заказ'}
              </Button>
            )}
            {managerAction && (
              <Button href={managerAction.url} shape="rounded" size="lg" fullWidth className="shadow-btn">
                Связаться с менеджером
              </Button>
            )}
            {repeatError && <p role="alert" className="text-14 text-brand-red">{repeatError}</p>}
            {user && <Button onClick={handleRepeatOrder} isLoading={isRepeating} variant="ghost" size="sm">Повторить заказ</Button>}
            {canSaveProfile && (
              <Button onClick={() => { setProfileError(''); setShowSyncModal(true); }} variant="ghost" size="sm">
                Сохранить данные в профиль
              </Button>
            )}
            {(order.can_be_cancelled || (order.can_request_cancellation && !order.cancellation_request)) && (
              <Button onClick={() => { setCancelError(''); setReasonError(''); setShowCancelModal(true); }} variant="outline" shape="rounded" size="sm">
                {order.can_be_cancelled ? 'Отменить заказ' : 'Подать заявку на отмену'}
              </Button>
            )}
          </div>
        </section>
      </div>

      <Modal
        open={showSyncModal}
        onClose={() => { if (!profilePending.current) setShowSyncModal(false); }}
        title="Сохранить данные в профиль?"
        footer={
          <div className="flex flex-wrap justify-end gap-3">
            <Button shape="rounded" variant="outline" disabled={isUpdating} onClick={() => setShowSyncModal(false)}>Назад</Button>
            <Button shape="rounded" isLoading={isUpdating} onClick={handleUpdateProfile}>Сохранить</Button>
          </div>
        }
      >
        <div className="space-y-4 text-14 text-ink-secondary">
          {profileNeedsUpdate && (
            <div className="space-y-2 rounded-btn bg-surface-grey p-4">
              <p>Контактные данные из заказа появятся в вашем профиле.</p>
              {order.contact_name && user?.name !== order.contact_name && <p>Имя: {order.contact_name}</p>}
              {order.contact_phone && user?.phone !== order.contact_phone && <p>Телефон: {order.contact_phone}</p>}
            </div>
          )}
          {profileAddress?.directory_external_id && <p>Адрес доставки из заказа будет доступен при следующих покупках.</p>}
          {profileError && <p role="alert" className="text-brand-red">{profileError}</p>}
        </div>
      </Modal>

      <Modal
        open={showCancelModal}
        onClose={() => { if (!cancelPending.current) setShowCancelModal(false); }}
        title={order.can_be_cancelled ? 'Отменить заказ?' : 'Обращение об отмене'}
        footer={
          <div className="flex flex-wrap justify-end gap-3">
            <Button shape="rounded" variant="outline" disabled={isCancelling} onClick={() => setShowCancelModal(false)}>Назад</Button>
            <Button shape="rounded" isLoading={isCancelling} onClick={handleCancelOrder}>
              {order.can_be_cancelled ? 'Отменить заказ' : 'Отправить обращение'}
            </Button>
          </div>
        }
      >
        <div className="space-y-4 text-14">
          <p className="text-ink-secondary">
            {order.can_be_cancelled
              ? `Вы уверены, что хотите отменить заказ №${order.number}?`
              : 'Период самостоятельной отмены завершился. Менеджер рассмотрит вашу заявку, пока заказ остаётся в работе.'}
          </p>
          <div>
            <label htmlFor={reasonId} className="mb-2 block font-medium">Причина</label>
            <textarea
              id={reasonId}
              aria-required={!order.can_be_cancelled}
              aria-invalid={!!reasonError}
              aria-describedby={reasonError ? `${reasonId}-error` : undefined}
              value={cancellationReason}
              onChange={(event) => {
                setCancellationReason(event.target.value);
                setReasonError('');
              }}
              disabled={isCancelling}
              maxLength={1000}
              rows={3}
              className="block w-full rounded-btn border border-surface-border p-3 focus-visible:outline-brand-green"
            />
            {reasonError && <p id={`${reasonId}-error`} role="alert" className="mt-1 text-brand-red">{reasonError}</p>}
          </div>
          {cancelError && <p role="alert" className="text-brand-red">{cancelError}</p>}
        </div>
      </Modal>
    </div>
  );
}
