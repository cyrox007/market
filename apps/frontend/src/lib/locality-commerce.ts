import { runSessionTask } from './session-queue';

// Only explicit purchase/selection contexts hold automatic location. Storefront reads,
// navigation, cookie consent, wishlist and other unrelated interactions do not.
let held = 0;
let revision = 0;
const listeners = new Set<() => void>();
export const isLocalityCommerceHeld = () => held > 0;
export const localityCommerceRevision = () => revision;
const changed = () => { revision += 1; listeners.forEach(listener => listener()); };
export const subscribeLocalityCommerce = (listener: () => void) => {
  listeners.add(listener);
  return () => { listeners.delete(listener); };
};

/** Acquire synchronously, before a cart write or explicit modal opens; release once. */
export function holdLocalityCommerce(): () => void {
  held += 1;
  if (held === 1) changed();
  let released = false;
  return () => {
    if (released) return;
    released = true;
    held -= 1;
    if (!held) changed();
  };
}

/** Same existing session queue, only scope the automatic-location guard to cart writes. */
export function runLocalityCartTask<T>(task: () => Promise<T>): Promise<T> {
  const release = holdLocalityCommerce();
  return runSessionTask(task).finally(release);
}
