/** Ошибки и политика повторов для HTTP API. */
export type ApiRequestError = Error & {
  status: number;
  data?: unknown;
  retryAfter?: number;
  retryAfterMs?: number;
  code?: string;
  isRateLimitCooldown?: boolean;
};

type HeaderReader = {
  get(name: string): string | null;
};

const DEFAULT_RETRY_AFTER_MS = 60_000;
const MIN_RETRY_AFTER_MS = 1_000;
const rateLimitCooldowns = new Map<string, number>();

export function isJsonContentType(contentType: string | null | undefined): boolean {
  if (!contentType) return false;
  const mediaType = contentType.split(';', 1)[0].trim().toLowerCase();
  return mediaType === 'application/json' || mediaType.endsWith('+json');
}

/** Retry-After допускает секунды или HTTP-date; retry_after в JSON — секунды. */
export function parseRetryAfter(
  headerValue: string | null | undefined,
  bodyRetryAfter?: unknown,
  now = Date.now(),
): number {
  for (const candidate of [headerValue, bodyRetryAfter]) {
    if (candidate === null || candidate === undefined) continue;
    const value = String(candidate).trim();
    if (!value) continue;

    const seconds = Number(value);
    if (Number.isFinite(seconds)) {
      return Math.max(MIN_RETRY_AFTER_MS, Math.ceil(Math.max(0, seconds) * 1000));
    }

    const timestamp = Date.parse(value);
    if (Number.isFinite(timestamp)) {
      return Math.max(MIN_RETRY_AFTER_MS, timestamp - now);
    }
  }

  return DEFAULT_RETRY_AFTER_MS;
}

export function retryAfterMsFromResponse(
  headers: HeaderReader,
  data?: unknown,
  now = Date.now(),
): number {
  const retryAfter = (data as { retry_after?: unknown } | null)?.retry_after;
  return parseRetryAfter(headers.get('Retry-After'), retryAfter, now);
}

export function createApiHttpError(
  status: number,
  statusText: string,
  data: unknown,
  retryAfterMs?: number,
  code?: string,
): ApiRequestError {
  const payload = data && typeof data === 'object' ? (data as Record<string, unknown>) : null;
  const apiMessage =
    typeof payload?.message === 'string'
      ? payload.message
      : typeof payload?.error === 'string'
        ? payload.error
        : '';
  const safeMessage = apiMessage || statusText || 'Request failed';
  const error = new Error('API Error: ' + status + ' ' + safeMessage) as ApiRequestError;
  error.status = status;
  error.data = data ?? null;
  if (status === 429) {
    const waitMs = Math.max(MIN_RETRY_AFTER_MS, retryAfterMs ?? DEFAULT_RETRY_AFTER_MS);
    error.retryAfterMs = waitMs;
    error.retryAfter = Math.ceil(waitMs / 1000);
  }
  if (code) error.code = code;
  return error;
}

/** HTML/текстовая заглушка вместо JSON — ошибка шлюза, без копирования тела ответа. */
export function createInvalidApiResponseError(): ApiRequestError {
  const error = new Error('API returned a non-JSON response') as ApiRequestError;
  error.status = 502;
  error.code = 'invalid_api_response';
  error.data = null;
  return error;
}

function rateLimitScope(endpoint: string, method: string): string {
  let path = endpoint.split('?', 1)[0];
  try {
    path = new URL(endpoint, 'https://api.local').pathname;
  } catch {
    // Оставляем относительный путь.
  }
  path = (path.replace(/\/+$/, '') || '/').replace(/^\/api\/v\d+(?=\/)/, '');
  const verb = method.toUpperCase();

  if (
    verb === 'GET' &&
    (
      path === '/address-directory/status' ||
      path.startsWith('/address-directory/hierarchy/') ||
      /^\/address-directory\/(?:regions|localities|streets|buildings)$/.test(path) ||
      path === '/localities/regions' ||
      path === '/localities' ||
      /^\/localities\/[^/]+$/.test(path) ||
      path === '/stores/current'
    )
  ) {
    return 'address-read';
  }

  if (
    verb === 'POST' &&
    (path === '/address-directory/detect' || path === '/localities/detect')
  ) {
    return 'address-geo';
  }

  if (verb === 'GET' && path === '/auth/settings') return 'auth-settings';
  if (
    verb === 'POST' &&
    ['/auth/login', '/auth/password/forgot', '/auth/password/reset'].includes(path)
  ) {
    return 'auth-strict';
  }
  if (
    verb === 'POST' &&
    (path === '/auth/register' || path.startsWith('/auth/register/'))
  ) {
    return 'auth';
  }
  if (verb === 'POST' && path === '/auth/email/confirm') return 'auth-email-confirm';

  if (
    path.startsWith('/order-access/') ||
    (verb === 'POST' && (path === '/orders' || path === '/orders/one-click'))
  ) {
    return 'orders';
  }

  if (
    verb === 'POST' &&
    (
      /^\/products\/\d+\/reviews$/.test(path) ||
      path === '/newsletter/subscribe' ||
      path === '/newsletter/unsubscribe'
    )
  ) {
    return 'writes';
  }

  // Для остальных throttle-маршрутов блокируем хотя бы повтор того же endpoint.
  return verb + ':' + path;
}

export function rememberRateLimitCooldown(
  endpoint: string,
  method: string,
  retryAfterMs: number,
  now = Date.now(),
): void {
  const scope = rateLimitScope(endpoint, method);
  const expiresAt = now + Math.max(MIN_RETRY_AFTER_MS, retryAfterMs);
  rateLimitCooldowns.set(scope, Math.max(rateLimitCooldowns.get(scope) ?? 0, expiresAt));
}

export function getRateLimitCooldownMs(
  endpoint: string,
  method: string,
  now = Date.now(),
): number {
  const scope = rateLimitScope(endpoint, method);
  const expiresAt = rateLimitCooldowns.get(scope);
  if (!expiresAt) return 0;
  const remaining = expiresAt - now;
  if (remaining <= 0) {
    rateLimitCooldowns.delete(scope);
    return 0;
  }
  return remaining;
}

export function createRateLimitCooldownError(retryAfterMs: number): ApiRequestError {
  const error = createApiHttpError(
    429,
    'Too Many Requests',
    { message: 'Слишком много запросов. Повторите после указанного времени ожидания.' },
    retryAfterMs,
    'rate_limit_cooldown',
  );
  error.isRateLimitCooldown = true;
  return error;
}

/** Используется тестами, чтобы изолировать сценарии лимитов. */
export function clearRateLimitCooldowns(): void {
  rateLimitCooldowns.clear();
}

/** Текст ошибки для покупателя; при 429 добавляем конкретный срок ожидания. */
export function apiErrorMessage(err: unknown, fallback: string): string {
  const details = err as {
    status?: unknown;
    retryAfter?: unknown;
    data?: { message?: unknown };
  } | null | undefined;
  const fromApi = details?.data?.message;
  const message = typeof fromApi === 'string' && fromApi ? fromApi : fallback;
  const retryAfter = Number(details?.retryAfter);

  if (Number(details?.status) === 429 && Number.isFinite(retryAfter) && retryAfter > 0) {
    const seconds = Math.max(1, Math.ceil(retryAfter));
    const minutes = Math.floor(seconds / 60);
    const remainder = seconds % 60;
    const wait = minutes > 0
      ? (remainder > 0 ? minutes + ' мин. ' + remainder + ' сек.' : minutes + ' мин.')
      : seconds + ' сек.';

    return message.replace(/[.!?]+$/, '') + '. Время ожидания: ' + wait + '.';
  }

  return message;
}
