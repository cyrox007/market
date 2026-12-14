import type { StorefrontBootstrap } from './api';
import { runSessionRead, sessionWriteVersion } from './session-queue';

type Section = keyof StorefrontBootstrap;

/** One in-flight startup request per App; subsequent reads use the original API. */
export function createStorefrontReader(load: (regionId?: number) => Promise<StorefrontBootstrap>) {
  let started = false;
  let pending: Promise<StorefrontBootstrap> | undefined;
  let version = -1;
  let region: number | undefined;
  const consumed = new Set<Section>();

  return async function read<K extends Section, T>(
    section: K,
    select: (data: StorefrontBootstrap[K]) => T,
    fallback: () => Promise<T>,
    regionId?: number,
  ): Promise<T> {
    // Wait for the first Set-Cookie before starting an incompatible read.
    // Otherwise two requests without a session cookie could create two sessions.
    const afterStartup = () => pending ? pending.then(fallback, fallback) : fallback();
    if (consumed.has(section)) return afterStartup();
    consumed.add(section);
    if (!started) {
      started = true;
      region = regionId;
      version = sessionWriteVersion();
      pending = runSessionRead(() => load(region));
      const clear = () => { pending = undefined; };
      void pending.then(clear, clear);
    }
    const request = pending;
    if (!request || version !== sessionWriteVersion() ||
        (section === 'cart' && region !== regionId)) return afterStartup();
    try {
      const result = await request;
      if (version === sessionWriteVersion() && result[section] !== undefined) {
        return select(result[section]);
      }
    } catch {
      // Old backend / outage: preserve original endpoint and error handling.
    }
    return fallback();
  };
}

export type StorefrontReader = ReturnType<typeof createStorefrontReader>;
