import type { ProductDetail, SeoMeta } from './api';
import { availabilityOf } from './availability';
import { canonicalForPage } from './canonical';
import {
  isVariableParent,
  productOfferArticle,
  productOfferImages,
  productOfferNeedsPriceConfirmation,
  resolveProductVariant,
  VARIANT_PARAM,
} from '../pages/product/lib/variants';

const escapeHtml = (s: string) =>
  s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

/** Заменить тег по шаблону; нет такого — вставить перед </head> */
function upsert(head: string, pattern: RegExp, tag: string) {
  // Функцией, а не строкой: в строке замены $& и $1 — спецсимволы
  return pattern.test(head)
    ? head.replace(pattern, () => tag)
    : head.replace('</head>', () => `${tag}</head>`);
}

const meta = (attr: 'name' | 'property', key: string) =>
  new RegExp(`<meta\\s+${attr}="${key}"\\s+content="[^"]*"\\s*\\/?>`);

/**
 * SEO страницы в <head> серверного HTML — то же, что applySeoMeta делает в браузере:
 * нет canonical — адрес страницы, а не заглушка шаблона (market-docs/55)
 */
export function applySeoToHead(
  template: string,
  seo: SeoMeta | null | undefined,
  pageUrl: string,
): string {
  let head = template;
  // У адреса раздела с бэкенда номера страницы нет — дописываем его сами (market-docs/44).
  // Своего canonical нет — остаётся адрес страницы целиком, как решено в market-docs/55
  const search = pageUrl.includes('?') ? pageUrl.slice(pageUrl.indexOf('?')) : '';
  const canonical = canonicalForPage(seo?.canonical_url, search) || pageUrl;
  head = upsert(
    head,
    /<link\s+rel="canonical"\s+href="[^"]*"\s*\/?>/,
    `<link rel="canonical" href="${escapeHtml(canonical)}">`,
  );
  head = upsert(
    head,
    meta('property', 'og:url'),
    `<meta property="og:url" content="${escapeHtml(canonical)}">`,
  );
  if (!seo) return head;

  if (seo.title) {
    const title = `<title>${escapeHtml(seo.title)}</title>`;
    head = head.replace(/<title>[\s\S]*?<\/title>/, () => title);
  }
  const ogTitle = seo.open_graph_title ?? seo.title;
  if (ogTitle) {
    head = upsert(
      head,
      meta('property', 'og:title'),
      `<meta property="og:title" content="${escapeHtml(ogTitle)}">`,
    );
  }
  if (seo.description) {
    const description = escapeHtml(seo.description);
    head = upsert(
      head,
      meta('name', 'description'),
      `<meta name="description" content="${description}">`,
    );
    head = upsert(
      head,
      meta('property', 'og:description'),
      `<meta property="og:description" content="${description}">`,
    );
  }
  if (seo.image) {
    head = upsert(
      head,
      meta('property', 'og:image'),
      `<meta property="og:image" content="${escapeHtml(seo.image)}">`,
    );
  }
  if (seo.robots) {
    head = upsert(
      head,
      meta('name', 'robots'),
      `<meta name="robots" content="${escapeHtml(seo.robots)}">`,
    );
  }
  return head;
}


/** Public-only product metadata from the same SKU payload as the HTML. */
export function applyProductJsonLd(
  template: string, product: ProductDetail, pageUrl: string, search: string,
): string {
  const { selectedVariant } = resolveProductVariant(product, new URLSearchParams(search).get(VARIANT_PARAM));
  const item = selectedVariant ?? product;
  if (
    !product.name ||
    (!selectedVariant && isVariableParent(product)) ||
    productOfferNeedsPriceConfirmation(product, selectedVariant) ||
    !Number.isFinite(item.price) ||
    item.price < 0
  ) return template;
  const toHttpUrl = (value: string | null | undefined) => {
    if (!value) return undefined;
    try {
      const url = new URL(value, pageUrl);
      return ['https:', 'http:'].includes(url.protocol) ? url.href : undefined;
    } catch {
      return undefined;
    }
  };
  const url = toHttpUrl(product.seo?.canonical_url) ?? toHttpUrl(pageUrl);
  const pictures = productOfferImages(product, selectedVariant);
  const images = pictures.map(toHttpUrl).filter((value): value is string => Boolean(value));
  const stock = availabilityOf(item).status;
  const availability = stock === 'in_stock' ? 'InStock' : stock === 'backorder' ? 'BackOrder' : 'OutOfStock';
  const reviewCount = product.reviews_count ?? 0;
  const rating = Number(product.rating);
  const enriched = {
    '@context': 'https://schema.org',
    '@type': 'Product',
    name: product.name,
    sku: productOfferArticle(product, selectedVariant) || item.sku || undefined,
    description: product.seo?.description ?? undefined,
    image: images.length ? images : undefined,
    offers: { '@type': 'Offer', url, price: item.price, priceCurrency: 'RUB', availability: `https://schema.org/${availability}` },
    aggregateRating: reviewCount > 0 && rating >= 1 && rating <= 5
      ? { '@type': 'AggregateRating', ratingValue: rating, reviewCount }
      : undefined,
  };
  const json = JSON.stringify(enriched).replace(/</g, '\\u003c');
  return template.replace('</head>', () => `<script type="application/ld+json">${json}</script></head>`);
}
