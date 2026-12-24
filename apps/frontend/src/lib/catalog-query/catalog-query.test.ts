import { describe, expect, it } from 'vitest';
import { filtersSignature, parseCatalogQuery, toCatalogSearch } from '.';

describe('адрес ↔ запрос каталога', () => {
  it('пустой адрес — первая страница, по популярности, без фильтров', () => {
    const query = parseCatalogQuery('');
    expect(query.page).toBe(1);
    expect(query.sort).toBe('popular');
    expect(toCatalogSearch(query)).toBe('');
  });

  it('сортировка и страница сохраняются туда и обратно', () => {
    const query = parseCatalogQuery('?sort=cheap&page=3');
    expect(query).toMatchObject({ sort: 'cheap', page: 3 });
    expect(toCatalogSearch(query)).toBe('sort=cheap&page=3');
  });

  it('неизвестная сортировка и кривая страница заменяются значениями по умолчанию', () => {
    expect(parseCatalogQuery('?sort=lol&page=-2')).toMatchObject({ sort: 'popular', page: 1 });
    expect(parseCatalogQuery('?page=abc').page).toBe(1);
  });

  it('старые ссылки sort+order читаются и переписываются в новом виде', () => {
    expect(toCatalogSearch(parseCatalogQuery('?sort=price&order=asc'))).toBe('sort=cheap');
    expect(toCatalogSearch(parseCatalogQuery('?sort=price&order=desc'))).toBe('sort=expensive');
    expect(toCatalogSearch(parseCatalogQuery('?sort=created_at&order=desc'))).toBe('');
  });

  it('диапазоны цены и габаритов сохраняются туда и обратно', () => {
    const search = 'price_min=10000&price_max=50000&width_min=2400&height_max=900';
    const query = parseCatalogQuery(search);
    expect(query.price).toEqual({ min: 10000, max: 50000 });
    expect(query.width).toEqual({ min: 2400 });
    expect(query.depth).toEqual({});
    expect(query.height).toEqual({ max: 900 });
    expect(toCatalogSearch(query)).toBe(search);
  });

  it('мусор в диапазоне отбрасывается, «от» больше «до» — меняются местами', () => {
    expect(parseCatalogQuery('?price_min=abc&price_max=-5').price).toEqual({});
    expect(parseCatalogQuery('?width_min=3000&width_max=2400').width).toEqual({
      min: 2400,
      max: 3000,
    });
  });

  it('списки, атрибуты и «По акции» сохраняются туда и обратно', () => {
    const search =
      'manufacturers=ikea%2Cshatura&category=pryamye&colors=grey&sizes=200x90' +
      '&attr_mechanism=akkordeon%2Cevro&on_sale=1';
    const query = parseCatalogQuery(search);
    expect(query).toMatchObject({
      manufacturers: ['ikea', 'shatura'],
      categories: ['pryamye'],
      colors: ['grey'],
      sizes: ['200x90'],
      attributes: { mechanism: ['akkordeon', 'evro'] },
      onSale: true,
    });
    expect(toCatalogSearch(query)).toBe(search);
  });

  it('канонизирует цвета каждого элемента и включает их в подпись запроса', () => {
    const query = parseCatalogQuery(
      '?element_colors[legs][]=black&element_colors[fasad][]=white&element_colors[fasad][]=oak,white&element_colors[empty][]=',
    );
    expect(query.elementColors).toEqual({ fasad: ['oak', 'white'], legs: ['black'] });
    expect(filtersSignature(query)).toBe(
      'element_colors%5Bfasad%5D%5B%5D=oak&element_colors%5Bfasad%5D%5B%5D=white&element_colors%5Blegs%5D%5B%5D=black',
    );
    expect(parseCatalogQuery(toCatalogSearch(query)).elementColors).toEqual(query.elementColors);
  });

  it('повторы и пустые значения в списках отбрасываются', () => {
    const query = parseCatalogQuery('?colors=grey,,grey&colors=red&attr_mechanism=&on_sale=0');
    expect(query.colors).toEqual(['grey', 'red']);
    expect(query.attributes).toEqual({});
    expect(query.onSale).toBe(false);
  });

  it('один и тот же выбор — один адрес, в каком порядке ни отмечали', () => {
    const a = parseCatalogQuery(
      '?manufacturers=shatura,ikea&attr_mech=evro,akkordeon&attr_color=red',
    );
    const b = parseCatalogQuery(
      '?attr_color=red&attr_mech=akkordeon,evro&manufacturers=ikea,shatura',
    );
    expect(toCatalogSearch(a)).toBe(toCatalogSearch(b));
    expect(toCatalogSearch(a)).toBe(
      'manufacturers=ikea%2Cshatura&attr_color=red&attr_mech=akkordeon%2Cevro',
    );
  });
});

describe('подпись выбора', () => {
  it('страница в подпись не входит, фильтры и сортировка входят', () => {
    const third = parseCatalogQuery('?sort=cheap&on_sale=1&page=3');
    expect(filtersSignature(third)).toBe('sort=cheap&on_sale=1');
    expect(filtersSignature(third)).toBe(filtersSignature({ ...third, page: 1 }));
    expect(filtersSignature(third)).not.toBe(filtersSignature({ ...third, onSale: false }));
  });

  it('строка поиска по атрибуту сохраняется туда и обратно, пустая отбрасывается', () => {
    const query = parseCatalogQuery('?attrq_nazvanie=%D0%9B%D0%B0%D0%B3%D1%83%D0%BD%D0%B0&attrq_kod=+');
    expect(query.attributeSearch).toEqual({ nazvanie: 'Лагуна' });
    expect(parseCatalogQuery(toCatalogSearch(query)).attributeSearch).toEqual({ nazvanie: 'Лагуна' });
  });
});
