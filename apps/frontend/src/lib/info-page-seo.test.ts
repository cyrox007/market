import { describe,expect,it } from 'vitest';
import { infoPageSeo,PUBLIC_INFO_PATHS } from './info-page-seo';
import { applySeoToHead } from './seo-head';

describe('public information SEO registry',()=>{
  it('sets server titles for actual active information paths and no titles for absent documents',()=>{
    expect(PUBLIC_INFO_PATHS).toContain('/payment'); expect(PUBLIC_INFO_PATHS).toContain('/guarantee');
    expect(PUBLIC_INFO_PATHS).not.toContain('/consent'); expect(infoPageSeo('/consent')).toBeNull();
    expect(infoPageSeo('/manufacturers')).toBeNull();
    for (const pathname of PUBLIC_INFO_PATHS) {const seo=infoPageSeo(pathname)!; expect(seo.title).toBeTruthy(); expect(seo.robots).toBe('index, follow');}
    expect(infoPageSeo('/pickup/')).toEqual(infoPageSeo('/pickup'));
  });
  it('published historical versions are noindex and not in the indexable list',()=>{
    expect(PUBLIC_INFO_PATHS.some(path=>path.includes('/versions/'))).toBe(false);
    const seo=infoPageSeo('/documents/versions/123');
    expect(seo?.robots).toBe('noindex, follow');
    expect(applySeoToHead('<head><title>Fixture</title></head>',seo,'https://example.test/documents/versions/123')).toContain('name="robots" content="noindex, follow"');
  });
});
