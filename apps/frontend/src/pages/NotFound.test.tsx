import { fireEvent, render, screen } from '@testing-library/react';
import { Link, MemoryRouter, Route, Routes } from 'react-router-dom';
import { expect, it } from 'vitest';
import NotFound from './NotFound';

it('offers a route to the catalog and home after following an unknown link', () => {
  render(
    <MemoryRouter>
      <Routes>
        <Route path="/" element={<Link to="/missing">Открыть старую ссылку</Link>} />
        <Route path="/catalog" element={<h1>Каталог</h1>} />
        <Route path="*" element={<NotFound />} />
      </Routes>
    </MemoryRouter>,
  );
  fireEvent.click(screen.getByRole('link', { name: 'Открыть старую ссылку' }));
  expect(screen.getByRole('heading', { name: 'Страница не найдена' })).toBeVisible();
  expect(screen.getByRole('link', { name: 'На главную' })).toHaveAttribute('href', '/');
  fireEvent.click(screen.getByRole('link', { name: 'Перейти в каталог' }));
  expect(screen.getByRole('heading', { name: 'Каталог' })).toBeVisible();
});
