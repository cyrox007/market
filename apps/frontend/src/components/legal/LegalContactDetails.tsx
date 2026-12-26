import { usePublicContact } from '../../hooks/usePublicContact';
import { canonicalPhone, contactRowValue, validEmail } from '../../lib/public-contact';

export default function LegalContactDetails({ heading }: { heading: string }) {
  const { contact } = usePublicContact();
  const company = contact?.company_name?.trim();
  const address = contact?.address?.trim();
  const phones = contact?.phones.map(row => contactRowValue(row,'phone')).filter(value=>canonicalPhone(value)) ?? [];
  const emails = contact?.emails.map(row => contactRowValue(row,'email')).filter(value=>validEmail(value)) ?? [];

  if (!company && !address && phones.length === 0 && emails.length === 0) return null;

  return (
    <>
      <h2>{heading}</h2>
      {company && <p>{company}</p>}
      {address && <p>Адрес — {address}</p>}
      {phones.map((phone) => (
        <p key={phone}>
          Телефон — <a href={`tel:${canonicalPhone(phone)}`}>{phone}</a>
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
