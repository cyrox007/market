/**
 * Очередь запросов к сессионным маршрутам (корзина, избранное, сравнение, счётчики):
 * мутации строго по одной, чтения параллельно друг с другом, но не с мутацией.
 * Параллельные запросы затирают сессию Laravel друг другу. market-docs/31, 32
 */

/** Завершится, когда отработает всё поставленное: и мутации, и чтения */
let chain: Promise<unknown> = Promise.resolve();
/** Завершится, когда отработает последняя поставленная мутация */
let writesDone: Promise<unknown> = Promise.resolve();
let pending = 0;
let writeVersion = 0;

export const sessionWriteVersion = () => writeVersion;
export const STOREFRONT_SESSION_CHANGED = 'storefront-session-changed';
export const STOREFRONT_DATA_CHANGED = 'storefront-data-changed';
export const SESSION_CHANGE_KEY = 'storefront-session-revision';
export type SessionScope = 'cart' | 'wishlist' | 'compare' | 'auth';
const scopes = new Set<SessionScope>();
const idleListeners = new Set<() => void>();
const reads = new Map<string, { version: number; promise: Promise<unknown> }>();
let notificationSequence = 0;

// Only invalidation signals are shared; never personal data.
function publishChanges() {
  if (!scopes.size) return;
  const changed = [...scopes];
  scopes.clear();
  if (typeof window === 'undefined') return;
  try {
    localStorage.setItem(SESSION_CHANGE_KEY, JSON.stringify({
      scopes: changed,
      nonce: `${Date.now()}:${++notificationSequence}:${Math.random()}`,
    }));
  } catch { /* Storage may be disabled. */ }
}

export function markSessionChanged(scope: SessionScope) {
  scopes.add(scope);
  if (!isSessionBusy()) publishChanges();
}

/** One listener per storefront. Hidden tabs catch up once, after local mutations. */
export function subscribeSessionChanges(handler: (changed: ReadonlySet<SessionScope>) => void) {
  if (typeof window === 'undefined') return () => {};
  const queued = new Set<SessionScope>();
  let timer: ReturnType<typeof setTimeout> | undefined;
  let lastRefresh = Date.now();
  const schedule = () => {
    if (timer !== undefined || !queued.size || document.visibilityState === 'hidden' || isSessionBusy()) return;
    timer = setTimeout(() => {
      timer = undefined;
      if (isSessionBusy() || document.visibilityState === 'hidden') return;
      const changed = new Set(queued);
      queued.clear();
      lastRefresh = Date.now();
      handler(changed);
    }, 0);
  };
  const receive = (event: StorageEvent) => {
    if (event.key !== SESSION_CHANGE_KEY || !event.newValue) return;
    try {
      const message = JSON.parse(event.newValue) as { scopes?: unknown };
      if (!Array.isArray(message.scopes)) return;
      const valid = message.scopes.filter((scope): scope is SessionScope =>
        scope === 'cart' || scope === 'wishlist' || scope === 'compare' || scope === 'auth');
      if (!valid.length) return;
      writeVersion += 1;
      valid.forEach((scope) => queued.add(scope));
      schedule();
    } catch { /* Ignore malformed signals. */ }
  };
  const visible = () => {
    if (document.visibilityState === 'hidden') return;
    if (!queued.size && Date.now() - lastRefresh >= 10_000) queued.add('cart');
    schedule();
  };
  const offIdle = onIdle(schedule);
  window.addEventListener('storage', receive);
  window.addEventListener('focus', visible);
  document.addEventListener('visibilitychange', visible);
  return () => {
    offIdle();
    if (timer !== undefined) clearTimeout(timer);
    window.removeEventListener('storage', receive);
    window.removeEventListener('focus', visible);
    document.removeEventListener('visibilitychange', visible);
  };
}

const settle = () => {
  pending -= 1;
  if (pending === 0) {
    publishChanges();
    idleListeners.forEach((listener) => listener());
  }
};

export function runSessionTask<T>(task: () => Promise<T>): Promise<T> {
  writeVersion += 1;
  pending += 1;
  const run = chain.then(() => task());
  chain = run.then(settle, settle);
  writesDone = chain;
  return run;
}

/**
 * GET сессионного маршрута. Сервер сохраняет сессию и после GET — снимком на момент начала,
 * поэтому чтение не должно пересекаться с мутацией. Чтения между собой — параллельно.
 */
export function runSessionRead<T>(task: () => Promise<T>, key?: string): Promise<T> {
  const version = writeVersion;
  const existing = key ? reads.get(key) : undefined;
  if (existing?.version === version) return existing.promise as Promise<T>;
  pending += 1;
  const run = writesDone.then(() => task());
  // Следующая мутация дождётся и этого чтения
  chain = Promise.all([chain, run.then(settle, settle)]);
  if (key) {
    reads.set(key, { version, promise: run });
    const clear = () => { if (reads.get(key)?.promise === run) reads.delete(key); };
    void run.then(clear, clear);
  }
  return run;
}

export function isSessionBusy(): boolean {
  return pending > 0;
}

/** Очередь опустела — последняя задача завершилась. Возвращает отписку */
export function onIdle(listener: () => void): () => void {
  idleListeners.add(listener);
  return () => {
    idleListeners.delete(listener);
  };
}

/** Сброс очереди (тесты) */
export function resetSessionQueue(): void {
  chain = Promise.resolve();
  writesDone = Promise.resolve();
  pending = 0;
  writeVersion += 1;
  idleListeners.clear();
  reads.clear();
  scopes.clear();
}
