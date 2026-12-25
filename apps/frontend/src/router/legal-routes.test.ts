import { matchRoutes } from 'react-router-dom';
import { describe, expect, it } from 'vitest';
import routes from './config';

describe('L12 legacy route continuity and legal archive', () => {
  it.each(['/oferta', '/privacy', '/cookies', '/documents', '/about', '/stores', '/delivery', '/returns', '/rental', '/careers', '/contacts'])('keeps %s as a public route', (path) => {
    const leaf = matchRoutes(routes, path)?.at(-1)?.route;
    expect(leaf?.path).toBe(path.slice(1));
    expect(leaf?.id).not.toBe('not-found');
  });
  it('matches explicit revision without replacing existing legal route', () => {
    expect(matchRoutes(routes, '/documents/versions/12')?.at(-1)?.route.path).toBe('documents/versions/:id');
  });
  it('does not activate unverified old OpenCart redirects', () => {
    expect(matchRoutes(routes, '/index.php?route=information%2Finformation&information_id=11')?.at(-1)?.route.id).toBe('not-found');
  });
});
