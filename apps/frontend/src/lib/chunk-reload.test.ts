import { describe, expect, it } from 'vitest';
import { isChunkLoadError } from './chunk-reload';

describe('chunk error recognition', () => {
  it.each([
    'Failed to fetch dynamically imported module: https://store.example/assets/about.js',
    'error loading dynamically imported module: https://store.example/assets/about.js',
    'Importing a module script failed.',
    'Loading chunk 12 failed.',
  ])('allows one automatic recovery for %s', (message) => {
    expect(isChunkLoadError(new TypeError(message))).toBe(true);
    expect(isChunkLoadError(message)).toBe(true);
  });

  it('does not turn a regular application error into an automatic reload', () => {
    expect(isChunkLoadError(new TypeError('Cannot read properties of undefined'))).toBe(false);
  });
});
