import { render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, expect, it, vi } from 'vitest';
import { usePublicContact } from '../../hooks/usePublicContact';
import type { ContactInfo } from '../../lib/api';
import Contacts from './page';
import Suppliers from '../suppliers/page';
vi.mock('../../hooks/usePublicContact', () => ({ usePublicContact: vi.fn() }));
const base: ContactInfo = {
  company_name: 'Светофор',
  address: null,
  phones: [],
  emails: [],
  social_networks: [],
  map_embed: null,
  working_hours: [],
  primary_phone: null,
  primary_email: null,
  phones_configured: true,
  emails_configured: true,
};
beforeEach(() => vi.clearAllMocks());
it('shows actual global and purpose contacts without inventing claim addresses', () => {
  vi.mocked(usePublicContact).mockReturnValue({
    contact: {
      ...base,
      primary_phone: '8 (999) 123-45-67',
      primary_email: 'general@example.test',
      emails: [{ email: 'claims@example.test', purpose: 'claims' }],
    },
    error: undefined,
    mutate: vi.fn(),
  });
  render(
    <MemoryRouter>
      <Contacts />
    </MemoryRouter>,
  );
  expect(screen.getByRole('link', { name: '8 (999) 123-45-67' })).toHaveAttribute(
    'href',
    'tel:+79991234567',
  );
  expect(screen.getByRole('link', { name: 'general@example.test' })).toHaveAttribute(
    'href',
    'mailto:general@example.test',
  );
  expect(screen.getByRole('link', { name: 'claims@example.test' })).toHaveAttribute(
    'href',
    'mailto:claims@example.test',
  );
  expect(screen.queryByText(/Ленина, 123/)).not.toBeInTheDocument();
});
it('does not silently use generic contact as supplier mailbox', () => {
  vi.mocked(usePublicContact).mockReturnValue({
    contact: { ...base, primary_email: 'general@example.test' },
    error: undefined,
    mutate: vi.fn(),
  });
  render(
    <MemoryRouter>
      <Suppliers />
    </MemoryRouter>,
  );
  expect(screen.getByText('Выделенный контакт уточняется.')).toBeVisible();
  expect(screen.queryByRole('link', { name: 'general@example.test' })).not.toBeInTheDocument();
});
