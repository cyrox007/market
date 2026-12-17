/**
 * Общая нормализация ошибок Laravel API для browser, SSR и прямых SWR-запросов.
 */
export interface ApiErrorOptions {
  data?: unknown;
  retryAfter?: number;
  code?: string;
}

export class ApiError extends Error {
  readonly status: number;
  readonly data?: unknown;
  readonly retryAfter?: number;
  readonly code?: string;

  constructor(message: string, status: number, options: ApiErrorOptions = {}) {
    super(message);
    this.name = 'ApiError';
    this.status = status;
    this.data = options.data;
    this.retryAfter = options.retryAfter;
    this.code = options.code;
    Object.setPrototypeOf(this, new.target.prototype);
  }
}

function retryAfterSeconds(value: unknown, now: number): number | null {
  if (typeof value === 'number' && Number.isFinite(value)) {
    return Math.max(0, Math.ceil(value));
  }
  if (typeof value !== 'string' || !value.trim()) return null;
  const normalized = value.trim();
  if (/^\d+(?:\.\d+)?$/.test(normalized)) {
    return Math.max(0, Math.ceil(Number(normalized)));
  }
  const timestamp = Date.parse(normalized);
  if (!Number.isFinite(timestamp)) return null;
  return Math.max(0, Math.ceil((timestamp - now) / 1000));
}

/** Retry-After поддерживает delta-seconds и HTTP-date; затем retry_after из JSON. */
export function parseRetryAfter(
  headerValue: string | null,
  bodyValue?: unknown,
  now = Date.now(),
  fallbackSeconds = 60,
): number {
  return retryAfterSeconds(headerValue, now) ??
    retryAfterSeconds(bodyValue, now) ??
    fallbackSeconds;
}

const cooldowns = new Map<string, number>();

/** Группирует только маршруты, для которых лимит может быть общим. */
export function rateLimitGroupForUrl(value: string): string {
  let pathname: string;
  try {
    pathname = new URL(value, 'http://api.local').pathname;
  } catch {
    pathname = value.split('?')[0] || '/';
  }
  pathname = pathname.replace(/^\/api\/v\d+(?=\/|$)/, '') || '/';

  if (/^\/(?:address-directory|localities)\/detect(?:\/|$)/.test(pathname)) return 'geolocation';
  if (/^\/(?:address-directory|localities)(?:\/|$)/.test(pathname)) return 'address-directory';
  if (/^\/auth\/(?:login|password(?:\/|$)|forgot-password|reset-password)(?:\/|$)/.test(pathname)) {
    return 'auth-credentials';
  }
  if (/^\/auth\/(?:register|email\/verification|email\/confirm)(?:\/|$)/.test(pathname)) {
    return 'auth-registration';
  }
  if (/^\/orders(?:\/|$)/.test(pathname)) return 'orders';
  if (/^\/(?:personal-offers|offers)(?:\/|$)/.test(pathname)) return 'personal-offers';
  if (
    /^\/reviews(?:\/|$)/.test(pathname) ||
    /^\/subscriptions(?:\/|$)/.test(pathname) ||
    /^\/products\/\d+\/reviews(?:\/|$)/.test(pathname)
  ) return 'reviews-subscriptions';

  // Неизвестные ограничения изолируются по нормализованному маршруту.
  return pathname.replace(/\/\d+(?=\/|$)/g, '/:id').replace(/\/$/, '') || '/';
}

export function registerApiCooldown(
  url: string,
  retryAfter: number,
  now = Date.now(),
  enabled = typeof window !== 'undefined',
): void {
  if (!enabled) return;
  const seconds = Math.max(0, Math.ceil(retryAfter));
  if (seconds > 0) cooldowns.set(rateLimitGroupForUrl(url), now + seconds * 1000);
}

export function assertApiCooldown(
  url: string,
  now = Date.now(),
  enabled = typeof window !== 'undefined',
): void {
  if (!enabled) return;
  const group = rateLimitGroupForUrl(url);
  const expiresAt = cooldowns.get(group);
  if (expiresAt === undefined) return;

  const remaining = Math.max(0, Math.ceil((expiresAt - now) / 1000));
  if (remaining === 0) {
    cooldowns.delete(group);
    return;
  }

  throw new ApiError(
    'API Error: 429 Too Many Requests. Повторите запрос через ' + remaining + ' с.',
    429,
    { retryAfter: remaining, code: 'RATE_LIMIT_COOLDOWN' },
  );
}

/** Сброс внутреннего состояния нужен тестам; в приложении вызывать не требуется. */
export function resetApiCooldowns(): void {
  cooldowns.clear();
}

function isHtmlResponse(body: string, contentType: string | null): boolean {
  return Boolean(
    contentType?.toLowerCase().includes('text/html') ||
    /^\s*(?:<!doctype\s+html|<html[\s>])/i.test(body),
  );
}

/** Читает тело ровно один раз и превращает не-JSON ответы шлюза в контролируемую ошибку. */
export async function parseApiResponse<T>(response: Response, url = ''): Promise<T> {
  let body = '';
  let payload: any = null;
  let parsedJson = false;

  if (typeof response.text === 'function') {
    body = await response.text().catch(() => '');
    if (body.trim()) {
      try {
        payload = JSON.parse(body);
        parsedJson = true;
      } catch {
        parsedJson = false;
      }
    }
  } else if (typeof response.json === 'function') {
    try {
      payload = await response.json();
      parsedJson = true;
      body = JSON.stringify(payload);
    } catch {
      parsedJson = false;
    }
  }

  const contentType = response.headers?.get?.('content-type') ?? null;
  const htmlResponse = isHtmlResponse(body, contentType);

  if (!response.ok) {
    const status = response.status;
    const apiMessage =
      parsedJson && payload && typeof payload === 'object'
        ? (typeof payload.message === 'string' && payload.message) ||
          (typeof payload.error === 'string' && payload.error)
        : null;
    const safeMessage = htmlResponse
      ? 'Сервис вернул некорректный ответ'
      : apiMessage || response.statusText || 'Ошибка запроса';
    const retryAfter = status === 429
      ? parseRetryAfter(response.headers?.get?.('Retry-After') ?? null, payload?.retry_after)
      : undefined;

    if (status === 429 && url && retryAfter !== undefined) registerApiCooldown(url, retryAfter);

    throw new ApiError('API Error: ' + status + ' ' + safeMessage, status, {
      data: parsedJson ? payload : undefined,
      retryAfter,
      code: status === 429 ? 'RATE_LIMITED' : undefined,
    });
  }

  if (!body.trim() && !parsedJson) return undefined as T;
  if (!parsedJson) {
    throw new ApiError('API Error: 502 Invalid upstream response', 502, {
      code: 'UPSTREAM_INVALID_RESPONSE',
    });
  }
  return payload as T;
}

/** Текст ошибки для покупателя: сообщение бэка, иначе запасной. */
export function apiErrorMessage(err: unknown, fallback: string): string {
  const fromApi = (err as { data?: { message?: unknown } } | null | undefined)?.data?.message;
  if (typeof fromApi === 'string' && fromApi) return fromApi;
  return fallback;
}
