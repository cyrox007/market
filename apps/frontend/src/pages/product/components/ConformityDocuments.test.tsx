import { render, screen, waitFor } from '@testing-library/react';
import { SWRConfig } from 'swr';
import { expect, it, vi } from 'vitest';
import ConformityDocuments from './ConformityDocuments';

const { get } = vi.hoisted(() => ({ get: vi.fn(async (id: number) => ({ documents: id === 10 ? [{
  id: 55, registration_number: 'TEST-ONLY', kind: 'declaration', registry_url: 'https://pub.fsa.gov.ru/rds/declaration/view/123/common',
}] : [] })) }));
vi.mock('../../../lib/api', () => ({ api: { documents: { conformity: get } } }));

it('uses the selected SKU, never another product or an unselected variant', async () => {
  const provider = new Map();
  const wrap = (productId: number | null) => <SWRConfig value={{ provider: () => provider, dedupingInterval: 0 }}><ConformityDocuments key={productId ?? 'none'} productId={productId} /></SWRConfig>;
  const { rerender } = render(wrap(null));
  expect(get).not.toHaveBeenCalled();
  rerender(wrap(10));
  const link = await screen.findByRole('link', { name: 'Декларация TEST-ONLY' });
  expect(link.getAttribute('href')).toBe('https://pub.fsa.gov.ru/rds/declaration/view/123/common');
  rerender(wrap(11));
  expect(screen.queryByRole('link', { name: 'Декларация TEST-ONLY' })).toBeNull();
  await waitFor(() => expect(get).toHaveBeenCalledWith(11));
  expect(screen.queryByRole('region', { name: 'Документы о соответствии' })).toBeNull();
});
