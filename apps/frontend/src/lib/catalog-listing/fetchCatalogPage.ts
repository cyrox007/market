import { api, type ProductListParams, type ProductListResponse } from '../api';

/** Запросы в полёте: ключ раздела и параметров → общий промис + AbortController */
interface InFlightRequest {
  section: string;
  filterSignature: string;
  controller: AbortController;
  promise: Promise<ProductListResponse>;
}

const inFlight = new Map<string, InFlightRequest>();

const requestKey = (section: string, params: ProductListParams) =>
  `${section}|${JSON.stringify(params)}`;

const signatureWithoutPage = (params: ProductListParams) => {
  const filtersAndSort = { ...params };
  delete filtersAndSort.page;
  return JSON.stringify(filtersAndSort);
};

/** Abort requests made obsolete by a changed filter/sort selection. */
export function abortCatalogPageRequests(section: string, keepSignature: string): void {
  for (const [key, request] of inFlight) {
    if (request.section !== section || request.filterSignature === keepSignature) continue;
    request.controller.abort();
    inFlight.delete(key);
  }
}

/**
 * Страница списка товаров — один поход в API на раздел и параметры.
 * Product cards and filter facets are separate requests: a slow facet query
 * must never hold the first page or SSR hydration.
 */
export function fetchCatalogPage(
  section: string,
  params: ProductListParams,
  offer: string | null = null,
): Promise<ProductListResponse> {
  const key = requestKey(section, params) + JSON.stringify(offer);
  const running = inFlight.get(key);
  if (running) return running.promise;

  const controller = new AbortController();
  const promise = api.products.list({ ...params, include_filters: false }, controller.signal, offer)
    .finally(() => {
      if (inFlight.get(key)?.promise === promise) inFlight.delete(key);
    });
  inFlight.set(key, {
    section,
    filterSignature: signatureWithoutPage(params),
    controller,
    promise,
  });

  return promise;
}
