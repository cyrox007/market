import { matchRoutes } from 'react-router-dom';
import { describe, expect, it } from 'vitest';
import routes from './config';
import { FOOTER_COLUMNS } from '../components/layout/Footer/lib/links';
import { PUBLIC_INFO_PATHS } from '../lib/info-page-seo';

describe('L12 legacy route continuity and legal archive', () => {
  it.each(['/oferta', '/privacy', '/cookies', '/documents', '/about', '/stores', '/delivery', '/returns', '/rental', '/careers', '/contacts'])('keeps %s as a public route', (path) => {
    const leaf = matchRoutes(routes, path)?.at(-1)?.route;
    expect(leaf?.path).toBe(path.slice(1));
    expect(leaf?.id).not.toBe('not-found');
  });
  it('every visible information footer link and indexable SSR path has a real route',()=>{
    const links=FOOTER_COLUMNS.flatMap(column=>column.links).map(link=>link.to);
    expect(links).toContain('/collections/sale');
    expect(links).not.toContain('/consent');
    expect(links).not.toContain('/manufacturers');
    for (const path of [...links,...PUBLIC_INFO_PATHS]) {
      expect(path).toBeTruthy();
      const leaf=matchRoutes(routes,path!)?.at(-1)?.route;
      expect(leaf?.id).not.toBe('not-found');
      expect(leaf).toBeDefined();
    }
    expect(matchRoutes(routes,'/consent')?.at(-1)?.route.id).toBe('not-found');
  });
  it('matches explicit revision without replacing existing legal route', () => {
    expect(matchRoutes(routes, '/documents/versions/12')?.at(-1)?.route.path).toBe('documents/versions/:id');
  });
  it('does not activate unverified old OpenCart redirects', () => {
    expect(matchRoutes(routes, '/index.php?route=information%2Finformation&information_id=11')?.at(-1)?.route.id).toBe('not-found');
  });
});
