const KEY = 'chunk_reload';

export function isChunkLoadError(error: unknown): boolean {
  const message = error instanceof Error ? error.message : typeof error === 'string' ? error : '';
  return (
    message.includes('Failed to fetch dynamically imported module') ||
    message.startsWith('error loading dynamically imported module:') ||
    message.includes('Loading chunk') ||
    message.includes('Importing a module script failed')
  );
}

/** One attempt per interrupted document chain. Without writable storage, only manual retry. */
export function reloadAfterChunkError() {
  try {
    if (window.sessionStorage.getItem(KEY)) return;
    window.sessionStorage.setItem(KEY, '1');
  } catch {
    return;
  }
  window.location.reload();
}

export function clearChunkReload() {
  try {
    window.sessionStorage.removeItem(KEY);
  } catch {
    // Storage can be restricted; the explicit reload button still works.
  }
}
