import { render, screen } from '@testing-library/react';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { expect, it, vi } from 'vitest';
import DocumentRevision from './revision';

const { state } = vi.hoisted(() => ({ state: { data: undefined as unknown, error: undefined as unknown }, }));
vi.mock('swr', () => ({ default: () => state }));
vi.mock('../../hooks/usePageSeo', () => ({ usePageSeo: vi.fn() }));
vi.mock('../../lib/api', () => ({ api: { documents: { revision: vi.fn(), fileUrl: (id: number) => '/api/v1/documents/' + id + '/download' } } }));

function page() {
  return render(<MemoryRouter initialEntries={['/documents/versions/12']}><Routes><Route path="/documents/versions/:id" element={<DocumentRevision />} /></Routes></MemoryRouter>);
}
it('renders exact archived text as text, not active HTML', () => {
  state.error = undefined;
  state.data = { document: { id: 12, name: 'Синтетический документ', revision: 1, body: '<img src=x onerror=example()>', has_file: false,
    published_at: '2026-12-25T00:00:00Z', archived_at: '2026-12-26T00:00:00Z' } };
  const { container } = page();
  expect(screen.getByText('<img src=x onerror=example()>')).toBeTruthy();
  expect(container.querySelector('img[src="x"]')).toBeNull();
  expect(screen.getByText(/Редакция 1.*Архив/)).toBeTruthy();
});
it('does not show a withdrawn or nonexistent revision', () => {
  state.data = undefined; state.error = new Error('404');
  page();
  expect(screen.getByText('Редакция недоступна.')).toBeTruthy();
  expect(screen.queryByText('<img src=x onerror=example()>')).toBeNull();
});
