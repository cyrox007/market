import { config as loadEnv } from 'dotenv';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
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
import { applySeoToHead } from '../src/lib/seo-head';
import { hasAuthSession as requestHasAuthSession } from '../src/lib/ssr-session-cookies';
import { SEARCH_SEO } from '../src/pages/search/seo';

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

async function createServer() {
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
          if (normalized.includes('/assets/')) {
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
    if (requestHasAuthSession(req.cookies)) res.setHeader('Cache-Control', 'private, no-store');
    // Never put session-specific private-offer prices into the shared SSR cache.
    const privateOffer = /^\d+$/.test(new URL(req.originalUrl, 'http://ssr.local').searchParams.get('offer') || '');
    if (privateOffer || /\/offer\//.test(req.path)) {
      res.setHeader('Cache-Control', 'private, no-store');
      res.setHeader('Referrer-Policy', 'no-referrer');
      res.setHeader('X-Robots-Tag', 'noindex, nofollow');
    }
    const withCache: typeof sharedWithCache = privateOffer ? async (_key, fetcher) => fetcher() : sharedWithCache;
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

    try {
      // Создаем SSR контекст с данными пользователя и счетчиков
      const ssrContext: SSRContext = { privateOfferContext: new URL(req.originalUrl, 'http://ssr.local').searchParams.get('offer') };

      try {
        // Загружаем API клиент для SSR
        let ssrApi: ReturnType<typeof import('../src/lib/api-ssr').createSSRApi>;
        if (!isProduction && vite) {
          try {
            const apiModule = await vite.ssrLoadModule('/src/lib/api-ssr.ts');
            ssrApi = apiModule.createSSRApi(req);
          } catch (apiError: any) {
            console.error('Error loading api-ssr:', apiError);
            throw apiError;
          }
        } else {
          // В production используем собранный модуль
          // Путь относительно текущего файла (server/index.ts)
          // api-ssr.ts собирается в dist/server/lib/api-ssr.js
          const apiModule = await import('../dist/server/lib/api-ssr.js');
          ssrApi = apiModule.createSSRApi(req);
        }

        // Персональные данные читаем только для текущего запроса.
        // Общий кеш ниже используется для публичных деревьев каталога.

        const hasAuthSession = requestHasAuthSession(req.cookies);

        // Параллельно: auth (только с сессией), счётчики и публичные деревья.
        const parallelTasks: Promise<unknown>[] = [
          // Counts also belong to guest sessions; never share them between requests.
          ssrApi.cart.count(),
          ssrApi.wishlist.count(),
          ssrApi.compare.count(),
          // Дерево категорий нужно шапке на каждом маршруте. Кэш общий для всех
          // посетителей, поэтому бэкенд получает один запрос в 5 минут.
          withCacheSWR(
            createCacheKey('/categories/tree?view=menu', undefined, undefined),
            () => ssrApi.categories.menuTree(),
            { ttl: 300 },
          ),
          // Дерево комнат — вторая таксономия, тоже нужна шапке на каждом маршруте.
          withCacheSWR(
            createCacheKey('/rooms/tree?view=menu', undefined, undefined),
            () => ssrApi.rooms.menuTree(),
            { ttl: 300 },
          ),
        ];

        if (hasAuthSession) {
          parallelTasks.unshift(
            ssrApi.auth.me(),
          );
        }

        const parallelResults = await Promise.allSettled(parallelTasks);

        let resultOffset = 0;
        if (hasAuthSession) {
          const userResponse = parallelResults[resultOffset++];
          if (
            userResponse.status === 'fulfilled' &&
            (userResponse.value as { user?: unknown })?.user
          ) {
            ssrContext.user = (userResponse.value as { user: SSRContext['user'] }).user;
            ssrContext.authChecked = true;
          }
          // Если запрос профиля не удался — authChecked не ставим, клиент перепроверит сам.
        } else {
          // Куки сессии нет — гость точно не авторизован, повторная проверка /auth/me не нужна.
          ssrContext.authChecked = true;
        }


        const cartCountResponse = parallelResults[resultOffset++];
        const wishlistCountResponse = parallelResults[resultOffset++];
        const compareCountResponse = parallelResults[resultOffset++];
        const categoryTreeResponse = parallelResults[resultOffset++];
        const roomTreeResponse = parallelResults[resultOffset++];


        if (categoryTreeResponse.status === 'fulfilled') {
          const tree = (categoryTreeResponse.value as { tree?: unknown[] })?.tree;
          if (tree?.length) ssrContext.categoryTree = tree;
        }

        if (roomTreeResponse.status === 'fulfilled') {
          const tree = (roomTreeResponse.value as { tree?: unknown[] })?.tree;
          if (tree?.length) ssrContext.roomTree = tree;
        }



        const counters = {
          cartCount:
            cartCountResponse.status === 'fulfilled'
              ? (cartCountResponse.value as { count?: number }).count || 0
              : 0,
          wishlistCount:
            wishlistCountResponse.status === 'fulfilled'
              ? (wishlistCountResponse.value as { count?: number }).count || 0
              : 0,
          compareCount:
            compareCountResponse.status === 'fulfilled'
              ? (compareCountResponse.value as { count?: number }).count || 0
              : 0,
        };

        if (counters.cartCount > 0 || counters.wishlistCount > 0 || counters.compareCount > 0) {
          ssrContext.counters = counters;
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

        // Страница товара /product/:slug — один запрос (товар + набор + сопутствующие)
        const productMatch = url.match(/^\/product\/([^/?#]+)/);
        if (productMatch) {
          const productSlug = decodeURIComponent(productMatch[1]);
          try {
            ssrContext.product = await withCacheSWR(
              createCacheKey(`/products/${productSlug}`, { region_id: regionId }),
              () => ssrApi.products.get(productSlug, { region_id: regionId }),
              { ttl: 300 },
            );
            // Отзывы — в HTML вместе с товаром (market-docs/57-задачи/10)
            const productId = ssrContext.product?.product?.id;
            if (productId && ssrContext.product.product.reviews_count > 0) {
              try {
                const reviews = await withCacheSWR(
                  createCacheKey(`/products/${productId}/reviews`),
                  () => ssrApi.reviews.list(productId),
                  { ttl: 300 },
                );
                ssrContext.productReviews = { productId, data: reviews.data ?? [] };
              } catch (reviewsError) {
                console.error('SSR reviews loading error:', reviewsError);
              }
            }
          } catch (productError: any) {
            if (productError.status !== 404) {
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
            if (categoriesResponse?.data) {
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
              withCache(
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
              withCache(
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
              const productsResponse = await withCache(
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
      }

      // SEO текущей страницы для подстановки в <head>
      const pageSeo =
        ssrContext.product?.product?.seo ?? ssrContext.category?.category?.seo ?? null;
      if (pageSeo && pageSeo.title) {
        ssrContext.seo = pageSeo;
      }

      // Рендерим React приложение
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
      const pagePath = ssrContext.product ? req.path : req.originalUrl;
      template = applySeoToHead(
        template,
        ssrContext.seo,
        `${proto}://${req.get('host')}${pagePath}`,
      );

      // Вставляем рендеренный HTML и initial state
      const initialState = JSON.stringify(ssrContext).replace(/</g, '\\u003c');
      const htmlWithState = template
        .replace(`<!--ssr-outlet-->`, html)
        .replace('</head>', `<script>window.__INITIAL_STATE__ = ${initialState}</script></head>`);

      res
        .status(unknownRoute || ssrContext.category?.notFoundSlug ? 404 : 200)
        .set({
          'Content-Type': 'text/html; charset=utf-8',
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

createServer().then((app) => {
  app.listen(port, () => {
    console.log(`SSR Server running at http://localhost:${port}`);
  });
});
