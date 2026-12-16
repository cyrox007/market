import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import CategoryDescription from './CategoryDescription';

describe('SEO-блок раздела', () => {
  it('заголовок — первая строка описания из админки, остальное — текст (market-docs/44, ответ 8)', () => {
    render(
      <CategoryDescription
        name="Прямые диваны"
        description={'Прямые диваны в Липецке и ещё 15 городах\nВ разделе 226 прямых диванов.'}
      />,
    );
    expect(
      screen.getByRole('heading', { name: 'Прямые диваны в Липецке и ещё 15 городах' }),
    ).toBeInTheDocument();
    expect(screen.getByText('В разделе 226 прямых диванов.')).toBeInTheDocument();
  });

  it('описание в одну строку — заголовком название раздела', () => {
    render(<CategoryDescription name="Прямые диваны" description="Классические прямые диваны." />);
    expect(screen.getByRole('heading', { name: 'Прямые диваны' })).toBeInTheDocument();
    expect(screen.getByText('Классические прямые диваны.')).toBeInTheDocument();
  });
  it('показывает нормализованный HTML как текст, не исполняя разметку', () => {
    const { container } = render(<CategoryDescription
      name="Шкафы"
      description="<p>Классические шкафы.</p>"
      descriptionText="Классические шкафы."
    />);
    expect(screen.getByText('Классические шкафы.')).toBeInTheDocument();
    expect(container.textContent).not.toContain('<p>');
    expect(screen.queryByRole('button', { name: 'Показать полностью' })).not.toBeInTheDocument();
  });

  it('показывает кнопку только при переполнении и позволяет свернуть текст', () => {
    const height = vi.spyOn(HTMLElement.prototype, 'scrollHeight', 'get').mockReturnValue(100);
    const visible = vi.spyOn(HTMLElement.prototype, 'clientHeight', 'get').mockReturnValue(40);
    try {
      render(<CategoryDescription name="Шкафы" description="Длинное описание" />);
      fireEvent.click(screen.getByRole('button', { name: 'Показать полностью' }));
      expect(screen.getByRole('button', { name: 'Скрыть' })).toHaveAttribute('aria-expanded', 'true');
      fireEvent.click(screen.getByRole('button', { name: 'Скрыть' }));
      expect(screen.getByRole('button', { name: 'Показать полностью' })).toHaveAttribute('aria-expanded', 'false');
    } finally {
      height.mockRestore();
      visible.mockRestore();
    }
  });
});
