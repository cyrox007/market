import { PWA_NETWORK_UNAVAILABLE } from './pwa-client';
import type { DimensionKey } from './catalog-query';
import { checkoutIdempotencyKey } from './checkout-idempotency';
import { guestOrderHeaders, saveGuestOrderToken } from './guest-order-access';
import { retryWithoutDirectory, toProductDetailSearch, toProductListSearch, type ProductDetailReadParams } from './product-list-search';
import { markSessionChanged } from './session-queue';
import {
  createApiHttpError,
  createInvalidApiResponseError,
  createRateLimitCooldownError,
  getRateLimitCooldownMs,
  isJsonContentType,
  rememberRateLimitCooldown,
  retryAfterMsFromResponse,
} from './api-error';

const API_BASE_URL = import.meta.env.VITE_API_BASE_URL || 'http://localhost:8000/api/v1';

const API_TIMEOUT_MS = 20_000;

// Очередь сессии и вход не обрываем: сервер доработает запрос и запишет сессию поверх следующего
const NO_TIMEOUT_PREFIXES = ['/cart', '/wishlist', '/compare', '/counters', '/orders', '/auth', '/storefront/bootstrap'];

const needsTimeout = (endpoint: string) =>
  !NO_TIMEOUT_PREFIXES.some(
    (prefix) =>
      endpoint === prefix || endpoint.startsWith(`${prefix}/`) || endpoint.startsWith(`${prefix}?`),
  );

type ApiResponseMode = 'json' | 'jpeg' | 'json-or-empty';

async function fetchAPI<T>(endpoint: string, options?: RequestInit, privateOffer?: string | null, responseMode: ApiResponseMode = 'json'): Promise<T> {
  // Убеждаемся, что endpoint начинается с /, а API_BASE_URL не заканчивается на /
  const cleanEndpoint = endpoint.startsWith('/') ? endpoint : `/${endpoint}`;
  const cleanBaseUrl = API_BASE_URL.endsWith('/') ? API_BASE_URL.slice(0, -1) : API_BASE_URL;
  const url = endpoint.startsWith('http') ? endpoint : `${cleanBaseUrl}${cleanEndpoint}`;
  const method = options?.method?.toUpperCase() ?? 'GET';

  if (typeof window !== 'undefined') {
    const cooldownMs = getRateLimitCooldownMs(cleanEndpoint, method);
    if (cooldownMs > 0) throw createRateLimitCooldownError(cooldownMs);
  }

  const controller = !options?.signal && needsTimeout(cleanEndpoint) ? new AbortController() : null;
  const timeoutId = controller ? setTimeout(() => controller.abort(), API_TIMEOUT_MS) : undefined;
  try {
    const result = await request<T>(url, { ...options, signal: controller?.signal ?? options?.signal }, cleanEndpoint, method, privateOffer, responseMode);
    if (method !== 'GET' && method !== 'HEAD') {
      const path = cleanEndpoint.split('?')[0];
      if (/^\/cart(?:\/|$)/.test(path) || path === '/orders') markSessionChanged('cart');
      else if (/^\/wishlist(?:\/|$)/.test(path)) markSessionChanged('wishlist');
      else if (/^\/compare(?:\/|$)/.test(path)) markSessionChanged('compare');
      else if (['/auth/login', '/auth/logout', '/auth/register', '/auth/profile'].includes(path)) markSessionChanged('auth');
    }
    return result;
  } catch (err) {
    if (controller?.signal.aborted) {
      throw Object.assign(new Error(`API Timeout after ${API_TIMEOUT_MS}ms`), { status: 504 });
    }
    throw err;
  } finally {
    clearTimeout(timeoutId);
  }
}

async function request<T>(
  url: string,
  options: RequestInit,
  endpoint: string,
  method: string,
  privateOffer?: string | null,
  responseMode: ApiResponseMode = 'json',
): Promise<T> {
  // Product reads bind the offer to their SWR key rather than a later browser location.
  const offer = privateOffer === undefined && typeof window !== 'undefined'
    ? new URLSearchParams(window.location.search).get('offer')
    : privateOffer;
  let response: Response;
  try { response = await fetch(url, {
    ...options,
    ...(__MARKET_PWA_ENABLED__ ? { cache: 'no-store' as const } : {}),
    headers: {
      ...(typeof FormData !== 'undefined' && options.body instanceof FormData ? {} : { 'Content-Type': 'application/json' }),
      Accept: 'application/json',
      ...(offer && /^\d+$/.test(offer) ? { 'X-Private-Price-Context': offer } : {}),
      ...options?.headers,
    },
    credentials: 'include', // Для поддержки Sanctum cookie-based auth
  }); } catch (error) {
    if (__MARKET_PWA_ENABLED__ && typeof window !== 'undefined' && error instanceof TypeError && !options?.signal?.aborted) {
      window.dispatchEvent(new Event(PWA_NETWORK_UNAVAILABLE));
    }
    throw error;
  }
  const responseHeaders = { get: (name: string) => response.headers?.get?.(name) ?? null };

  if (!response.ok) {
    let errorData: any = null;
    if (isJsonContentType(responseHeaders.get('content-type'))) {
      try {
        errorData = await response.json();
      } catch {
        // Некорректное JSON-тело не должно скрывать HTTP-статус.
      }
    }

    const retryAfterMs =
      response.status === 429 ? retryAfterMsFromResponse(responseHeaders, errorData) : undefined;
    const error = createApiHttpError(
      response.status,
      response.statusText,
      errorData,
      retryAfterMs,
    );

    if (response.status === 429 && typeof window !== 'undefined') {
      rememberRateLimitCooldown(endpoint, method, error.retryAfterMs ?? 60_000);
    }
    throw error;
  }

  const contentType = responseHeaders.get('content-type');
  if (responseMode === 'json-or-empty' && response.status === 204) return undefined as T;
  if (responseMode === 'jpeg') {
    if (contentType?.split(';', 1)[0].trim().toLowerCase() !== 'image/jpeg') throw createInvalidApiResponseError();
    return await response.blob() as T;
  }
  if (contentType && !isJsonContentType(contentType)) {
    throw createInvalidApiResponseError();
  }

  try {
    return await response.json();
  } catch {
    throw createInvalidApiResponseError();
  }
}

/** Местоположение покупателя: регион цен и пункт справочника для складов (market-docs/44) */
export interface LocationParams {
  region_id?: number;
  directory_external_id?: string;
}

const locationSearch = (params?: LocationParams, query = new URLSearchParams()) => {
  if (params?.region_id) query.append('region_id', params.region_id.toString());
  if (params?.directory_external_id)
    query.append('directory_external_id', params.directory_external_id);
  return query.toString() ? `?${query}` : '';
};

const productList = (endpoint: string, params?: LocationParams) =>
  fetchAPI<{ data: Product[] }>(`${endpoint}${locationSearch(params)}`);

export interface CustomerLocality {
  externalId: string;
  name: string;
  label: string;
  source: string;
  kladrCode?: string | null;
  /** Отдаёт GET /localities/{id}; в поиске справочника нет */
  regionExternalId?: string | null;
  latitude?: number | null;
  longitude?: number | null;
  coordinatePrecision?: string | null;
}

/** Ответ `POST /shipping/quote` — то, что нужно странице товара (market-docs/frontend-fulfillment-contract.md) */
export interface ReadyRange {
  days_min: number | null;
  days_max: number | null;
  date_min?: string | null;
  date_max?: string | null;
  /** «Сегодня» / «Завтра» — бэк ставит только при точном сроке 0 / 1 */
  label?: string | null;
  requires_confirmation?: boolean;
  timezone?: string;
  day_type?: 'calendar';
  /** Effective pickup windows of the selected day, in the point's local time; null when unknown. */
  pickup_intervals?: { opens: string; closes: string }[] | null;
  pickup_schedule_kind?: 'regular' | 'shortened' | 'special' | null;
}

export interface ShippingQuote {
  /** false — доставки нет, самовывоз при этом может быть */
  available: boolean;
  selected: { delivery: ReadyRange } | null;
  options: { delivery: ReadyRange }[];
  pickup: { ready: ReadyRange }[];
}

/** Регион справочника адресов (ГАР) — первый шаг выбора пункта */
export interface DirectoryRegion {
  externalId: string;
  name: string;
  label: string;
}

export interface StorefrontSummary {
  user: User | null;
  counters: { cart: number; wishlist: number; compare: number };
}

export interface StorefrontBootstrap extends StorefrontSummary {
  cart: Cart;
  wishlist: { data: WishlistItem[] };
  compare: { products: Product[]; count: number };
}

export interface CustomerNotification {
  id: string;
  type: string;
  schema_version: number;
  title: string;
  body: string;
  occurred_at: string;
  created_at: string;
  read_at: string | null;
  target: { type: string; id: string; web_path: string } | null;
}
export interface CustomerNotificationPage {
  data: CustomerNotification[];
  meta: { next_cursor: string | null; has_more: boolean };
}

export interface SupportConversation { id: string; state: 'new' | 'in_progress' | 'closed'; unread: boolean; updated_at: string }
export interface SupportMessage { id: string; author: 'customer' | 'manager'; body: string; created_at: string }
export interface SupportGuestContact { first_name: string; email: string; last_name?: string; patronymic?: string }
export interface SupportSession { csrf: string; authenticated: boolean; challenge: { id: string; question: string } | null }
export interface SupportMessages { conversation: SupportConversation | null; data: SupportMessage[]; next_before?: string | null; has_more?: boolean; retry?: boolean; poll_after_ms?: number }

export interface VisualizationReference {
  product_id: number; parent_id: number | null; sku: string; name: string; slug: string;
  status: 'candidate' | 'no_own_photo' | 'inherited_photo_only' | 'no_usable_photo' | 'bundle_not_supported';
  references: { media_id: number; source: 'own_catalog_photo'; sha256: string; bytes: number; mime_type: string; width: number; height: number }[];
}
export interface RoomPreparationAvailability {
  preparation_enabled: boolean; generation: 'disabled' | 'unconfigured' | 'available'; csrf_token: string;
  consent_version: string; consent_description: string;
}
export interface RoomPreparation {
  id: string; status: 'uploading' | 'queued' | 'prepared' | 'failed' | 'cancelled'; product_id: number; media_id: number; reference_sha256: string;
  room: { width: number; height: number; bytes: number }; expires_at: string; failure_code: string | null;
  generation: 'disabled' | 'unconfigured' | 'available'; generation_status?: 'queued' | 'submitting' | 'accepted' | 'completed' | 'failed' | 'unknown' | null; generated: boolean; cleanup_pending: boolean;
}

export const api = {
  roomPreparation: {
    availability: (signal?: AbortSignal) => fetchAPI<RoomPreparationAvailability>('/interior-preparations/availability', {signal, cache: 'no-store'}, null),
    references: (productId: number, signal?: AbortSignal) => fetchAPI<VisualizationReference>(`/products/${productId}/visualization-reference`, {signal, cache: 'no-store'}, null),
    projects: (productId: number, signal?: AbortSignal) => fetchAPI<{data: RoomPreparation[]}>(`/interior-preparations?product_id=${productId}`, {signal, cache: 'no-store'}, null),
    create: (photo: File, productId: number, reference: VisualizationReference['references'][number], consentVersion: string, csrfToken: string, key: string, signal?: AbortSignal) => {
      const body = new FormData();
      body.set('photo', photo); body.set('product_id', String(productId)); body.set('media_id', String(reference.media_id));
      body.set('reference_sha256', reference.sha256); body.set('consent', '1'); body.set('consent_version', consentVersion);
      return fetchAPI<RoomPreparation>('/interior-preparations', {method: 'POST', body, signal, cache: 'no-store', headers: {'X-CSRF-TOKEN': csrfToken, 'Idempotency-Key': key}}, null);
    },
    get: (id: string, signal?: AbortSignal) => fetchAPI<RoomPreparation>(`/interior-preparations/${encodeURIComponent(id)}`, {signal, cache: 'no-store'}, null),
    photo: (id: string, signal?: AbortSignal) => fetchAPI<Blob>(`/interior-preparations/${encodeURIComponent(id)}/photo`, {signal, cache: 'no-store'}, null, 'jpeg'),
    result: (id: string, signal?: AbortSignal) => fetchAPI<Blob>(`/interior-preparations/${encodeURIComponent(id)}/result`, {signal, cache: 'no-store'}, null, 'jpeg'),
    cancel: (id: string, csrfToken: string, signal?: AbortSignal) => fetchAPI<{status:'cancelled';cleanup_pending:true} | undefined>(`/interior-preparations/${encodeURIComponent(id)}`, {method:'DELETE', signal, cache: 'no-store', headers:{'X-CSRF-TOKEN':csrfToken}}, null, 'json-or-empty'),
  },

  support: {
    session: (signal?: AbortSignal) => fetchAPI<SupportSession>('/support/session', { method: 'POST', signal }),
    list: (before?: string | null, signal?: AbortSignal) => fetchAPI<{ data: SupportConversation[]; next_before: string | null }>(`/support/conversations${before ? `?before=${encodeURIComponent(before)}` : ''}`, { signal }),
    start: (csrf: string, data: { body: string; nonce: string; challenge_id?: string; answer?: number; guest_contact?: SupportGuestContact }, signal?: AbortSignal) => fetchAPI<{ conversation: SupportConversation }>('/support/conversations', { method: 'POST', headers: { 'X-Support-CSRF': csrf }, body: JSON.stringify(data), signal }),
    messages: (id: string, before?: string | null, signal?: AbortSignal) => fetchAPI<SupportMessages>(`/support/conversations/${encodeURIComponent(id)}/messages${before ? `?before=${encodeURIComponent(before)}` : ''}`, { signal }),
    poll: (id: string, after: string, state: string, signal: AbortSignal) => fetchAPI<SupportMessages>(`/support/conversations/${encodeURIComponent(id)}/messages?${new URLSearchParams({ after, state, wait: state === 'closed' ? '0' : '15' })}`, { signal }),
    send: (id: string, csrf: string, data: { body: string; nonce: string }, signal?: AbortSignal) => fetchAPI<{ message: SupportMessage }>(`/support/conversations/${encodeURIComponent(id)}/messages`, { method: 'POST', headers: { 'X-Support-CSRF': csrf }, body: JSON.stringify(data), signal }),
    read: (id: string, csrf: string, cursor: string, signal?: AbortSignal) => fetchAPI<{ ok: boolean }>(`/support/conversations/${encodeURIComponent(id)}/read`, { method: 'POST', headers: { 'X-Support-CSRF': csrf }, body: JSON.stringify({ cursor }), signal }),
  },
  customerPush: {
    status: () => fetchAPI<PushDeviceStatus>('/notifications/push'),
    subscribe: (ownerId: number, scope: string, subscription: PushSubscriptionJSON) => fetchAPI<{ subscribed: boolean }>('/notifications/push', {
      method: 'POST', body: JSON.stringify({ ...subscription, owner_id: ownerId, scope }),
    }),
    revoke: (ownerId: number, scope: string) => fetchAPI<{ subscribed: boolean; scope: string }>('/notifications/push', {
      method: 'DELETE', body: JSON.stringify({ owner_id: ownerId, scope }),
    }),
    resolve: (action: string) => fetchAPI<{ web_path: string }>('/notifications/push/resolve', {
      method: 'POST', body: JSON.stringify({ action }),
    }),
  },
  customerNotifications: {
    list: (unread: boolean, cursor?: string | null) => {
      const params = new URLSearchParams({ limit: '20', unread_only: unread ? '1' : '0' });
      if (cursor) params.set('cursor', cursor);
      return fetchAPI<CustomerNotificationPage>(`/notifications?${params}`);
    },
    summary: () => fetchAPI<{ unread_count: number }>('/notifications/summary'),
    read: (id: string, read: boolean) => fetchAPI<{ id: string; read_at: string | null; unread_count: number }>(`/notifications/${encodeURIComponent(id)}/read`, {
      method: 'PUT', body: JSON.stringify({ read }),
    }),
  },
  storefront: {
    bootstrap: (regionId?: number) =>
      fetchAPI<StorefrontBootstrap>(`/storefront/bootstrap${locationSearch({ region_id: regionId })}`),
  },
  /** Справочник адресов: регион, затем пункт внутри него (бэкендер, 21.10) */
  addressDirectory: {
    options: (level: 'localities' | 'streets' | 'buildings', parentExternalId: string | null, q: string, signal?: AbortSignal) => {
      const query = new URLSearchParams({ q, limit: '50' });
      if (parentExternalId) query.set('parentExternalId', parentExternalId);
      return fetchAPI<{ data: Array<{ externalId: string; label: string; name: string }> }>(`/address-directory/${level}?${query}`, { signal });
    },
    regions: (signal?: AbortSignal) =>
      fetchAPI<{ data: DirectoryRegion[] }>('/localities/regions', { signal }),
    localities: (
      params: { parentExternalId?: string; q?: string; limit?: number },
      signal?: AbortSignal,
    ) => {
      const query = new URLSearchParams();
      if (params.parentExternalId) query.set('parentExternalId', params.parentExternalId);
      if (params.q) query.append('q', params.q);
      if (params.limit) query.append('limit', String(params.limit));
      return fetchAPI<{ data: CustomerLocality[] }>(`/address-directory/localities?${query}`, {
        signal,
      });
    },
  },
  localities: {
    search: (q: string, signal?: AbortSignal) =>
      fetchAPI<{ data: CustomerLocality[] }>(`/localities?q=${encodeURIComponent(q)}`, { signal }),
    detect: (latitude: number, longitude: number, signal?: AbortSignal) =>
      fetchAPI<{ data: CustomerLocality[] }>('/localities/detect', {
        method: 'POST',
        body: JSON.stringify({ latitude, longitude }),
        signal,
      }),
    get: (id: string, signal?: AbortSignal) =>
      fetchAPI<{ data: CustomerLocality; shippingLocation: ShippingLocation | null }>(
        `/localities/${encodeURIComponent(id)}`, signal ? { signal } : undefined,
      ),
  },
  shipping: {
    /**
     * Расчёт по складам: доставка и самовывоз одним ответом
     * (market-docs/frontend-fulfillment-contract.md). Карточке товара нужны сроки
     * (`ShippingQuote`), оформлению — стоимость и услуги (`WarehouseQuote`),
     * поэтому форма ответа задаётся на месте вызова.
     */
    quote: <T = WarehouseQuote>(data: unknown, privateOffer?: string | null) =>
      fetchAPI<T>('/shipping/quote', { method: 'POST', body: JSON.stringify(data) }, privateOffer),
    pickupOptions: (items: Array<{ product_id: number; quantity: number }>, directoryExternalId: string) =>
      fetchAPI<{ pickup: PickupOption[] }>('/shipping/pickup-options', {
        method: 'POST',
        body: JSON.stringify({ items, directory_external_id: directoryExternalId }),
      }),
    pickupPreparedOffer: (prepared_offer_id: number, directoryExternalId: string) =>
      fetchAPI<{ pickup: PickupOption[]; prepared_offer: PreparedOfferQuote }>('/shipping/pickup-options', {
        method: 'POST', body: JSON.stringify({ prepared_offer_id, directory_external_id: directoryExternalId }),
      }),
  },
  cart: {
    get: (params?: { region_id?: number }) => {
      const query = new URLSearchParams();
      if (params?.region_id) query.append('region_id', params.region_id.toString());
      return fetchAPI<Cart>(`/cart?${query.toString()}`);
    },
    add: (data: {
      product_id: number;
      quantity?: number;
      region_id?: number;
      color?: string;
      size?: string;
    }, privateOffer?: string | null) =>
      fetchAPI<{
        item: CartItem;
        message: string;
        requested_quantity: number;
        added_quantity: number;
        was_adjusted: boolean;
      }>('/cart', {
        method: 'POST',
        body: JSON.stringify(data),
      }, privateOffer),
    update: (
      itemId: number,
      data: { quantity: number; region_id?: number; color?: string; size?: string },
    ) =>
      fetchAPI<{
        item: CartItem;
        message: string;
        requested_quantity: number;
        updated_quantity: number;
        was_adjusted: boolean;
      }>(`/cart/${itemId}`, {
        method: 'PUT',
        body: JSON.stringify(data),
      }),
    remove: (itemId: number) =>
      fetchAPI<{ message: string }>(`/cart/${itemId}`, {
        method: 'DELETE',
      }),
    clear: () =>
      fetchAPI<{ message: string }>('/cart', {
        method: 'DELETE',
      }),
    count: () => fetchAPI<{ count: number }>('/cart/count'),
  },
  orders: {
    prepareOffer: (prepared_offer_id: number, region_id?: number) => fetchAPI<PreparedOfferQuote>('/orders/one-click', { method: 'POST', body: JSON.stringify({ prepared_offer_id, region_id }) }),
    prepare: (product_id: number, quantity: number, region_id?: number, privateOffer?: string | null) => fetchAPI<{ items: Array<{ product_id: number; quantity: number }>; subtotal: number; unit_price?: number; pricing_signature?: string; colors?: ProductColorRow[] }>('/orders/one-click', { method: 'POST', body: JSON.stringify({ product_id, quantity, region_id }) }, privateOffer),
    prepareBundle: (bundle_id: number, primary_sku_id: number, quantity: number, region_id?: number, privateOffer?: string | null) => fetchAPI<{
      items: Array<{ product_id: number; quantity: number }>;
      subtotal: number;
      colors?: ProductColorRow[];
      priced_components: BundlePricedComponent[];
      pricing_signature?: string;
    }>('/orders/one-click', { method: 'POST', body: JSON.stringify({ bundle_id, primary_sku_id, quantity, region_id }) }, privateOffer),
    list: () => fetchAPI<{ data: Order[] }>('/orders'),
    summary: () => fetchAPI<OrderSummary>('/orders/summary'),
    listCompact: (params: { page?: number; per_page?: number; group?: CustomerOrderGroup } = {}) => {
      const query = new URLSearchParams({ view: 'compact' });
      for (const [key, value] of Object.entries(params)) {
        if (value !== undefined) query.set(key, String(value));
      }
      return fetchAPI<{ data: CustomerOrderCard[]; meta: { current_page: number; last_page: number; per_page: number; total: number }; links: { first: string; last: string; prev: string | null; next: string | null } }>(`/orders?${query}`);
    },
    get: (id: number) => fetchAPI<{ order: Order }>(`/order-access/${id}`, { headers: guestOrderHeaders(id) }),
    refreshPaymentStatus: (id: number) =>
      fetchAPI<{ order: Order }>(`/order-access/${id}/payment-status`, {
        method: 'POST',
        headers: guestOrderHeaders(id),
      }),
    create: async (data: any, privateOffer?: string | null) => {
      const body = JSON.stringify(data);
      const response = await fetchAPI<{ order?: Order; guest_order_token?: string }>('/orders', {
        method: 'POST',
        headers: { 'Idempotency-Key': await checkoutIdempotencyKey(body) },
        body,
      }, privateOffer);
      if (response.order && response.guest_order_token) saveGuestOrderToken(response.order.id, response.guest_order_token);
      return response;
    },
    getPaymentConfig: (id: number) =>
      fetchAPI<{
        amount: number;
        order_number: string;
        success_url: string;
        fail_url: string;
        gateway_client_config:
          | { publicId: string; url: string; useSdk?: boolean }
          | { payformUrl: string; useEcomApi: true };
      }>(`/orders/${id}/payment-config`, { headers: guestOrderHeaders(id) }),
    cancel: (id: number, data?: { comment?: string }) =>
      fetchAPI<{ order: Order; message: string }>(`/order-access/${id}/cancel`, {
        method: 'POST',
        headers: guestOrderHeaders(id),
        body: data ? JSON.stringify({ reason: data.comment }) : undefined,
      }),
    requestCancellation: (id: number, reason: string) => fetchAPI<{ request: NonNullable<Order['cancellation_request']> }>(`/order-access/${id}/cancellation-request`, {
      method: 'POST', headers: guestOrderHeaders(id), body: JSON.stringify({ reason }),
    }),
    repeat: (id: number) =>
      fetchAPI<{
        message: string;
        added_items: Array<{
          product_id: number;
          product_name: string;
          quantity: number;
          was_adjusted: boolean;
        }>;
        skipped_items: Array<{
          product_id: number;
          product_name?: string;
          requested_quantity: number;
          reason: string;
        }>;
        errors: Array<{ product_id: number; product_name: string; error: string }>;
        added_count: number;
        skipped_count: number;
      }>(`/orders/${id}/repeat`, {
        method: 'POST',
      }),
  },
  paymentMethods: {
    list: (params?: { region_id?: number }) => {
      const query = new URLSearchParams();
      if (params?.region_id) query.append('region_id', params.region_id.toString());
      return fetchAPI<{ data: PaymentMethod[] }>(`/payment-methods?${query.toString()}`);
    },
  },
  accountEmail: {
    status: () => fetchAPI<AccountEmailStatus>('/auth/email'),
    verify: () => fetchAPI<{ status: string; message: string }>('/auth/email/verification', { method: 'POST' }),
    change: (email: string, current_password: string) => fetchAPI<{ status: string; message: string }>('/auth/email/change', {
      method: 'POST', body: JSON.stringify({ email, current_password }),
    }),
    cancel: () => fetchAPI<{ status: string; message: string }>('/auth/email/change', { method: 'DELETE' }),
    confirm: (token: string) => fetchAPI<{ status: string; message: string; requires_login: boolean }>('/auth/email/confirm', {
      method: 'POST', body: JSON.stringify({ token }),
    }),
  },
  addresses: {
    list: () => fetchAPI<{ data: Address[] }>('/addresses'),
    get: (id: number) => fetchAPI<{ address: Address }>(`/addresses/${id}`),
    create: (data: AddressData) =>
      fetchAPI<{ address: Address }>('/addresses', {
        method: 'POST',
        body: JSON.stringify(data),
      }),
    update: (id: number, data: AddressData) =>
      fetchAPI<{ address: Address }>(`/addresses/${id}`, {
        method: 'PUT',
        body: JSON.stringify(data),
      }),
    delete: (id: number) =>
      fetchAPI<{ message: string }>(`/addresses/${id}`, {
        method: 'DELETE',
      }),
    setDefault: (id: number) =>
      fetchAPI<{ message: string }>(`/addresses/${id}/set-default`, {
        method: 'POST',
      }),
  },
  bonuses: {
    balance: () => fetchAPI<{ balance: number }>('/bonuses/balance'),
    history: () => fetchAPI<{ data: BonusTransaction[] }>('/bonuses/history'),
  },
  chats: {
    list: () => fetchAPI<{ data: Chat[] }>('/chats'),
    get: (id: number) => fetchAPI<{ chat: Chat }>(`/chats/${id}`),
    sendMessage: (id: number, message: string) =>
      fetchAPI<{ message: ChatMessage }>(`/chats/${id}/messages`, {
        method: 'POST',
        body: JSON.stringify({ message }),
      }),
    createOrGet: (orderId: number) =>
      fetchAPI<{ chat: Chat }>(`/chats/orders/${orderId}/create`, {
        method: 'POST',
      }),
  },
  sliders: {
    list: () => fetchAPI<{ data: Slider[] }>('/sliders'),
    get: (slug: string) => fetchAPI<{ slider: Slider }>(`/sliders/${slug}`),
    /** Вся главная одним запросом: верхний блок по позициям и нижний баннер */
    home: () => fetchAPI<{ data: HomeSliders }>('/sliders/home'),
  },
  categories: {
    list: () => fetchAPI<{ data: Category[] }>('/categories'),
    get: (slug: string) => fetchAPI<{ category: Category }>(`/categories/${slug}`),
    tree: () => fetchAPI<{ tree: Category[] }>('/categories/tree'),
    menuTree: () => fetchAPI<{ tree: Category[] }>('/categories/tree?view=menu'),
  },
  // Комнаты — вторая таксономия; формат ответов совпадает с categories.
  rooms: {
    list: () => fetchAPI<{ data: Category[] }>('/rooms'),
    get: (slug: string) => fetchAPI<{ category: Category }>(`/rooms/${slug}`),
    tree: () => fetchAPI<{ tree: Category[] }>('/rooms/tree'),
    menuTree: () => fetchAPI<{ tree: Category[] }>('/rooms/tree?view=menu'),
  },
  products: {
    /** Справочник адресов ответил 503 — повтор без пункта (market-docs/15) */
    list: (params: ProductListParams = {}, signal?: AbortSignal, offer?: string | null) =>
      retryWithoutDirectory(
        (p) => fetchAPI<ProductListResponse>(`/products?${toProductListSearch(p)}`, { signal }, offer),
        (response) => ({ ...response, location_resolved: false, availability_confirmed: false }),
      )(params),
    /** Только фасеты: не загружает карточки и не зависит от страницы/сортировки */
    filters: (params: ProductListParams = {}, signal?: AbortSignal, offer?: string | null) =>
      retryWithoutDirectory(
        (p) => fetchAPI<ProductFiltersResponse>(`/products/filters?${toProductListSearch(p)}`, { signal }, offer),
      )(params),
    /** Только число карточек — те же фильтры, без товаров и meta.filters */
    count: (params: ProductListParams = {}, signal?: AbortSignal, offer?: string | null) =>
      fetchAPI<{ total: number }>(`/products/count?${toProductListSearch(params)}`, { signal }, offer),
    get: (slug: string, params?: ProductDetailReadParams, offer: string | null = null) =>
      fetchAPI<ProductPagePayload>(`/products/${slug}${toProductDetailSearch(params)}`, undefined, offer),
    featured: (params?: LocationParams) => productList('/products/featured', params),
    new: (params?: LocationParams) => productList('/products/new', params),
    sale: (params?: LocationParams) => productList('/products/sale', params),
    collection: (slug: string, params?: LocationParams) => {
      const suffix = locationSearch(params);
      return fetchAPI<{ data: Product[]; collection?: { slug: string; name: string } }>(
        `/products/collections/${slug}${suffix}`,
      );
    },
    related: (id: number, params?: LocationParams, offer: string | null = null) =>
      fetchAPI<{ data: Product[] }>(`/products/${id}/related${locationSearch(params)}`, undefined, offer),
    bundle: (id: number, params?: { region_id?: number }) => {
      const query = new URLSearchParams();
      if (params?.region_id) query.append('region_id', params.region_id.toString());
      const suffix = query.toString() ? `?${query.toString()}` : '';
      return fetchAPI<{ data: Product[] }>(`/products/${id}/bundle${suffix}`);
    },
    search: (
      query: string,
      params?: {
        per_page?: number;
        page?: number;
        sort_by?: string;
        sort_order?: 'asc' | 'desc';
        region_id?: number;
        directory_external_id?: string;
      },
      offer?: string | null,
    ) => {
      const searchParams = new URLSearchParams();
      searchParams.append('q', query);
      if (params?.per_page) searchParams.append('per_page', params.per_page.toString());
      if (params?.page) searchParams.append('page', params.page.toString());
      if (params?.sort_by) searchParams.append('sort_by', params.sort_by);
      if (params?.sort_order) searchParams.append('sort_order', params.sort_order);
      if (params?.region_id) searchParams.append('region_id', params.region_id.toString());
      if (params?.directory_external_id)
        searchParams.append('directory_external_id', params.directory_external_id);
      return fetchAPI<{
        data: Product[];
        meta: {
          current_page: number;
          last_page: number;
          per_page: number;
          total: number;
          corrected_query?: string;
          suggestions?: string[];
        };
        links?: any;
      }>(`/products/search?${searchParams.toString()}`, undefined, offer);
    },
  },
  articles: {
    list: (params?: {
      category_id?: number;
      category_slug?: string;
      published?: boolean;
      sort_by?: string;
      sort_order?: 'asc' | 'desc';
      per_page?: number;
    }) => {
      const query = new URLSearchParams();
      if (params?.category_id) query.append('category_id', params.category_id.toString());
      if (params?.category_slug) query.append('category_slug', params.category_slug);
      if (params?.published !== undefined) query.append('published', params.published.toString());
      if (params?.sort_by) query.append('sort_by', params.sort_by);
      if (params?.sort_order) query.append('sort_order', params.sort_order);
      if (params?.per_page) query.append('per_page', params.per_page.toString());
      return fetchAPI<{
        data: Article[];
        current_page: number;
        last_page: number;
        per_page: number;
        total: number;
      }>(`/articles?${query.toString()}`);
    },
    get: (slug: string) => fetchAPI<{ article: Article }>(`/articles/${slug}`),
  },
  contact: {
    get: () => fetchAPI<{ contact: ContactInfo }>('/contact'),
  },
  stores: {
    list: (params?: { city?: string }) => {
      const query = new URLSearchParams();
      if (params?.city && params.city !== 'Все города') query.append('city', params.city);
      return fetchAPI<{ data: Store[] }>(`/stores?${query.toString()}`);
    },
    get: (slug: string) => fetchAPI<{ store: Store }>(`/stores/${slug}`),
    cities: () => fetchAPI<{ cities: string[] }>('/stores/cities'),
  },
  wishlist: {
    list: () => fetchAPI<{ data: WishlistItem[] }>('/wishlist'),
    add: (productId: number) =>
      fetchAPI<{ message: string }>(`/wishlist/${productId}`, {
        method: 'POST',
      }),
    remove: (productId: number) =>
      fetchAPI<{ message: string }>(`/wishlist/${productId}`, {
        method: 'DELETE',
      }),
    toggle: (productId: number) =>
      fetchAPI<{ in_wishlist: boolean; message: string }>(`/wishlist/${productId}/toggle`, {
        method: 'POST',
      }),
    count: () => fetchAPI<{ count: number }>('/wishlist/count'),
  },
  compare: {
    list: () => fetchAPI<{ products: Product[]; count: number }>('/compare'),
    add: (productId: number) =>
      fetchAPI<{ message: string; count: number }>(`/compare/${productId}`, {
        method: 'POST',
      }),
    remove: (productId: number) =>
      fetchAPI<{ message: string; count: number }>(`/compare/${productId}`, {
        method: 'DELETE',
      }),
    clear: () =>
      fetchAPI<{ message: string }>('/compare', {
        method: 'DELETE',
      }),
    count: () => fetchAPI<{ count: number }>('/compare/count'),
  },
  // Счётчики шапки одним запросом (корзина + избранное + сравнение).
  counters: {
    all: () => fetchAPI<{ cart: number; wishlist: number; compare: number }>('/counters'),
  },
  ozonSelectedReviews: (productId: number, page: number, params: LocationParams, kind: 'text' | 'rating_only' = 'text') =>
    fetchAPI<OzonSelectedReviewPage>(
      `/products/${productId}/ozon-selected-reviews${locationSearch(params, new URLSearchParams({ page: String(page), kind }))}`,
    ),
  reviews: {
    list: (productId: number, params?: LocationParams) => fetchAPI<{ data: Review[]; review_summary?: StorefrontReviewSummary | null; published_count?: number }>(
      `/products/${productId}/reviews${params ? locationSearch(params, new URLSearchParams({ view: 'storefront' })) : ''}`,
    ),
    create: (
      productId: number,
      data: { name: string; email?: string; rating: number; comment: string },
    ) =>
      fetchAPI<{ message: string; review: Review }>(`/products/${productId}/reviews`, {
        method: 'POST',
        body: JSON.stringify(data),
      }),
  },
  documents: {
    get: () => fetchAPI<DocumentsPageResponse>('/documents'),
    revision: (id: number) => fetchAPI<{ document: LegalDocumentRevision }>(`/documents/${id}/revision`),
    conformity: (productId: number) => fetchAPI<{ documents: PublicDocumentFile[] }>(`/documents/products/${productId}/conformity`),

    fileUrl: (id: number, mode: 'view' | 'download') =>
      `${API_BASE_URL.replace(/\/$/, '')}/documents/${id}/${mode}`,
  },
  about: {
    get: () => fetchAPI<{ about: AboutPage }>('/about'),
  },
  stockSettings: {
    get: () =>
      fetchAPI<{
        stock_settings: {
          stock_low_max: number;
          stock_medium_max: number;
          stock_high_max: number;
          show_exact_above: number;
        };
      }>('/stock-settings'),
  },
  interiorIdeas: {
    list: () => fetchAPI<{ data: InteriorIdea[] }>('/interior-ideas'),
  },
  newsletter: {
    subscribe: (email: string) =>
      fetchAPI<{ message: string }>('/newsletter/subscribe', {
        method: 'POST',
        body: JSON.stringify({ email }),
      }),
  },
  auth: {
    login: (email: string, password: string) =>
      fetchAPI<{ user: User }>('/auth/login', {
        method: 'POST',
        body: JSON.stringify({ email, password }),
      }),
    startRegistration: (data: {
      email: string;
      password: string;
      password_confirmation: string;
      accept_privacy: boolean;
      accept_terms: boolean;
    }) =>
      fetchAPI<{ registration_id: string; expires_in: number; resend_after: number }>('/auth/register/start', {
        method: 'POST',
        body: JSON.stringify(data),
      }),
    resendRegistrationCode: (registration_id: string) =>
      fetchAPI<{ expires_in: number; resend_after: number }>('/auth/register/resend', {
        method: 'POST',
        body: JSON.stringify({ registration_id }),
      }),
    verifyRegistration: (registration_id: string, code: string) =>
      fetchAPI<{ verified: boolean; expires_in: number }>('/auth/register/verify', {
        method: 'POST',
        body: JSON.stringify({ registration_id, code }),
      }),
    register: (data: RegistrationData | VerifiedRegistrationData) =>
      fetchAPI<{ user: User; authenticated?: boolean }>('/auth/register', {
        method: 'POST',
        body: JSON.stringify(data),
      }),
    logout: () =>
      fetchAPI<{ message: string }>('/auth/logout', {
        method: 'POST',
      }),
    me: () => fetchAPI<{ user: User }>('/auth/me'),
    updateProfile: (data: ProfileUpdateData) =>
      fetchAPI<{ user: User }>('/auth/profile', {
        method: 'PUT',
        body: JSON.stringify(data),
      }),
    changePassword: (data: {
      current_password: string;
      password: string;
      password_confirmation: string;
    }) =>
      fetchAPI<{ message: string }>('/auth/password', {
        method: 'PUT',
        body: JSON.stringify(data),
      }),
    forgotPassword: (email: string) =>
      fetchAPI<{ message: string }>('/auth/password/forgot', {
        method: 'POST',
        body: JSON.stringify({ email }),
      }),
    resetPassword: (data: {
      email: string;
      token: string;
      password: string;
      password_confirmation: string;
    }) =>
      fetchAPI<{ message: string }>('/auth/password/reset', {
        method: 'POST',
        body: JSON.stringify(data),
      }),
    getNotificationSettings: () =>
      fetchAPI<{ settings: NotificationSettings }>('/auth/notification-settings'),
    updateNotificationSettings: (data: Partial<NotificationSettings>) =>
      fetchAPI<{ message: string; settings: NotificationSettings }>('/auth/notification-settings', {
        method: 'PUT',
        body: JSON.stringify(data),
      }),
  },
};

/** Единый формат SEO с бэкенда (товар, категория, страница и т.д.) */
export interface SeoMeta {
  title: string | null;
  description: string | null;
  image: string | null;
  /** Необязателен: страницы его не задают, applySeoMeta подставляет текущий адрес */
  canonical_url?: string | null;
  robots: string | null;
  open_graph_title: string | null;
  locale: string | null;
}

export interface Slider {
  id: number;
  title: string;
  description: string | null;
  link: string | null;
  button_text: string | null;
  badge_text: string | null;
  badge_link: string | null;
  badge_icon: string | null;
  image: string | null;
  image_thumb: string | null;
  image_hd: string | null;
  image_fullhd: string | null;
  slug: string;
  full_path: string | null;
  seo: SeoMeta | null;
  /** Поля ниже пришли с разделением главной на блоки — services/backend/docs/HOME_SLIDERS.md */
  placement?: 'top' | 'bottom';
  slot?: 'main' | 'right_top' | 'right_bottom' | null;
  badge_tone?: 'red' | 'yellow' | 'green' | null;
  image_mobile?: string | null;
  image_mobile_thumb?: string | null;
  image_mobile_hd?: string | null;
  image_mobile_fullhd?: string | null;
  priority?: number;
}

/** Ответ `/sliders/home`. Правые карточки — одиночные объекты, а не массивы, и могут отсутствовать */
export interface HomeSliders {
  top: {
    main: Slider[];
    right_top: Slider | null;
    right_bottom: Slider | null;
  };
  bottom: Slider[];
}

export interface Category {
  id: number;
  name: string;
  slug: string;
  description: string | null;
  /** Plain display text for HTML descriptions; null for legacy plain descriptions. */
  description_text?: string | null;
  image: string | null;
  image_thumb: string | null;
  image_hd: string | null;
  image_fullhd: string | null;
  icon: string | null;
  seo: SeoMeta | null;
  products_count: number;
  parent_id: number | null;
  children?: Category[];
  parent?: Category;
  full_path: string | null;
  full_path_array?: string[];
  /** Заголовок блока «Популярные» из админки; пусто — «Популярные товары» */
  popular_title?: string | null;
}

export interface WarehouseStockInfo {
  nearest_stock?: number | null;
  nearest_warehouse_name?: string | null;
  stocks?: Array<{ warehouse_id: number; warehouse_name: string; quantity: number }>;
}
export interface Product extends WarehouseStockInfo {
  palette?: ColorPaletteGroup[];
  is_visible_in_region?: boolean;
  id: number;
  name: string;
  slug: string;
  sku: string;
  price: number;
  private_offer_id?: number | null;
  old_price: number | null;
  discount_percent: number | null;
  image: string | null;
  thumbnail: string | null;
  /** Дополнительные упорядоченные миниатюры витрины; основное фото уже в thumbnail. */
  card_gallery?: string[];
  in_stock: boolean;
  stock: number;
  stock_label?: string | null;
  backorder?: boolean;
  /** false — остаток бэку неизвестен, число не показываем */
  stock_known?: boolean;
  /** Можно ли заказать по складам региона — решает бэк, флаг backorder сам по себе нет */
  available_to_order?: boolean;
  /** false — у комплекта не задан состав, цены нет */
  is_bundle_configured?: boolean | null;
  rating: number;
  reviews_count: number;
  /** Published selected external ratings of this exact SKU; null/absent = unknown. */
  selected_reviews_count?: number | null;
  review_summary?: StorefrontReviewSummary | null;
  is_variable?: boolean;
  is_variant?: boolean;
  is_sellable_bundle?: boolean;
  /** Простой комплект: `{id, sku, name, quantity}`; вариативный — состав выбранного предложения с ценами */
  sellable_bundle_components?: BundleComponent[];
  first_available_variant_id?: number | null;
  variation_attributes?: VariationAttributeOption[];
  colors?: ColorOption[];
  manufacturer?: string | null;
  specification_names?: Record<string, string> | null;
  specifications?: Record<string, any> | null;
  category: {
    id: number;
    name: string;
    slug: string;
  } | null;
  categories?: {
    id: number;
    name: string;
    slug: string;
  }[];
  //excerpt: string | null;
  delivery_days?: number | null;
  seo?: SeoMeta | null;
}

export interface VariationAttributeValue {
  id?: string | null;
  slug?: string | null;
  name?: string | null;
  code?: string | null;
  count?: number;
}

export interface VariationAttributeOption {
  attribute_slug: string;
  attribute_name?: string | null;
  type?: string | null;
  values?: VariationAttributeValue[];
}

export interface SelectedVariationItem {
  attribute_slug: string;
  attribute_name?: string | null;
  value_slug: string;
  value_name?: string | null;
}

export interface ProductVariant extends WarehouseStockInfo {
  id: number;
  /** Published external selection for this exact offer; null/absent = unknown. */
  selected_reviews_count?: number | null;
  review_summary?: StorefrontReviewSummary | null;
  name?: string | null;
  sku: string;
  external_id?: string | null;
  /** У предложения своя страница: каталог ведёт на неё (market-docs/catalog-individual-sku-api.md) */
  slug?: string | null;
  price: number;
  private_offer_id?: number | null;
  old_price?: number | null;
  stock: number;
  stock_label?: string | null;
  in_stock: boolean;
  /** false — остаток бэку неизвестен, число не показываем */
  stock_known?: boolean;
  available_to_order?: boolean;
  color?: { name: string; slug: string; code?: string | null } | null;
  colors?: ColorOption[];
  size?: { name: string; slug: string; value: string } | null;
  images: string[];
  variation_attributes?: SelectedVariationItem[];
  description?: string | null;
  excerpt?: string | null;
  specifications?: { name: string; value: string; slug: string }[] | Record<string, string> | null;
  backorder?: string | null;
  /** Предложение комплекта: false — состав не настроен, цена 0, продать нельзя */
  is_bundle_configured?: boolean;
  bundle_components?: BundleComponent[];
}

/** Реальный SKU в составе комплекта (market-docs/66) */
export interface BundleComponent {
  id?: number;
  product_id?: number;
  sku: string;
  name: string;
  quantity: number;
  unit_price?: number;
  total?: number;
}

export interface WarehouseStock {
  warehouse_id: number;
  warehouse_name: string;
  quantity: number;
  distance_km: number | null;
}

export interface ProductDocument {
  id: number;
  title: string;
  url: string;
  file_name: string;
  mime_type: string;
  extension: string;
  size: number;
}

export interface ProductDetail extends Product {
  external_id?: string | null;
  color_options?: { key: string; element: { name: string; slug: string } | null; options: { key: string; solution: ColorSolution; variant_ids: number[] }[] }[];
  palette?: { element: { name: string; slug: string } | null; solutions: ColorSolution[] }[];
  images: string[];
  /** false — остаток бэку неизвестен, число не показываем */
  stock_known?: boolean;
  /** destination — остаток для региона покупателя, global — по всем складам */
  stock_scope?: 'destination' | 'global';
  available_to_order?: boolean;
  nearest_stock?: number | null;
  nearest_warehouse_name?: string | null;
  nearest_distance_km?: number | null;
  stocks?: WarehouseStock[];
  documents?: ProductDocument[];
  image_hd?: string | null;
  colors?: ColorOption[];
  sizes?: SizeOption[];
  selected_color?: ColorOption | null;
  selected_size?: SizeOption | null;
  parent_id?: number | null;
  description: string | null;
  stock_label?: string | null;
  specifications: Record<string, any> | null;
  related_products?: Product[];
  backorder?: boolean;
  is_variable?: boolean;
  is_variant?: boolean;
  variation_attributes?: VariationAttributeOption[];
  variants?: ProductVariant[]; // ВАЖНО: Все вариации для сравнения на фронтенде
  selected_variation?: SelectedVariationItem[];
  delivery_days?: number | null;
}

export interface VariantInfo {
  available_sizes_for_color: Array<{ id: number; name: string; slug: string; value: string }>;
  available_colors_for_size: Array<{ id: number; name: string; slug: string; code: string | null }>;
}

export interface ProductPagePayload {
  product: ProductDetail;
  variant_info?: VariantInfo | null;
  bundle?: { data: Product[] };
  related?: { data: Product[] };
}

export interface ColorOption {
  element?: { id: number; name: string; slug: string } | null;
  solution?: ColorSolution;
  id?: number | null;
  name?: string | null;
  slug?: string | null;
  code?: string | null;
  /** Количество товаров с этим цветом в категории; 0 — опция недоступна (показать серой) */
  count?: number;
}

export interface ColorSolution {
  id: number;
  name: string;
  slug: string;
  icon_url: string | null;
  base_colors: { id: number; name: string; slug: string; hex: string | null }[];
}

export interface ProductColorRow {
  element: { id: number; name: string; slug: string } | null;
  solution: ColorSolution;
}
export interface ColorPaletteGroup {
  element: { name: string; slug: string } | null;
  solutions: ColorSolution[];
}

export interface SizeOption {
  id?: number | null;
  name?: string | null;
  slug?: string | null;
  value?: string | null;
  /** Количество товаров с этим размером в категории; 0 — опция недоступна (показать серой) */
  count?: number;
}

export interface VariantInfo {
  available_sizes_for_color: Array<{ id: number; name: string; slug: string; value: string }>;
  available_colors_for_size: Array<{ id: number; name: string; slug: string; code: string | null }>;
}

export interface CatalogColorFacet {
  id?: number | null;
  slug?: string | null;
  name?: string | null;
  hex?: string | null;
  count?: number;
}

export interface FiltersMeta {
  price: { min: number; max: number };
  colors: CatalogColorFacet[];
  color_elements?: {
    id: number;
    name: string;
    slug: string;
    filter_name: string;
    values: CatalogColorFacet[];
  }[];
  sizes: SizeOption[];
  attributes: {
    id: number;
    name: string;
    slug: string;
    /** true — фильтр строкой поиска, values пуст */
    filter_by_search?: boolean;
    values: {
      id: number;
      name: string;
      slug: string;
      code?: string | null;
      /** Количество товаров с этим значением в категории; 0 — опция недоступна (показать серой) */
      count?: number;
    }[];
  }[];
  manufacturers?: { id: number; name: string; slug: string; count?: number }[];
  /** Миллиметры; нет данных — null (market-docs/44, ответ 3 от 14.10); читается в toolbar/availability */
  dimensions?: Partial<
    Record<DimensionKey, { min: number | null; max: number | null; unit?: 'mm' }>
  >;
  /** Есть ли товары по акции без учёта самого «По акции»; has_on_sale — старое имя */
  has_sale?: boolean;
}

export interface ProductListResponse {
  data: Product[];
  location_resolved?: boolean;
  availability_confirmed?: boolean;
  meta?: {
    current_page?: number;
    last_page?: number;
    per_page?: number;
    total?: number;
    filters?: FiltersMeta;
  };
}

export interface ProductFiltersResponse {
  filters: FiltersMeta;
}

export interface ProductListParams {
  /** false — cards only; filter facets are loaded through GET /products/filters */
  include_filters?: boolean;
  category_id?: number;
  category_slug?: string;
  room_slug?: string;
  price_min?: number;
  price_max?: number;
  search?: string;
  sort_by?: string;
  sort_order?: 'asc' | 'desc';
  per_page?: number;
  page?: number;
  colors?: string[];
  element_colors?: Record<string, string[]>;
  sizes?: string[];
  attributes?: Record<string, string[]>;
  /** slug атрибута → строка поиска */
  attribute_search?: Record<string, string>;
  region_id?: number;
  /** Пункт справочника адресов — покрытие складов и «по расстоянию» */
  directory_external_id?: string;
  manufacturer_slug?: string;
  /** Ниже — ждут бэкенд (market-docs/44, вопросы 1–3, 6) */
  manufacturers?: string[];
  category_slugs?: string[];
  on_sale?: boolean;
  width_min?: number;
  width_max?: number;
  depth_min?: number;
  depth_max?: number;
  height_min?: number;
  height_max?: number;
}

export interface Article {
  id: number;
  title: string;
  slug: string;
  excerpt: string | null;
  content: string | null;
  image: string | null;
  published_at: string | null;
  category: {
    id: number;
    name: string;
    slug: string;
  } | null;
  author: {
    id: number;
    name: string;
  } | null;
  full_path?: string | null;
  seo?: SeoMeta | null;
}

/** `GET /contact` — настройки «Контакты» из админки; поля, которые не заполнены, — пустые массивы и null */
export interface PublicOrganization {
  full_name: string | null;
  short_name: string | null;
  inn: string | null;
  kpp: string | null;
  ogrn: string | null;
  okpo: string | null;
  legal_address: string | null;
  factual_address: string | null;
  postal_address: string | null;
  director: string | null;
}

export interface ContactInfo {
  organization?: PublicOrganization;
  primary_phone?: string | null;
  primary_phone_e164?: string | null;
  primary_email?: string | null;
  phones_configured?: boolean;
  emails_configured?: boolean;
  working_hours_configured?: boolean;
  home_meta_title?: string | null;
  company_name: string | null;
  address: string | null;
  phones: { phone?: string | null; label?: string | null; purpose?: string | null; is_primary?: boolean }[];
  emails: { email?: string | null; label?: string | null; purpose?: string | null; is_primary?: boolean }[];
  social_networks: { name?: string | null; url?: string | null }[];
  map_embed: string | null;
  working_hours: { day?: string | null; hours?: string | null }[];
}

export interface Store {
  email?: string | null;
  opening_hours?: { day: number; is_closed: boolean; intervals: { opens: string; closes: string }[] }[] | null;
  timezone?: string | null;
  has_own_stock?: boolean;
  pickup_enabled?: boolean;
  id: number;
  name: string;
  slug: string;
  address: string;
  city: string;
  phone: string;
  hours: string | null;
  coordinates: string | null;
  latitude: number | null;
  longitude: number | null;
  coordinates_array: {
    lat: number;
    lng: number;
  } | null;
  yandex_map: string | null;
  description: string | null;
  image: string | null;
  image_thumb: string | null;
  image_hd: string | null;
  image_fullhd: string | null;
  full_path: string | null;
  seo: SeoMeta | null;
}

export interface CartItem {
  colors?: ProductColorRow[];
  old_price?: number | null;
  old_total?: number | null;
  discount_amount?: number;
  discount_percent?: number | null;
  stock?: number | null;
  stock_known?: boolean | null;
  in_stock?: boolean | null;
  available_to_order?: boolean | null;
  is_sellable_bundle?: boolean;
  is_bundle_configured?: boolean | null;
  bundle_components?: Array<{ product_id: number; name: string; quantity: number; sku?: string; unit_price?: number; total?: number }>;
  price_source?: 'private_link' | 'catalog';
  private_offer_id?: number | null;
  id: number;
  product_id: number;
  name: string;
  slug: string | null; // Slug товара для ссылки
  price: number;
  quantity: number;
  total: number;
  image: string | null;
  sku: string | null;
  is_variant?: boolean;
  variation_attributes?: SelectedVariationItem[];
  color?: {
    name: string;
    slug: string;
    code?: string | null;
  } | null;
  size?: {
    name: string;
    slug: string;
    value?: string | null;
  } | null;
}

export interface Cart {
  pricing_signature?: string | null;
  cart_composition_signature?: string | null;
  old_subtotal?: number;
  discount_total?: number;
  items: CartItem[];
  subtotal: number;
  item_count: number;
  is_empty: boolean;
}

export interface WishlistItem {
  id: number;
  product_id: number;
  product: Product;
  created_at: string;
}

export interface OzonSelectedReviewPage {
  data: OzonSelectedReview[];
  total: number;
  text_count: number;
  rating_only_count: number;
  last_page: number;
}

export interface OzonSelectedReview {
  id: number;
  source_published_at: string;
  rating: 5;
  comment: string;
}

export interface StorefrontReviewSummary {
  rating: number | null;
  count: number | null;
  published_count?: number | null;
  source_count: number | null;
  period_start: string | null;
  period_end: string | null;
}

export interface Review {
  id: number;
  name?: string;
  email?: string | null;
  rating: number;
  comment: string;
  created_at: string;
  is_approved?: boolean;
}

export interface TeamMember {
  id: number;
  name: string;
  position: string;
  image?: string | null;
  image_thumb?: string | null;
  image_hd?: string | null;
  image_fullhd?: string | null;
  priority?: number;
}

export interface Advantage {
  id: number;
  title: string;
  description?: string | null;
  icon?: string | null;
  color?: string | null;
  priority?: number;
}

export interface PublicDocumentFile {
  id: number;
  name: string;
  format: string;
  size_bytes: number;
  can_preview: boolean;
  has_file?: boolean;
  has_body?: boolean;
  revision?: number | null;
  published_at?: string | null;
  archived_at?: string | null;
  legacy?: boolean;
  kind?: string;
  registration_number?: string | null;
  registry_url?: string | null;
  valid_from?: string | null;
  valid_until?: string | null;
}

export interface LegalDocumentRevision extends PublicDocumentFile {
  body: string;
  content_sha256: string;
}

export interface DocumentsPageResponse {
  page: {
    hero_title: string;
    hero_description: string | null;
    info_title: string | null;
    info_text: string | null;
    help_title: string | null;
    help_text: string | null;
    help_link_label: string | null;
    email: string | null;
    phone: string | null;
    seo: SeoMeta;
  };
  categories: Array<{
    id: number;
    title: string;
    icon: string;
    color: string;
    files: PublicDocumentFile[];
    archived_files?: PublicDocumentFile[];
  }>;
}

export interface AboutPage {
  id: number;
  hero_title?: string | null;
  hero_description?: string | null;
  hero_image?: string | null;
  hero_image_thumb?: string | null;
  hero_image_hd?: string | null;
  hero_image_fullhd?: string | null;
  story_title?: string | null;
  story_content?: string | null;
  story_images?: Array<{
    url: string;
    thumb?: string;
    hd?: string;
    fullhd?: string;
  }>;
  statistics?: {
    years?: number;
    stores?: number;
    clients?: number;
    products?: number;
  } | null;
  team_members?: TeamMember[];
  advantages?: Advantage[];
  full_path?: string | null;
  seo?: SeoMeta | null;
}

export interface InteriorIdeaHotspot {
  id: number;
  x: number;
  y: number;
  product: {
    id: number;
    name: string;
    price: number;
    image: string | null;
    image_thumb: string | null;
    slug: string;
    full_path: string | null;
    is_variable?: boolean;
    is_variant?: boolean;
    in_stock?: boolean;
    first_available_variant_id?: number | null;
    thumbnail?: string | null;
    sku?: string;
  } | null;
}

export interface InteriorIdea {
  id: number;
  title?: string | null;
  image?: string | null;
  image_thumb?: string | null;
  image_main?: string | null;
  hotspots?: InteriorIdeaHotspot[];
}

export interface AccountEmailStatus {
  email: string;
  is_verified: boolean;
  email_verified_at: string | null;
  pending_email: string | null;
  pending_expires_at: string | null;
}

export interface User {
  id: number;
  email_verified_at?: string | null;
  is_email_verified?: boolean;
  name: string;
  first_name?: string | null;
  last_name?: string | null;
  patronymic?: string | null;
  email: string;
  phone?: string | null;
}

export type RegistrationData = {
  email: string;
  password: string;
  password_confirmation: string;
  phone?: string;
} & (
  | { name: string; first_name?: never; last_name?: never; patronymic?: never }
  | { name?: never; first_name: string; last_name: string; patronymic?: string | null }
);

export interface VerifiedRegistrationData {
  registration_id: string;
  first_name: string;
  last_name: string;
  patronymic?: string | null;
  phone: string;
  email_promotions?: boolean;
}

export interface ProfileUpdateData {
  name?: string;
  first_name?: string | null;
  last_name?: string | null;
  patronymic?: string | null;
  phone?: string;
}

export interface PushDeviceStatus { enabled: boolean; subscribed: boolean; account_enabled: boolean; scope: string; public_key: string | null }

export interface NotificationSettings {
  email_order_notifications: boolean;
  email_promotions: boolean;
  sms_order_notifications: boolean;
  push_notifications: boolean;
  new_product_notifications: boolean;
}

export type CustomerOrderGroup = 'active' | 'completed' | 'cancelled';
export interface CustomerOrderPresentation {
  version: number;
  group: CustomerOrderGroup;
  status: { code: string; label: string };
  payment: {
    status: string; label: string; paid_at: string | null;
    amount_paid: number; amount_refunded: number; refund_status: string; refund_label: string | null;
  };
  progress: Array<{ code: string; label: string; state: 'completed' | 'current' | 'pending' | 'skipped' | 'cancelled'; occurred_at: string | null }>;
  message: string | null;
}
export interface OrderCardItem {
  id: number;
  product_id: number;
  name: string;
  quantity: number;
  price: number;
  total: number;
  product?: { id: number; name: string; image: string | null; thumbnail: string | null } | null;
}
export interface CustomerOrderCard {
  items: OrderCardItem[];
  items_preview: OrderCardItem[];
  id: number; number: string; status: string; status_label: string; total: number;
  delivery_type: string; created_at: string; items_count: number;
  presentation: CustomerOrderPresentation;
}
export interface OrderSummary {
  total: number; active: number; completed: number; cancelled: number;
  last_order: CustomerOrderCard | null;
}

export interface Order {
  presentation?: CustomerOrderPresentation;
  manager_contact?: {
    primary_action: { type: 'phone' | 'email'; label: string; url: string } | null;
  } | null;
  paid_at?: string | null;
  fulfillment?: { warehouse_id?: number; store_id?: number | null; name?: string; warehouse_name?: string; address?: string | null; address_directory?: { label?: string | null } | null } | null;
  id: number;
  number: string;
  status: string;
  status_label: string;
  subtotal: number;
  bundle_snapshot?: {
    bundle_id: number;
    primary_sku_id: number;
    bundle_quantity: number;
    components: Array<{ product_id: number; quantity: number; quantity_per_bundle: number; role: string; unit_price: number }>;
  } | null;
  total: number;
  delivery_cost: number;
  assembly_cost: number;
  payment_method: string;
  payment_method_label?: string | null;
  delivery_type: string;
  delivery_date?: string | null;
  delivery_time?: string | null;
  comment?: string | null;
  contact_name: string;
  contact_phone: string;
  contact_email: string;
  address?: Address | null;
  shipping_location?: ShippingLocation | null;
  shipping_method?: ShippingMethod | null;
  delivery_handling_type?: DeliveryHandlingType | null;
  delivery_floor?: number | null;
  requires_assembly: boolean;
  additional_services?: AdditionalService[];
  items?: OrderItem[];
  status_history?: OrderStatusHistory[];
  created_at: string;
  can_be_cancelled: boolean;
  can_pay?: boolean;
  cooling_until?: string | null;
  server_time?: string;
  payment_status?: 'paid' | 'unpaid';
  can_request_cancellation?: boolean;
  cancellation_request?: { status: string; reason: string } | null;
  refund_task?: { status: string; amount: number } | null;
  payment_deadline_at?: string | null;
  payment_seconds_left?: number | null;
  cancelled_due_to_unpaid_timeout?: boolean;
}

export interface PickupOption { warehouse_id: number; store_id: number | null; name: string; address: string | null; ready?: ReadyRange | null; hours?: string | null; pickup_signature?: string; requires_source_confirmation?: boolean }
export interface WarehouseOption {
  delivery_days_min?: number | null;
  delivery_days_max?: number | null;
  has_preorders?: boolean;
  delivery_estimate_unavailable?: boolean;
  delivery_schedule?: {
    status: 'estimate_only' | 'requires_confirmation';
    date_selection_enabled: false;
    time_selection_enabled: false;
    confirmation_required: true;
    notice: string;
  };
  delivery?: ReadyRange | null;
  warehouse_id: number; warehouse_name: string; delivery_cost: number; assembly_cost: number;
  total_fulfillment_cost: number; service_options: {
    assembly: { available: boolean; required: boolean; price: number | null };
    handling_weight_unavailable?: boolean;
    handling: Array<{ id: number; name: string; requires_floor: boolean; max_floor?: number }>;
    additional: Array<{ id: number; name: string; price: number }>;
  };
}
export interface BundlePricedComponent { colors?: ProductColorRow[]; product_id: number; name: string; sku: string; quantity: number; unit_price: number; total: number; price_allocations?: Array<{ quantity: number; unit_price: number }> }
export interface PreparedOfferItem { id: number; product_id: number; sku: string; name: string; image?: string | null; quantity: number; unit_price: number; total: number; colors?: ProductColorRow[]; variation_attributes?: SelectedVariationItem[]; bundle_components: Array<{ name: string; product_id: number; quantity_per_bundle: number }> }
export interface PreparedOfferQuote { mode: 'prepared_offer_checkout'; offer_id: number; items: Array<{ product_id: number; quantity: number }>; offer_items: PreparedOfferItem[]; subtotal: number; pricing_signature: string }
export interface WarehouseQuote { prepared_offer?: PreparedOfferQuote; available: boolean; subtotal: number; selected: WarehouseOption | null; options: WarehouseOption[]; reason_code?: 'address_point_unknown' | null; priced_components?: BundlePricedComponent[]; pricing_signature?: string; cart_composition_signature?: string; priced_cart_items?: Array<{ id: number; product_id?: number; private_offer_id?: number | null; quantity: number; price: number; total: number }> }

export interface OrderItem {
  id: number;
  /** Historical name supplied by the order snapshot, including legacy orders. */
  display?: {
    name: string | null;
    colors?: ProductColorRow[];
    materials?: Array<{ name: string; value: string; slug: string }>;
    configuration?: Array<{ name: string; value: string; slug: string }>;
  };
  name?: string | null;
  product_id: number;
  product?: Product | null;
  quantity: number;
  price: number;
  total: number;
}

export interface ShippingLocation {
  id: number;
  name: string;
  slug?: string;
  type: string;
  parent_id?: number | null;
  code?: string;
  location_type?: string;
  postal_code?: string | null;
  pickup_enabled?: boolean | null;
  effective_pickup_enabled?: boolean;
  /** Текст для блока самовывоза на checkout */
  pickup_notice?: string | null;
}

export interface ShippingLocationTree extends ShippingLocation {
  children?: ShippingLocationTree[];
}

export interface ShippingMethod {
  id: number;
  name: string;
  base_price?: number;
  price?: number;
  free_delivery_threshold?: number | null;
  delivery_days_min?: number | null;
  delivery_days_max?: number | null;
  /** sort_order с бэкенда: меньше — выше в списке */
  priority?: number;
  /** carrier | location_fallback */
  source?: string;
  carrier?: {
    id: number;
    name: string;
    code?: string;
  } | null;
}

export interface DeliveryHandlingType {
  id: number;
  name: string;
  slug: string;
  code: string;
  description?: string;
  requires_floor: boolean;
  max_floor?: number;
  requires_elevator: boolean;
  base_price?: number;
  example_prices?: Record<number, number>;
}

export interface AdditionalService {
  id: number;
  name: string;
  code: string;
  description?: string;
  icon?: string;
  price_type: 'fixed' | 'from' | 'custom';
  price?: number;
  base_price?: number;
}

export interface OrderStatusHistory {
  id: number;
  status: string;
  status_label: string;
  comment?: string | null;
  user?: User | null;
  created_at: string;
}

export interface PaymentMethod {
  id: number;
  code: string;
  name: string;
  description?: string | null;
  icon?: string | null;
  is_active: boolean;
  is_coming_soon?: boolean;
  selectable?: boolean;
  availability?: 'available' | 'coming_soon';
  availability_label?: string | null;
  sort_order: number;
}

export interface Address {
  postal_code?: string | null;
  address_snapshot?: { label?: string | null } | null;
  floor?: string | null;
  room?: string | null;
  intercom?: string | null;
  comment?: string | null;
  directory_external_id?: string | null;
  id: number;
  title?: string | null;
  city?: string | null;
  street?: string | null;
  house?: string | null;
  apartment?: string | null;
  entrance?: string | null;
  is_default: boolean;
  full_address?: string | null;
  shipping_location_id?: number | null;
  shipping_location?: {
    id: number;
    name: string;
  } | null;
  created_at?: string;
  updated_at?: string;
}

export interface AddressData {
  floor?: string;
  intercom?: string;
  directory_external_id?: string;
  title?: string;
  address?: string;
  city?: string;
  street?: string;
  house?: string;
  apartment?: string;
  entrance?: string;
  is_default?: boolean;
  shipping_location_id?: number;
}

export interface BonusTransaction {
  id: number;
  type: string;
  amount: number;
  description: string;
  created_at: string;
}

export interface Chat {
  id: number;
  order_id?: number | null;
  order_number?: string | null;
  product_name?: string | null;
  last_message?: string | null;
  last_message_at?: string | null;
  unread_count?: number;
  created_at: string;
}

export interface ChatMessage {
  id: number;
  message: string;
  created_at: string;
}
