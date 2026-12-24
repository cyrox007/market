import { describe, expect, it } from 'vitest';
import type { Category } from '../../lib/api';
import { pageView } from './pageView';

const divany = { slug: 'divany', children: [{ slug: 'pryamye-divany' }] } as unknown as Category;
const pryamye = { slug: 'pryamye-divany', children: [] } as unknown as Category;

describe('что показывает страница раздела', () => {
  it('раздел ещё не загружен — заглушка, а не список с «Каталогом»', () => {
    expect(pageView({ slug: 'divany', category: null, notFound: false })).toBe(
      'loading',
    );
  });

  it('на экране прежний раздел, новый грузится — тоже заглушка', () => {
    expect(pageView({ slug: 'divany', category: pryamye, notFound: false })).toBe(
      'loading',
    );
  });

  it('с подкатегориями и без них — полный список', () => {
    expect(pageView({ slug: 'divany', category: divany, notFound: false })).toBe(
      'listing',
    );
    expect(
      pageView({ slug: 'pryamye-divany', category: pryamye, notFound: false }),
    ).toBe('listing');
  });

  it('комната с подкатегориями показывает список', () => {
    const room = { ...divany, slug: 'gostinaya' } as Category;
    expect(pageView({ slug: 'gostinaya', category: room, notFound: false })).toBe(
      'listing',
    );
  });

  it('не найден — не найден', () => {
    expect(pageView({ slug: 'net', category: null, notFound: true })).toBe(
      'notFound',
    );
  });
});
