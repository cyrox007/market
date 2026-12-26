import { render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { describe, expect, it, vi } from 'vitest';
import Documents from './page';

const { state } = vi.hoisted(() => ({ state: { data: undefined as unknown, error: undefined as unknown } }));
vi.mock('swr', () => ({ default: () => ({ ...state, mutate: vi.fn() }) }));
vi.mock('../../lib/api', () => ({
  api: {
    documents: {
      get: vi.fn(),
      fileUrl: (id: number, mode: string) => `/api/v1/documents/${id}/${mode}`,
    },
  },
}));
vi.mock('../../hooks/usePageSeo', () => ({ usePageSeo: vi.fn() }));

const page = {
  hero_title: 'Документы компании', hero_description: null,
  info_title: null, info_text: null, help_title: null, help_text: null,
  help_link_label: null, email: null, phone: null, seo: null,
};

describe('Documents', () => {
  it('renders only the API content and functional links', () => {
    state.data = { page, categories: [{
      id: 1, title: 'Документы', icon: 'file-text', color: 'red',
      files: [
        { id: 4, name: 'Инструкция', format: 'PDF', size_bytes: 2048, can_preview: true },
        { id: 5, name: 'Таблица', format: 'XLSX', size_bytes: 4096, can_preview: false },
      ],
    }] };
    render(<MemoryRouter><Documents /></MemoryRouter>);
    expect(screen.getByRole('heading', { name: 'Документы компании' })).toBeTruthy();
    expect(screen.getByText('2 КБ')).toBeTruthy();
    expect(screen.getByRole('link', { name: 'Просмотреть: Инструкция' }).getAttribute('href')).toBe('/api/v1/documents/4/view');
    expect(screen.getByRole('link', { name: 'Скачать: Таблица' }).getAttribute('href')).toBe('/api/v1/documents/5/download');
    expect(screen.queryByRole('link', { name: 'Просмотреть: Таблица' })).toBeNull();
    expect(screen.queryByText('Сертификат соответствия ГОСТ')).toBeNull();
  });

  it('renders an empty published list without placeholder documents', () => {
    state.data = { page, categories: [] };
    render(<MemoryRouter><Documents /></MemoryRouter>);
    expect(screen.getByText('Документы пока не опубликованы.')).toBeTruthy();
  });
});

it('shows current and archived revisions separately and never offers a missing file', () => {
  state.data = { page, categories: [{
    id: 2, title: 'Юридические документы', icon: 'file-text', color: 'red',
    files: [{ id: 10, name: 'Текущая', format: 'Текст', size_bytes: 0, can_preview: false, has_file: false, has_body: true, revision: 2 }],
    archived_files: [{ id: 9, name: 'Архивная', format: 'PDF', size_bytes: 1024, can_preview: true, has_file: true, revision: 1, archived_at: '2026-12-25T00:00:00Z' }],
  }] };
  render(<MemoryRouter><Documents /></MemoryRouter>);
  expect(screen.getByText('Архив редакций (1)')).toBeTruthy();
  expect(screen.getByRole('link', { name: 'Читать редакцию: Текущая' }).getAttribute('href')).toBe('/documents/versions/10');
  expect(screen.queryByRole('link', { name: 'Скачать: Текущая' })).toBeNull();
  const archive = screen.getByText('Архив редакций (1)').closest('details')!;
  expect(archive.querySelector('a[aria-label="Скачать: Архивная"]')?.getAttribute('href')).toBe('/api/v1/documents/9/download');
});
