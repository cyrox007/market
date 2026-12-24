import { fireEvent, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { SWRConfig } from 'swr';
import { expect, it, vi } from 'vitest';
import { api, type Store } from '../../lib/api';
import Stores from './page';

vi.mock('../../lib/api', () => ({ api: { stores: { cities: vi.fn(), list: vi.fn() } } }));

it('keeps the page title while loading and recovers from a failed store request', async () => {
  vi.mocked(api.stores.cities).mockResolvedValue({ cities: ['Москва'] });
  vi.mocked(api.stores.list)
    .mockRejectedValueOnce(new Error('500'))
    .mockResolvedValueOnce({ data: [{ id: 1, name: 'Магазин на Мира', city: 'Москва', address: 'Мира, 1', phone: '+7 999 123-45-67' } as Store] });
  render(<SWRConfig value={{ provider: () => new Map() }}><MemoryRouter><Stores /></MemoryRouter></SWRConfig>);
  expect(screen.getByRole('heading', { name: 'Наши магазины' })).toBeVisible();
  fireEvent.click(await screen.findByRole('button', { name: 'Попробовать снова' }));
  expect(await screen.findByRole('link', { name: '+7 999 123-45-67' })).toHaveAttribute('href', 'tel:+79991234567');
});
