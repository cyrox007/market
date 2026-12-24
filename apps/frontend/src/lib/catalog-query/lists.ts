import { LIST_KEYS, type ListKey } from './types';

const ATTR_PREFIX = 'attr_';
const ATTR_SEARCH_PREFIX = 'attrq_';
const ELEMENT_COLOR_PARAM = /^element_colors\[([a-z0-9_-]+)\]\[\]$/i;

/** По алфавиту: порядок отметок не меняет адрес */
const sorted = (values: string[]) => [...values].sort();

/** Принимает и «a,b», и повтор ключа; без пустых и повторов */
function readValues(params: URLSearchParams, name: string): string[] {
  const values = params.getAll(name).flatMap((v) => v.split(','));
  return [...new Set(values.map((v) => v.trim()).filter(Boolean))];
}

export function readLists(params: URLSearchParams): Record<ListKey, string[]> {
  return Object.fromEntries(
    Object.entries(LIST_KEYS).map(([field, name]) => [field, readValues(params, name)]),
  ) as Record<ListKey, string[]>;
}

export function readAttributes(params: URLSearchParams): Record<string, string[]> {
  const attributes: Record<string, string[]> = {};
  for (const name of new Set(params.keys())) {
    if (!name.startsWith(ATTR_PREFIX)) continue;
    const values = readValues(params, name);
    if (values.length) attributes[name.slice(ATTR_PREFIX.length)] = values;
  }
  return attributes;
}

export function readAttributeSearch(params: URLSearchParams): Record<string, string> {
  const terms: Record<string, string> = {};
  for (const [name, value] of params) {
    const term = value.trim();
    if (name.startsWith(ATTR_SEARCH_PREFIX) && term) terms[name.slice(ATTR_SEARCH_PREFIX.length)] = term;
  }
  return terms;
}

export function readElementColors(params: URLSearchParams): Record<string, string[]> {
  const groups = new Map<string, string[]>();
  for (const name of new Set(params.keys())) {
    const slug = ELEMENT_COLOR_PARAM.exec(name)?.[1];
    if (!slug) continue;
    const values = readValues(params, name);
    if (values.length) groups.set(slug, sorted(values));
  }
  return Object.fromEntries(groups);
}

export function writeElementColors(params: URLSearchParams, groups: Record<string, string[]>): void {
  for (const slug of sorted(Object.keys(groups))) {
    for (const value of sorted(groups[slug])) params.append(`element_colors[${slug}][]`, value);
  }
}

export function writeLists(params: URLSearchParams, lists: Record<ListKey, string[]>): void {
  for (const [field, name] of Object.entries(LIST_KEYS)) {
    const values = lists[field as ListKey];
    if (values.length) params.set(name, sorted(values).join(','));
  }
}

export function writeAttributes(params: URLSearchParams, attributes: Record<string, string[]>) {
  for (const slug of sorted(Object.keys(attributes))) {
    const values = attributes[slug];
    if (values.length) params.set(`${ATTR_PREFIX}${slug}`, sorted(values).join(','));
  }
}

export function writeAttributeSearch(params: URLSearchParams, terms: Record<string, string>) {
  for (const slug of sorted(Object.keys(terms))) {
    const term = terms[slug].trim();
    if (term) params.set(`${ATTR_SEARCH_PREFIX}${slug}`, term);
  }
}
