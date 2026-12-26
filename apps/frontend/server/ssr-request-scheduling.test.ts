// @vitest-environment node
import { createServer as createHttpServer, type IncomingMessage, type Server } from 'node:http';
import type { AddressInfo } from 'node:net';
import { afterAll, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { createServer } from './index';
import { ssrCache } from './ssr-cache';
import type { SSRContext } from '../src/types/ssr';
import { deferred } from '../src/test/deferred';

// Express and the API client use real loopback HTTP; only the Vite transform and React render are stubbed.
vi.mock('vite', () => ({
  createServer: async () => ({
    middlewares: (_req: unknown, _res: unknown, next: () => void) => next(),
    ssrLoadModule: (path: string) =>
      path === '/src/lib/api-ssr.ts'
        ? import('../src/lib/api-ssr')
        : { render: async () => '<main></main>', isUnknownRoute: () => false },
    transformIndexHtml: (_url: string, template: string) => template,
  }),
}));

async function listen(server: Server) {
  await new Promise<void>((resolve, reject) => {
    server.once('error', reject);
    server.listen(0, '127.0.0.1', resolve);
  });
  return `http://127.0.0.1:${(server.address() as AddressInfo).port}`;
}

function close(server: Server | undefined) {
  if (!server) return Promise.resolve();
  return new Promise<void>((resolve) => {
    server.close(() => resolve());
    server.closeAllConnections();
  });
}

function readInitialState(html: string): SSRContext {
  const state = html.match(/window\.__INITIAL_STATE__ = (.*?)<\/script>/s)?.[1];
  expect(state).toBeDefined();
  return JSON.parse(state!);
}

function serverTiming(response: Response) {
  const header = response.headers.get('server-timing') ?? '';
  return {
    duration(name: string) {
      const value = header.match(new RegExp(`(?:^|, )${name};dur=([0-9.]+)`))?.[1];
      return value === undefined ? undefined : Number(value);
    },
    requests: Number(header.match(/ssr_api_requests;desc="([0-9]+)"/)?.[1] ?? NaN),
  };
}

interface RecordedRequest {
  path: string;
  params: URLSearchParams;
  cookie?: string;
  offer?: string | string[];
}

const isMenu = (r: RecordedRequest) =>
  r.params.get('view') === 'menu' && ['/categories/tree', '/rooms/tree'].includes(r.path);
const isSummary = (r: RecordedRequest) => r.path === '/storefront/bootstrap';
let menuGate: ReturnType<typeof deferred<void>> | undefined;
let productGate: ReturnType<typeof deferred<void>> | undefined;
let publicApiError: string | undefined;
let received: RecordedRequest[] = [];
let upstream: Server | undefined;
let frontend: Server | undefined;
let origin: string;

async function apiReply(req: IncomingMessage) {
  const url = new URL(req.url!, 'http://127.0.0.1');
  const hit = {
    path: url.pathname.replace(/^\/api\/v1/, ''),
    params: url.searchParams,
    cookie: req.headers.cookie,
    offer: req.headers['x-private-price-context'],
  };
  received.push(hit);
  if (isMenu(hit) || isSummary(hit)) await menuGate?.promise;
  if (hit.path === '/products/chair') await productGate?.promise;

  if (hit.path === publicApiError) return { status: 503, body: {} };
  if (isMenu(hit)) return { status: 200, body: { tree: [] } };
  if (isSummary(hit)) {
    return {
      status: 200,
      body: { user: { id: 7 }, counters: { cart: 2, wishlist: 3, compare: 4 } },
    };
  }
  if (hit.path === '/products/chair') {
    const price = hit.cookie?.includes('=buyer-a')
      ? hit.offer === '42' ? 42 : 95
      : hit.cookie?.includes('=buyer-b') && !hit.offer ? 108 : 120;
    return { status: 200, body: { product: { id: 19, slug: 'chair', name: 'Fixture Chair', images: ['/chair.jpg'], rating: 4.5, reviews_count: 1, in_stock: true, price } } };
  }
  if (hit.path === '/products/sofa' || hit.path === '/products/sofa-blue' || hit.path === '/products/kit') {
    const isOffer = hit.path.endsWith('-blue');
    const isKit = hit.path.endsWith('/kit');
    const blue = {
      id: 21, slug: 'sofa-blue', sku: 'BLUE', external_id: '0021',
      price: hit.cookie?.includes('=buyer-a') ? 250 : 300,
      in_stock: false, available_to_order: true, images: ['/blue.jpg'], is_bundle_configured: false,
    };
    const green = {
      id: 22, slug: 'sofa-green', sku: 'GREEN', external_id: '0022', price: isKit ? 800 : 400,
      in_stock: true, images: [], is_bundle_configured: true,
    };
    return { status: 200, body: { product: {
      id: 20, slug: 'sofa', price: 999, ...(isOffer ? blue : {}), name: 'Fixture Sofa',
      is_variable: !isOffer, is_variant: isOffer, is_sellable_bundle: isKit,
      images: ['/parent.jpg'], variants: [blue, green],
    } } };
  }
  if ((hit.path === '/products' || hit.path === '/products/search') && hit.params.get('page') === '3') {
    const price = hit.cookie?.includes('=buyer-a')
      ? hit.offer === '42' ? 42 : 95
      : hit.cookie?.includes('=buyer-b') ? 108 : 120;
    return { status: 200, body: { data: [{ id: 19, slug: 'chair', price }], meta: { current_page: 1 } } };
  }
  if (hit.path === '/categories/chairs' || hit.path === '/rooms/chairs') {
    return { status: 200, body: { category: { slug: 'chairs', id: 4, seo: {
      title: 'Fixture category SEO',
      description: 'Fixture description',
      canonical_url: 'https://shop.example.invalid/catalog/chairs',
    } } } };
  }
  if (hit.path === '/categories/missing' || hit.path === '/products/missing') return { status: 404, body: {} };
  if (hit.path === '/documents/123/revision') return { status: 200, body: { document: { id:123, body:'SYNTHETIC-ARCHIVE-BODY' } } };
  if (hit.path === '/documents/124/revision') return { status: 404, body: {} };
  if (hit.path === '/contact') {
    return { status: 200, body: { contact: { home_meta_title: 'Market', social_networks: [] } } };
  }
  if (hit.path === '/sliders/home') {
    return { status: 200, body: { data: { top: { main: [] }, bottom: [] } } };
  }
  if (hit.path === '/products/19/reviews') return { status: 200, body: { data: [{ id: 1 }] } };
  return { status: 200, body: { data: [], meta: { current_page: 2 } } };
}

beforeAll(async () => {
  upstream = createHttpServer(async (req, res) => {
    const result = await apiReply(req);
    res.writeHead(result.status, { 'Content-Type': 'application/json' }).end(JSON.stringify(result.body));
  });
  vi.stubEnv('API_SSR_BASE_URL', `${await listen(upstream)}/api/v1`);
  vi.stubEnv('SSR_API_TIMEOUT_MS', '3000');
  frontend = createHttpServer(await createServer());
  origin = await listen(frontend);
});

beforeEach(() => {
  ssrCache.clear();
  menuGate = undefined;
  productGate = undefined;
  publicApiError = undefined;
  received = [];
});

afterAll(async () => {
  menuGate?.resolve();
  productGate?.resolve();
  await close(frontend);
  await close(upstream);
  vi.unstubAllEnvs();
});

describe('SSR request scheduling', () => {
  it('returns noindex for all archive URLs and real 404 for unpublished revisions without embedding body',async()=>{
    const valid=await fetch(origin+'/documents/versions/123');
    expect(valid.status).toBe(200);
    expect(valid.headers.get('x-robots-tag')).toBe('noindex, follow');
    const html=await valid.text();
    expect(html).toContain('name="robots" content="noindex, follow"');
    expect(html).not.toContain('SYNTHETIC-ARCHIVE-BODY');
    expect(received.filter(request=>request.path==='/documents/123/revision')).toHaveLength(1);
    received=[];
    await (await fetch(origin+'/documents/versions/123')).text();
    expect(received.filter(request=>request.path==='/documents/123/revision')).toHaveLength(1);
    const missing=await fetch(origin+'/documents/versions/124');
    expect(missing.status).toBe(404);
    expect(missing.headers.get('x-robots-tag')).toBe('noindex, follow');
    expect((await missing.text())).not.toContain('SYNTHETIC-ARCHIVE-BODY');
    const invalid=await fetch(origin+'/documents/versions/not-an-id');
    expect(invalid.status).toBe(404);
    publicApiError='/documents/125/revision';
    const outage=await fetch(origin+'/documents/versions/125');
    expect(outage.status).toBe(503);
    expect(outage.headers.get('x-robots-tag')).toBe('noindex, follow');
  });

  it('uses the active information route title and reads global contacts directly on every request', async () => {
    for (const route of ['/contacts','/requisites','/pickup','/payment','/suppliers','/guarantee']) {
      received=[];
      const response=await fetch(origin+route);
      expect(response.status).toBe(200);
      const html=await response.text();
      expect(readInitialState(html).seo?.title).toBeTruthy();
      expect(readInitialState(html).home?.contact?.contact.home_meta_title).toBe('Market');
      expect(received.filter(request=>request.path==='/contact')).toHaveLength(1);
    }
  });

  it.each([
    { route: '/', endpoint: '/products/featured', stateKey: 'home' },
    { route: '/search?q=chair&page=2', endpoint: '/products/search', stateKey: 'search' },
    { route: '/catalog', endpoint: '/categories', stateKey: 'home' },
    { route: '/catalog/furniture/chairs?page=2', endpoint: '/products', stateKey: 'category' },
    { route: '/product/chair', endpoint: '/products/chair', stateKey: 'product' },
  ] as const)('starts $endpoint before the menu or summary unblocks on $route', async ({
    route, endpoint, stateKey,
  }) => {
    menuGate = deferred<void>();
    if (stateKey === 'product') productGate = deferred<void>();
    let sent = false;
    const navigation = fetch(origin + route, {
      headers: { Cookie: 'laravel-session=synthetic' },
    }).then((response) => { sent = true; return response; });
    try {
      await vi.waitFor(() => {
        expect(received.filter(isMenu)).toHaveLength(2);
        expect(received.filter(isSummary)).toHaveLength(1);
        expect(received.some(({ path }) => path === endpoint)).toBe(true);
      });
      expect(sent).toBe(false);
      if (productGate) {
        expect(received.some(({ path }) => path.includes('/reviews'))).toBe(false);
        productGate.resolve();
        await vi.waitFor(() => expect(received.some(({ path }) => path === '/products/19/reviews')).toBe(true));
        expect(sent).toBe(false);
      }
      if (stateKey === 'category') {
        expect(received.find(({ path }) => path === '/products')?.params.get('include_filters')).toBe('0');
        expect(received.some(({ path }) => path.endsWith('/filters'))).toBe(false);
      }
    } finally {
      menuGate.resolve();
      productGate?.resolve();
      await navigation;
    }

    const response = await navigation;
    expect(response.status).toBe(200);
    for (const span of ['ssr_shared', 'ssr_page', 'ssr_render', 'ssr_total']) {
      expect(response.headers.get('server-timing')).toMatch(new RegExp(`${span};dur=\\d+(?:\\.\\d+)?`));
    }
    const timing = serverTiming(response);
    expect(timing.requests).toBe(received.length);
    expect(timing.duration('ssr_buyer_context')).toBeGreaterThanOrEqual(0);
    expect(timing.duration('ssr_first_page_request')).toBeGreaterThanOrEqual(0);
    expect(timing.duration('ssr_first_page_request')).toBeLessThanOrEqual(timing.duration('ssr_total')!);
    const ssr = readInitialState(await response.text());
    expect(ssr[stateKey]).toBeDefined();
    expect(ssr.categoryTree).toEqual([]);
    expect(ssr.roomTree).toEqual([]);
    expect(ssr.user).toEqual({ id: 7 });
    expect(ssr.authChecked).toBe(true);
    expect(ssr.counters).toEqual({ cartCount: 2, wishlistCount: 3, compareCount: 4 });

    // Session-specific product HTML must not seed the guest cache. Warm it as an
    // anonymous visitor, then retain the original warm-cache assertions.
    if (stateKey === 'product' || stateKey === 'category' || stateKey === 'search') await (await fetch(origin + route)).text();
    received = [];
    const warm = await fetch(origin + route);
    expect(readInitialState(await warm.text())[stateKey]).toEqual(ssr[stateKey]);
    expect(received.some(isMenu)).toBe(false);
    expect(received.some(isSummary)).toBe(false);
    expect(received.some(({ path }) => path === endpoint)).toBe(false);
    expect(serverTiming(warm).requests).toBe(received.length);
    if (route !== '/') {
      expect(serverTiming(warm).requests).toBe(0);
      expect(serverTiming(warm).duration('ssr_first_page_request')).toBeUndefined();
    }
  });

  it('keeps private offer prices and headers isolated between requests for the same SKU', async () => {
    const request = async (session: string, suffix: string) => {
      const response = await fetch(`${origin}/product/chair${suffix}`, {
        headers: { Cookie: `laravel-session=${session}` },
      });
      return { headers: response.headers, state: readInitialState(await response.text()) };
    };
    const [a, b, guest] = await Promise.all([
      request('buyer-a', '?offer=42'),
      request('buyer-b', '?offer=42'),
      request('', ''),
    ]);
    expect(a.state.product?.product.price).toBe(42);
    expect(b.state.product?.product.price).toBe(120);
    expect(guest.state.product?.product.price).toBe(120);
    expect(a.headers.get('cache-control')).toContain('no-store');
    expect(b.headers.get('x-robots-tag')).toBe('noindex, nofollow');
    expect(guest.headers.has('x-robots-tag')).toBe(false);
    expect(received.filter(({ path }) => path === '/products/chair').map(r => r.offer).sort())
      .toEqual(['42', '42', undefined]);
  });

  it('keeps regular buyer prices out of the shared guest product cache', async () => {
    const request = async (session?: string) => {
      const response = await fetch(origin + '/product/chair', {
        headers: session ? { Cookie: `laravel-session=${session}` } : undefined,
      });
      expect(response.headers.get('cache-control')).toContain('no-store');
      return readInitialState(await response.text()).product?.product.price;
    };
    expect(await Promise.all([request('buyer-a'), request('buyer-b'), request()]))
      .toEqual([95, 108, 120]);
    expect(await request()).toBe(120);
    expect(received.filter(({ path }) => path === '/products/chair')).toHaveLength(3);
  });

  it.each([
    ['/catalog/chairs?page=3', '/products'],
    ['/rooms/chairs?page=3', '/products'],
    ['/search?q=chair&page=3', '/products/search'],
  ])('keeps buyer listing prices and the warm guest response isolated on %s', async (route, endpoint) => {
    const readPrice = async (session?: string) => {
      const response = await fetch(origin + route, {
        headers: session ? { Cookie: `laravel-session=${session}` } : undefined,
      });
      const state = readInitialState(await response.text());
      return (state.search?.products ?? state.category?.products)?.data[0]?.price;
    };

    expect(await readPrice()).toBe(120);
    expect(await Promise.all([readPrice('buyer-a'), readPrice('buyer-b'), readPrice()]))
      .toEqual([95, 108, 120]);
    expect(received.filter(({ path }) => path === endpoint)).toHaveLength(3);
  });

  it.each([
    ['/catalog/chairs?page=3', '/products'],
    ['/rooms/chairs?page=3', '/products'],
    ['/search?q=chair&page=3', '/products/search'],
  ])('forwards a private offer on %s without caching it as a guest result', async (route, endpoint) => {
    const read = async (tail = '', session?: string) => {
      const response = await fetch(origin + route + tail, {
        headers: session ? { Cookie: `laravel-session=${session}` } : undefined,
      });
      const state = readInitialState(await response.text());
      if (tail) expect(response.headers.get('cache-control')).toContain('no-store');
      return (state.search?.products ?? state.category?.products)?.data[0]?.price;
    };
    expect(await read('&offer=42', 'buyer-a')).toBe(42);
    expect(await read('&offer=42', 'buyer-b')).toBe(108);
    expect(await read()).toBe(120);
    expect(await read()).toBe(120);
    expect(received.filter(({ path }) => path === endpoint).map(r => r.offer)).toEqual(['42', '42', undefined]);
  });

  it('does not count cache hits or share counters between concurrent requests', async () => {
    await (await fetch(origin + '/catalog/chairs')).text();
    received = [];
    productGate = deferred<void>();
    const cold = fetch(origin + '/product/chair', { headers: { Cookie: 'laravel-session=buyer-a' } });
    try {
      await vi.waitFor(() => expect(received.some(({ path }) => path === '/products/chair')).toBe(true));
      const warm = await fetch(origin + '/catalog/chairs');
      expect(serverTiming(warm).requests).toBe(0);
      expect(serverTiming(warm).duration('ssr_first_page_request')).toBeUndefined();
      await warm.text();
    } finally {
      productGate.resolve();
    }
    const product = await cold;
    expect(serverTiming(product).requests).toBe(3); // summary, product and reviews
    expect(readInitialState(await product.text()).product?.product.price).toBe(95);
  });

  it('only asks the product endpoint for core fields and preserves review data for the SSR render', async () => {
    const response = await fetch(origin + '/product/chair');
    expect(response.status).toBe(200);
    expect(response.headers.get('server-timing')).toContain('ssr_product_core;dur=');
    expect(response.headers.get('server-timing')).toContain('ssr_product_reviews;dur=');
    const hits = received.filter(({ path }) => path.startsWith('/products/'));
    expect(hits.map(hit => hit.path)).toEqual(['/products/chair', '/products/19/reviews']);
    expect(hits[0].params.get('include_related')).toBe('0');
    expect(hits[0].params.get('include_bundle')).toBe('0');
    const html = await response.text();
    const data = readInitialState(html);
    expect(data.productReviews).toEqual({ productId: 19, data: [{ id: 1 }] });
    const schema = JSON.parse(html.match(/<script type="application\/ld\+json">(.*?)<\/script>/s)![1]);
    expect(schema).toMatchObject({
      '@type': 'Product', name: 'Fixture Chair', aggregateRating: { reviewCount: 1, ratingValue: 4.5 },
      offers: { price: 120, priceCurrency: 'RUB' },
    });
  });

  it.each([
    ['/product/sofa', 400, '0022', '/parent.jpg', 'InStock'],
    ['/product/sofa-blue', 300, '0021', '/blue.jpg', 'BackOrder'],
    ['/product/sofa?variant=21', 300, '0021', '/blue.jpg', 'BackOrder'],
    ['/product/sofa?variant=999', 400, '0022', '/parent.jpg', 'InStock'],
    ['/product/kit', 800, '0022', '/parent.jpg', 'InStock'],
  ])('publishes the visible offer in structured data at %s', async (path, price, sku, image, stock) => {
    const response = await fetch(origin + path);
    expect(response.status).toBe(200);
    const html = await response.text();
    const schema = JSON.parse(html.match(/<script type="application\/ld\+json">(.*?)<\/script>/s)![1]);
    expect(schema).toMatchObject({
      sku, image: [origin + image],
      offers: { price, availability: 'https://schema.org/' + stock },
    });
    expect(schema.offers.url).toBe(origin + path.split('?')[0]);
    expect(html).toContain(`<link rel="canonical" href="${origin + path.split('?')[0]}">`);
  });

  it('does not advertise a kit offer whose price must be confirmed', async () => {
    const response = await fetch(origin + '/product/kit?variant=21');
    expect(response.status).toBe(200);
    expect(await response.text()).not.toContain('application/ld+json');
  });

  it.each([
    ['?offer=42', 'laravel-session=buyer-a', 42],
    ['', 'laravel-session=buyer-a', 95],
    ['?offer=42', '', 120],
  ])('does not publish structured metadata for private context %s / %s', async (query, cookie, price) => {
    const response = await fetch(origin + '/product/chair' + query, {
      headers: cookie ? { Cookie: cookie } : {},
    });
    const html = await response.text();
    expect(readInitialState(html).product?.product.price).toBe(price);
    expect(html).not.toContain('application/ld+json');
  });

  it('does not expose a personalized variant price in JSON-LD or cache it for guests', async () => {
    const path = '/product/sofa?variant=21';
    const privateResponse = await fetch(origin + path, { headers: { Cookie: 'laravel-session=buyer-a' } });
    const privateHtml = await privateResponse.text();
    expect(readInitialState(privateHtml).product?.product.variants?.[0].price).toBe(250);
    expect(privateHtml).not.toContain('application/ld+json');
    const publicHtml = await (await fetch(origin + path)).text();
    const schema = JSON.parse(publicHtml.match(/<script type="application\/ld\+json">(.*?)<\/script>/s)![1]);
    expect(schema.offers.price).toBe(300);
  });

  it('preserves product HTTP 404 and does not request secondary data for an absent product', async () => {
    const response = await fetch(origin + '/product/missing');
    expect(response.status).toBe(404);
    expect(readInitialState(await response.text()).productNotFoundSlug).toBe('missing');
    expect(received.filter(({ path }) => path.startsWith('/products/')).map(hit => hit.path)).toEqual(['/products/missing']);
  });

  it('renders the product when the SSR reviews service fails', async () => {
    publicApiError = '/products/19/reviews';
    const response = await fetch(origin + '/product/chair');
    expect(response.status).toBe(200);
    const data = readInitialState(await response.text());
    expect(data.product?.product.slug).toBe('chair');
    expect(data.productReviews).toBeUndefined();
  });

  it('keeps a valid listing when a menu fails and preserves category 404', async () => {
    publicApiError = '/categories/tree';
    const valid = await fetch(origin + '/catalog/chairs');
    const html = await valid.text();
    const ssr = readInitialState(html);
    expect(serverTiming(valid).requests).toBe(received.length);
    expect(html).toContain('<title>Fixture category SEO</title>');
    expect(html).toContain('https://shop.example.invalid/catalog/chairs');
    expect(valid.status).toBe(200);
    expect(ssr.category?.products?.data).toEqual([]);
    expect(ssr.categoryTree).toBeUndefined();
    const missing = await fetch(origin + '/catalog/missing');
    expect(missing.status).toBe(404);
    expect(readInitialState(await missing.text()).category?.notFoundSlug).toBe('missing');
  });
});
