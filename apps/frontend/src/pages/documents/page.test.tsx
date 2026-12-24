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
