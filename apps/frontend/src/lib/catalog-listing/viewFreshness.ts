/** Keep an SSR snapshot's original age when a route is revisited in the same document. */
const snapshots = new WeakMap<object, number>();

export function snapshotTime(snapshot: object): number {
  // A shared server response object may outlive this document. SSR has deliberately
  // selected it for this request; only age that document's fallback on the client.
  if (typeof window === 'undefined') return Date.now();
  const prior = snapshots.get(snapshot);
  if (prior !== undefined) return prior;
  const now = Date.now();
  snapshots.set(snapshot, now);
  return now;
}
