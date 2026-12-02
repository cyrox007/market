import useSWR from 'swr';
import { api } from '../../lib/api';

export default function LegalContactDetails({ heading }: { heading: string }) {
  const { data } = useSWR('/contact', () => api.contact.get(), {
    revalidateOnFocus: false,
    dedupingInterval: 300_000,
  });
  const contact = data?.contact;
  const company = contact?.company_name?.trim();
  const address = contact?.address?.trim();
  const phones = contact?.phones.map(({ phone }) => phone?.trim() || '').filter(Boolean) ?? [];
  const emails = contact?.emails.map(({ email }) => email?.trim() || '').filter(Boolean) ?? [];

  if (!company && !address && phones.length === 0 && emails.length === 0) return null;

  return (
    <>
      <h2>{heading}</h2>
      {company && <p>{company}</p>}
      {address && <p>Адрес — {address}</p>}
      {phones.map((phone) => (
        <p key={phone}>
          Телефон — <a href={`tel:${phone.replace(/[^+\d]/g, '')}`}>{phone}</a>
        </p>
      ))}
      {emails.map((email) => (
        <p key={email}>
          Электронная почта — <a href={`mailto:${email}`}>{email}</a>
        </p>
      ))}
    </>
  );
}
