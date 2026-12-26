import { config as loadEnv } from 'dotenv';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import express, { type Request, type Response, type NextFunction } from 'express';
import cookieParser from 'cookie-parser';
import { createServer as createViteServer } from 'vite';
import type { SSRContext } from '../src/types/ssr';
import { withCache as sharedWithCache, withCacheSWR as sharedWithCacheSWR, createCacheKey, ssrCache } from './ssr-cache';
import {
  CATALOG_PER_PAGE,
  parseCatalogQuery,
  searchSort,
  toApiParams,
  type CatalogScope,
} from '../src/lib/catalog-query';
import { applyProductJsonLd, applySeoToHead } from '../src/lib/seo-head';
import { hasAuthSession as requestHasAuthSession } from '../src/lib/ssr-session-cookies';
import { PRODUCT_CORE_PARAMS, toProductDetailSearch } from '../src/lib/product-list-search';
import { SEARCH_SEO } from '../src/pages/search/seo';
import { infoPageSeo } from '../src/lib/info-page-seo';

const isNotFound = (reason: unknown) => (reason as { status?: number } | null)?.status === 404;

/** Запрос листинга каталога / комнаты из адреса — то же правило, что в браузере (market-docs/46) */
function listingParamsFromReq(req: Request, scope: CatalogScope) {
  const search = new URL(req.originalUrl, 'http://ssr.local').searchParams;
  return toApiParams(parseCatalogQuery(search), scope);
}

const __dirname = path.dirname(fileURLToPath(import.meta.url));
loadEnv({ path: path.resolve(__dirname, '../.env') });
const isProduction = process.env.NODE_ENV === 'production';
const port = process.env.PORT || 3000;
const base = process.env.BASE_PATH || '/';

export async function createServer() {
  const app = express();

  app.use(express.json());

  // Сброс SSR-кэша блоков главной (вызывается с Laravel после правки подборок)
  app.post('/internal/cache/invalidate', (req: Request, res: Response) => {
    const secret = process.env.FRONTEND_SSR_CACHE_INVALIDATE_SECRET || '';
    if (secret !== '' && req.header('x-cache-secret') !== secret) {
      res.status(403).json({ message: 'Forbidden' });
      return;
    }
    const prefixes = Array.isArray(req.body?.prefixes) ? (req.body.prefixes as string[]) : [];
    const removed = prefixes.length > 0 ? ssrCache.deleteByPrefixes(prefixes) : 0;
    res.json({ ok: true, removed });
  });

  let vite: any = null;

  if (!isProduction) {
    // В режиме разработки используем Vite dev server
    vite = await createViteServer({
      root: path.resolve(__dirname, '..'),
      configFile: path.resolve(__dirname, '../vite.config.ts'),
      server: { middlewareMode: true },
      appType: 'custom',
    });
    app.use(vite.middlewares);
  } else {
    // В production отдаем статические файлы с браузерным кэшем
    const clientDistPath = path.resolve(__dirname, '../dist/client');
    // В assets/ лежат только хешированные файлы Vite — долгий кэш; index.html — без кэша
    app.use(
      express.static(clientDistPath, {
        index: false,
        setHeaders(res, filePath) {
          const normalized = filePath.replace(/\\/g, '/');
          if (normalized.endsWith('/market-sw.js')) {
            res.setHeader('Cache-Control', 'no-store, no-cache, must-revalidate');
            res.setHeader('Service-Worker-Allowed', '/');
            res.setHeader('Content-Type', 'application/javascript; charset=utf-8');
          } else if (normalized.endsWith('/market.webmanifest')) {
            res.setHeader('Cache-Control', 'no-cache, must-revalidate');
            res.setHeader('Content-Type', 'application/manifest+json; charset=utf-8');
          } else if (normalized.includes('/assets/')) {
            res.setHeader('Cache-Control', 'public, max-age=31536000, immutable');
          } else if (normalized.endsWith('.html') || normalized.endsWith('.html/')) {
            res.setHeader('Cache-Control', 'private, no-cache, no-store, must-revalidate');
          } else {
            // Остальная статика (favicon, manifest и т.д.) — 1 час
            res.setHeader('Cache-Control', 'public, max-age=3600');
          }
        },
      }),
    );
  }

  // Парсинг cookies
  app.use(cookieParser());

  // Обработка всех маршрутов
  app.use('*', async (req: Request, res: Response, next: NextFunction) => {
    const hasSession = requestHasAuthSession(req.cookies);
    if (hasSession) res.setHeader('Cache-Control', 'private, no-store');
    // Never put session-specific private-offer prices into the shared SSR cache.
    const originalRequest = new URL(req.originalUrl, 'http://ssr.local');
    const privateOffer = /^\d+$/.test(originalRequest.searchParams.get('offer') || '');
    if (privateOffer || /\/offer\//.test(req.path)) {
      res.setHeader('Cache-Control', 'private, no-store');
      res.setHeader('Referrer-Policy', 'no-referrer');
      res.setHeader('X-Robots-Tag', 'noindex, nofollow');
    }
    const withCache: typeof sharedWithCache = privateOffer ? async (_key, fetcher) => fetcher() : sharedWithCache;
    // Listing APIs may return buyer-specific prices even without a private offer.
    const withListingCache: typeof sharedWithCache = hasSession ? async (_key, fetcher) => fetcher() : withCache;
    const withCacheSWR: typeof sharedWithCacheSWR = privateOffer ? async (_key, fetcher) => fetcher() : sharedWithCacheSWR;
    const url = req.originalUrl.replace(base, '/') || '/';

    const homeCollectionFilters = new Set(['new', 'featured', 'sale']);
    try {
      const parsed = new URL(url, 'http://ssr.local');
      if (
        (parsed.pathname === '/account' || parsed.pathname === '/account/') &&
        parsed.searchParams.get('section') === 'favorites'
      ) {
        res.redirect(302, `${base.replace(/\/$/, '')}/favorites`);
        return;
      }
      if (
        (parsed.pathname === '/catalog' || parsed.pathname === '/catalog/') &&
        parsed.searchParams.has('filter')
      ) {
        const filter = parsed.searchParams.get('filter');
        if (filter && homeCollectionFilters.has(filter)) {
          const target = `${base.replace(/\/$/, '')}/collections/${filter}`;
          res.redirect(302, target);
          return;
        }
      }
    } catch {
      // ignore malformed URL
    }

    const ssrStart = performance.now();
    const serverTiming: string[] = [];
    let productNotFound = false;
    let documentRevisionNotFound = false;
    let documentRevisionUnavailable = false;
    let apiRequests = 0;
    let firstPageRequest: number | undefined;
    const countApiRequest = () => { apiRequests += 1; };
    async function time<T>(name: string, load: () => Promise<T>): Promise<T> {
      const start = performance.now();
      try {
        return await load();
      } finally {
        serverTiming.push(`${name};dur=${(performance.now() - start).toFixed(1)}`);
      }
    }

    try {
      // Создаем SSR контекст с данными пользователя и счетчиков
      const ssrContext: SSRContext = { privateOfferContext: originalRequest.searchParams.get('offer') };
      const infoSeo=infoPageSeo(new URL(url,'http://ssr.local').pathname);
      if (infoSeo) ssrContext.seo=infoSeo;
      if (infoSeo?.robots?.startsWith('noindex') && !privateOffer) res.setHeader('X-Robots-Tag', 'noindex, follow');

      let sharedData: Promise<void> | undefined;
      let publicInfoContact: Promise<void> | undefined;
      let pageStart: number | undefined;
      try {
        // И общие, и страничные загрузчики используют тот же клиент и общий счётчик.
        const apiModule: typeof import('../src/lib/api-ssr') = !isProduction && vite
          ? await vite.ssrLoadModule('/src/lib/api-ssr.ts')
          : await import('../dist/server/lib/api-ssr.js');
        const sharedApi = apiModule.createSSRApi(req, countApiRequest);
        const ssrApi = apiModule.createSSRApi(req, () => {
          firstPageRequest ??= performance.now();
          countApiRequest();
        });

        // Summary and menu do not supply the page's API parameters.
        // Both groups must be settled before serializing the shared request context.
        sharedData = time('ssr_shared', async () => {
          // Персональные данные читаем только для текущего запроса.
          // Общий кеш ниже используется для публичных деревьев каталога.

          const [buyerContext, categoryTreeResponse, roomTreeResponse] = await Promise.allSettled([
            time('ssr_buyer_context', async () => {
              // Fresh visitors establish a session in the browser's bootstrap request.
              const hasSession = requestHasAuthSession(req.cookies);
              const summary = hasSession ? await sharedApi.storefront.summary() : null;
              return { hasSession, summary };
            }),
            withCacheSWR(
              createCacheKey('/categories/tree?view=menu', undefined, undefined),
              () => sharedApi.categories.menuTree(),
              { ttl: 300 },
            ),
            withCacheSWR(
              createCacheKey('/rooms/tree?view=menu', undefined, undefined),
              () => sharedApi.rooms.menuTree(),
              { ttl: 300 },
            ),
          ] as const);

          if (buyerContext.status === 'fulfilled') {
            const { hasSession, summary } = buyerContext.value;
            if (summary) {
              ssrContext.user = summary.user;
              ssrContext.authChecked = true;
              ssrContext.counters = {
                cartCount: summary.counters.cart,
                wishlistCount: summary.counters.wishlist,
                compareCount: summary.counters.compare,
              };
            } else if (!hasSession) {
              ssrContext.authChecked = true;
            }
          }

          if (categoryTreeResponse.status === 'fulfilled' && Array.isArray(categoryTreeResponse.value?.tree)) {
            ssrContext.categoryTree = categoryTreeResponse.value.tree;
          }
          if (roomTreeResponse.status === 'fulfilled' && Array.isArray(roomTreeResponse.value?.tree)) {
            ssrContext.roomTree = roomTreeResponse.value.tree;
          }
        }).catch((error) => console.error('SSR shared data loading error:', error));

        pageStart = performance.now();
        // Information pages need actual global contacts/requisites on the first HTML response.
        // Reuse the pre-existing contact fallback key, make exactly one uncached read per info request.
        if (infoSeo?.robots==='index, follow') {
          publicInfoContact=ssrApi.contact.get().then(contact=>{
            ssrContext.home={...ssrContext.home,contact};
          }).catch(()=>{ /* existing client SWR can retry; no fabricated data */ });
        }
        const regionId = ssrContext.region?.id;

        // Загружаем данные в зависимости от URL
        // Главная страница
        if (url === '/' || url === '') {
          try {
            // Главная: stale-while-revalidate — следующий пользователь сразу получает кэш, в фоне кэш обновляется
            // Ключи без region_id: бэкенд отдаёт один и тот же список товаров (регион только для корзины), кэш общий для всех
            const [categoriesResponse, featuredResponse, slidersResponse, contactResponse] =
              await Promise.allSettled([
                withCacheSWR(
                  createCacheKey('/categories', undefined, undefined),
                  () => ssrApi.categories.list(),
                  { ttl: 300 }, // 5 минут для категорий
                ),
                withCacheSWR(
                  createCacheKey('/products/featured', undefined, undefined),
                  () => ssrApi.products.featured({ region_id: regionId }),
                  { ttl: 120 }, // 2 минуты для товаров
                ),
                withCacheSWR(
                  createCacheKey('/sliders/home', undefined, undefined),
                  () => ssrApi.sliders.home(),
                  { ttl: 120 },
                ),
                ssrApi.contact.get(),
              ]);

            const title = contactResponse.status === 'fulfilled'
              ? contactResponse.value.contact.home_meta_title?.trim()
              : null;
            if (title) {
              ssrContext.seo = {
                title,
                open_graph_title: title,
                description: null,
                image: null,
                canonical_url: null,
                robots: null,
                locale: null,
              };
            }
            ssrContext.home = {};
            if (contactResponse.status === 'fulfilled') {
              ssrContext.home.contact = contactResponse.value;
            }
            if (categoriesResponse.status === 'fulfilled') {
              ssrContext.home.categories = categoriesResponse.value.data;
            }
            if (featuredResponse.status === 'fulfilled') {
              ssrContext.home.featuredProducts = featuredResponse.value.data;
            }
            if (slidersResponse.status === 'fulfilled') {
              ssrContext.home.sliders = slidersResponse.value.data;
            }
          } catch (error) {
            console.error('SSR home data loading error:', error);
          }
        }

        // Основные данные товара без редакционных подборок; отзывы остаются в HTML.
        const productMatch = url.match(/^\/product\/([^/?#]+)/);
        if (productMatch) {
          const productSlug = decodeURIComponent(productMatch[1]);
          try {
            const params = { region_id: regionId, ...PRODUCT_CORE_PARAMS };
            const loadProduct = () => ssrApi.products.get(productSlug, params);
            // Even without ?offer, a session may qualify for customer-specific price rules.
            ssrContext.product = await time('ssr_product_core', () => requestHasAuthSession(req.cookies)
              ? loadProduct()
              : withCacheSWR(
                  createCacheKey(`/products/${productSlug}${toProductDetailSearch(params)}`),
                  loadProduct,
                  { ttl: 300 },
                ));
            // Ограничение SSR: ждём отзывы для HTML/SEO (market-docs/57-задачи/10).
            // Оптимизация этого ожидания требует сохранения SEO-контракта.
            const productId = ssrContext.product?.product?.id;
            if (productId && ssrContext.product.product.reviews_count > 0) {
              try {
                const reviews = await time('ssr_product_reviews', () => withCacheSWR(
                  createCacheKey(`/products/${productId}/reviews`),
                  () => ssrApi.reviews.list(productId),
                  { ttl: 300 },
                ));
                ssrContext.productReviews = { productId, data: reviews.data ?? [] };
              } catch (reviewsError) {
                console.error('SSR reviews loading error:', reviewsError);
              }
            }
          } catch (productError: any) {
            if (isNotFound(productError)) {
              productNotFound = true;
              ssrContext.productNotFoundSlug = productSlug;
            } else {
              console.error('SSR product loading error:', productError);
            }
          }
        }

        // Страница каталога /catalog — только список категорий (кешируем сегментно, меняются в основном числа)
        const catalogIndexMatch = url.match(/^\/catalog\/?$/);
        if (catalogIndexMatch) {
          try {
            const categoriesResponse = await withCache(
              createCacheKey('/categories', undefined, undefined),
              () => ssrApi.categories.list(),
              { ttl: 300 }, // 5 минут — структура категорий стабильна, обновляются в основном products_count
            );
            if (Array.isArray(categoriesResponse?.data)) {
              ssrContext.home = ssrContext.home || {};
              ssrContext.home.categories = categoriesResponse.data;
            }
          } catch (error) {
            console.error('SSR catalog index loading error:', error);
          }
        }

        // Страница категории /catalog/:category, в т. ч. вложенная /catalog/a/b — slug из последнего
        // сегмента, без query. market-docs/40
        const categoryMatch = url.match(/^\/catalog\/([^?#]+)/);
        const categorySlug = categoryMatch?.[1].split('/').filter(Boolean).pop();
        if (categoryMatch && categorySlug) {
          try {
            const productsParams = listingParamsFromReq(req, {
              scope: 'category',
              slug: categorySlug,
              regionId,
            });

            const [categoryResponse, productsResponse] = await Promise.allSettled([
              withCache(
                createCacheKey(`/categories/${categorySlug}`, undefined, undefined),
                () => ssrApi.categories.get(categorySlug),
                { ttl: 300 }, // 5 минут для категории
              ),
              withListingCache(
                createCacheKey('/products', productsParams, undefined),
                () => ssrApi.products.list(productsParams),
                { ttl: 120 }, // 2 минуты для списка товаров
              ),
            ]);

            ssrContext.category = {};
            if (categoryResponse.status === 'fulfilled') {
              ssrContext.category.category = categoryResponse.value.category;
            } else if (isNotFound(categoryResponse.reason)) {
              ssrContext.category.notFoundSlug = categorySlug;
            }
            if (productsResponse.status === 'fulfilled') {
              ssrContext.category.products = productsResponse.value;
              ssrContext.category.productsParams = productsParams;
            }
          } catch (error) {
            console.error('SSR category data loading error:', error);
          }
        }

        // Страница комнаты /rooms/:room — та же логика, что и категория, но через rooms API.
        const roomMatch = url.match(/^\/rooms\/([^?#]+)/);
        const roomSlug = roomMatch?.[1].split('/').filter(Boolean).pop();
        if (roomMatch && roomSlug) {
          try {
            const productsParams = listingParamsFromReq(req, {
              scope: 'room',
              slug: roomSlug,
              regionId,
            });

            const [roomResponse, productsResponse] = await Promise.allSettled([
              withCache(
                createCacheKey(`/rooms/${roomSlug}`, undefined, undefined),
                () => ssrApi.rooms.get(roomSlug),
                { ttl: 300 },
              ),
              withListingCache(
                createCacheKey('/products', productsParams, undefined),
                () => ssrApi.products.list(productsParams),
                { ttl: 120 },
              ),
            ]);

            ssrContext.category = {};
            if (roomResponse.status === 'fulfilled') {
              ssrContext.category.category = roomResponse.value.category;
            } else if (isNotFound(roomResponse.reason)) {
              ssrContext.category.notFoundSlug = roomSlug;
            }
            if (productsResponse.status === 'fulfilled') {
              ssrContext.category.products = productsResponse.value;
              ssrContext.category.productsParams = productsParams;
            }
          } catch (error) {
            console.error('SSR room data loading error:', error);
          }
        }

        // Archive versions remain noindex. Prove the version is public on every request;
        // never serialize the revision body into SSR context or infer publication from an ID.
        const infoPath=new URL(url,'http://ssr.local').pathname;
        if (/^\/documents\/versions(?:\/|$)/.test(infoPath)) {
          const match=infoPath.match(/^\/documents\/versions\/([1-9]\d*)\/?$/);
          const id=match?Number(match[1]):NaN;
          if (!Number.isSafeInteger(id)) documentRevisionNotFound=true;
          else {
            try {
              const response=await ssrApi.documents.revision(id);
              if (response?.document?.id!==id) documentRevisionUnavailable=true;
            } catch (error) {
              if (isNotFound(error)) documentRevisionNotFound=true;
              else documentRevisionUnavailable=true;
            }
          }
        }

        // Документы запрашиваем без общего кеша, чтобы снятие публикации вступало в силу сразу.
        if (new URL(url, 'http://ssr.local').pathname.replace(/\/$/, '') === '/documents') {
          try {
            ssrContext.documents = await ssrApi.documents.get();
            const seo = ssrContext.documents.page?.seo;
            if (seo) ssrContext.seo = { ...seo, canonical_url: seo.canonical_url ?? null };
          } catch (error) {
            console.error('SSR documents data loading error:', error);
          }
        }

        // Страница поиска /search?q=...
        const searchMatch = url.match(/^\/search/);
        if (searchMatch) {
          ssrContext.seo = SEARCH_SEO;
          try {
            const queryParams = req.query as Record<string, string | string[] | undefined>;
            const query = Array.isArray(queryParams.q) ? queryParams.q[0] : queryParams.q;
            if (query) {
              const page = parseInt(
                Array.isArray(queryParams.page) ? queryParams.page[0] : queryParams.page || '1',
                10,
              );
              const { sort, sort_by, sort_order } = searchSort(
                new URL(req.originalUrl, 'http://ssr.local').searchParams,
              );
              const searchParams = {
                page,
                // Как на клиенте (pages/search) — иначе SSR и переходы по номерам считают страницы по-разному
                per_page: CATALOG_PER_PAGE,
                sort_by,
                sort_order,
                region_id: regionId,
              };
              const productsResponse = await withListingCache(
                createCacheKey('/products/search', { q: query, ...searchParams }),
                () => ssrApi.products.search(query, searchParams),
                { ttl: 60 }, // 1 минута для поиска (часто меняется)
              );
              ssrContext.search = {
                query,
                sort,
                products: productsResponse,
              };
            }
          } catch (error) {
            console.error('SSR search data loading error:', error);
          }
        }

        // Страница наборов /sets
        if (url.startsWith('/sets') && !url.match(/^\/set\//)) {
          try {
            const queryParams = req.query as Record<string, string | string[] | undefined>;
            const page = parseInt(
              Array.isArray(queryParams.page) ? queryParams.page[0] : queryParams.page || '1',
              10,
            );
            const setsResponse = await withCache(
              createCacheKey('/sets', { page, per_page: 24 }),
              () => ssrApi.sets.list({ page, per_page: 24 }),
              { ttl: 180 }, // 3 минуты для наборов
            );
            ssrContext.sets = setsResponse;
          } catch (error) {
            console.error('SSR sets data loading error:', error);
          }
        }

        // Страница набора /set/:id
        const setMatch = url.match(/^\/set\/(\d+)/);
        if (setMatch) {
          const setId = parseInt(setMatch[1], 10);
          try {
            const setResponse = await withCache(
              createCacheKey(`/sets/${setId}`, undefined, undefined),
              () => ssrApi.sets.get(setId),
              { ttl: 180 }, // 3 минуты для набора
            );
            ssrContext.set = setResponse;
          } catch (error) {
            console.error('SSR set data loading error:', error);
          }
        }
      } catch (error) {
        // Игнорируем ошибки загрузки данных - приложение все равно должно работать
        console.error('SSR data loading error:', error);
      } finally {
        await publicInfoContact;
        if (pageStart !== undefined) {
          serverTiming.push(`ssr_page;dur=${(performance.now() - pageStart).toFixed(1)}`);
        }
        await sharedData;
      }

      // SEO текущей страницы для подстановки в <head>
      const pageSeo =
        ssrContext.product?.product?.seo ?? ssrContext.category?.category?.seo ?? null;
      if (pageSeo && pageSeo.title) {
        ssrContext.seo = pageSeo;
      }

      // Рендерим React приложение
      const renderStart = performance.now();
      let html: string;
      let unknownRoute = false;
      if (!isProduction && vite) {
        // В dev режиме используем Vite для загрузки модулей
        try {
          const entryServer = await vite.ssrLoadModule('/src/entry-server.tsx');
          unknownRoute = entryServer.isUnknownRoute(req.originalUrl);
          html = await entryServer.render(req.originalUrl, ssrContext);
        } catch (loadError: any) {
          console.error('Error loading entry-server:', loadError);
          throw loadError;
        }
      } else {
        // В production используем собранный модуль
        // Путь относительно текущего файла (server/index.ts)
        const { render: renderApp, isUnknownRoute } = await import('../dist/server/entry-server.js');
        unknownRoute = isUnknownRoute(req.originalUrl);
        html = await renderApp(req.originalUrl, ssrContext);
      }

      serverTiming.push(`ssr_render;dur=${(performance.now() - renderStart).toFixed(1)}`);

      // Читаем index.html
      let template: string;
      if (!isProduction && vite) {
        template = await vite.transformIndexHtml(
          url,
          fs.readFileSync(path.resolve(__dirname, '../index.html'), 'utf-8'),
        );
        // Ранняя подстановка стилей в начало head — меньше FOUC при SSR
        if (!template.includes('href="/src/index.css"')) {
          template = template.replace(
            /<head>/,
            '<head>\n<link rel="stylesheet" href="/src/index.css" />',
          );
        }
      } else {
        const indexPath = path.resolve(__dirname, '../dist/client/index.html');
        if (!fs.existsSync(indexPath)) {
          throw new Error(`Index file not found at ${indexPath}. Run 'npm run build:ssr' first.`);
        }
        template = fs.readFileSync(indexPath, 'utf-8');
      }

      // SEO в <head>; нет canonical — адрес страницы (market-docs/55)
      const proto = req.get('x-forwarded-proto')?.split(',')[0] || req.protocol;
      // У товара canonical без ?variant — один адрес на все варианты (market-docs/57)
      const pagePath = ssrContext.product ? originalRequest.pathname : req.originalUrl;
      const pageUrl = `${proto}://${req.get('host')}${pagePath}`;
      template = applySeoToHead(template, ssrContext.seo, pageUrl);
      // Do not publish personalized price or availability as public structured data.
      if (ssrContext.product?.product && !privateOffer && !requestHasAuthSession(req.cookies)) {
        // Read the same query as StaticRouter without adding it to the canonical URL.
        template = applyProductJsonLd(template, ssrContext.product.product, pageUrl, originalRequest.search);
      }

      // Вставляем рендеренный HTML и initial state
      const initialState = JSON.stringify(ssrContext).replace(/</g, '\\u003c');
      const htmlWithState = template
        .replace(`<!--ssr-outlet-->`, html)
        .replace('</head>', `<script>window.__INITIAL_STATE__ = ${initialState}</script></head>`);

      // Кэш-попадание не является исходящим запросом; попытки со сбоем учитываются.
      if (firstPageRequest !== undefined) {
        serverTiming.push(`ssr_first_page_request;dur=${(firstPageRequest - ssrStart).toFixed(1)}`);
      }
      serverTiming.push(`ssr_api_requests;desc="${apiRequests}"`);
      serverTiming.push(`ssr_total;dur=${(performance.now() - ssrStart).toFixed(1)}`);
      res
        .status(unknownRoute || productNotFound || documentRevisionNotFound || ssrContext.category?.notFoundSlug ? 404 : documentRevisionUnavailable ? 503 : 200)
        .set({
          'Content-Type': 'text/html; charset=utf-8',
          'Server-Timing': serverTiming.join(', '),
          'Cache-Control': 'private, no-cache, no-store, must-revalidate',
          Pragma: 'no-cache',
          Expires: '0',
        })
        .end(htmlWithState);
    } catch (e: any) {
      // В режиме разработки показываем ошибку Vite
      if (!isProduction && vite && vite.ssrFixStacktrace) {
        try {
          vite.ssrFixStacktrace(e);
        } catch (fixError) {
          // Игнорируем ошибки при исправлении стека
          console.error('SSR Error:', e);
        }
      } else {
        console.error('SSR Error:', e);
      }
      next(e);
    }
  });

  // Обработка ошибок
  app.use((err: any, req: Request, res: Response, _next: NextFunction) => {
    console.error('SSR Error:', err);
    res.status(500).end(err.message);
  });

  return app;
}

if (process.argv[1] && import.meta.url === pathToFileURL(path.resolve(process.argv[1])).href) {
  createServer().then((app) => {
    app.listen(port, () => {
      console.log(`SSR Server running at http://localhost:${port}`);
    });
  });
}
