import type { ContactInfo } from './api';
import { FOOTER_CONTACTS } from '../components/layout/Footer/lib/links';

export const contactText = (value: unknown): string => typeof value === 'string' ? value.trim() : '';

export function canonicalPhone(value: unknown): string | null {
  const text = contactText(value);
  if (!text || text.length > 255 || !/^[+0-9() .\-]+$/.test(text)) return null;
  const digits = text.replace(/\D/g, '');
  if (digits.length === 11 && /^[78]/.test(digits)) return `+7${digits.slice(1)}`;
  if (digits.length === 10) return `+7${digits}`;
  return null;
}

/** Display only: preserve an explicitly configured 8, 7 or +7 prefix. */
export function displayPublicPhone(value: string | null): string | null {
  const canonical = canonicalPhone(value);
  if (!canonical || !value) return value;
  const digits = value.replace(/\D/g, '');
  const prefix = digits.length === 11 && !value.trim().startsWith('+') ? digits[0] : '+7';
  const local = canonical.slice(2);
  return `${prefix} ${local.slice(0, 3)} ${local.slice(3, 6)} ${local.slice(6, 8)} ${local.slice(8)}`;
}

export const validEmail = (value: unknown): string | null => {
  const text = contactText(value);
  return text.length <= 255 && /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(text) ? text : null;
};

export function contactRowValue(row: unknown, key: 'phone' | 'email'): string {
  return contactText(typeof row === 'object' && row !== null ? (row as Record<string, unknown>)[key] : row);
}

/** New nullable primary fields are authoritative; legacy server responses use first valid row. */
export function resolvePublicContact(contact: ContactInfo | null) {
  const get = (field: 'phone' | 'email') => {
    if (!contact) return null;
    const primary = field === 'phone' ? 'primary_phone' : 'primary_email';
    const validate = field === 'phone' ? canonicalPhone : validEmail;
    if (Object.prototype.hasOwnProperty.call(contact, primary)) {
      const value = contact[primary];
      if (validate(value)) return contactText(value);
      // An unconfigured legacy NULL retained a visible static contact on the old storefront.
      // Never restore it over a configured list, including explicit [].
      const configured=field==='phone'?contact.phones_configured:contact.emails_configured;
      if (configured===false) return field==='phone'?FOOTER_CONTACTS.phone:FOOTER_CONTACTS.email;
      return null;
    }
    const rows = field === 'phone' ? contact.phones : contact.emails;
    const values = (rows ?? []).map(row => contactRowValue(row, field));
    return values.find(value => validate(value)) ?? null;
  };
  const phone = get('phone');
  const email = get('email');
  const hours = (contact?.working_hours ?? [])
    .map(row => [contactText(row?.day), contactText(row?.hours)].filter(Boolean).join(' ')).filter(Boolean);
  return { phone: displayPublicPhone(phone), phoneHref: phone ? `tel:${canonicalPhone(phone)}` : null, email, hours: hours.length ? hours : contact?.working_hours_configured===false ? ['Пн–Пт 9:00–18:00'] : [] };
}

/** Only a confirmed global configured number may initiate a call. Unlike the
 * legacy storefront display resolver, this never uses its static fallback. */
export function resolveConfiguredPhoneHref(contact: ContactInfo | null): string | null {
  if (!contact || contact.phones_configured === false) return null;
  if (Object.prototype.hasOwnProperty.call(contact, 'primary_phone_e164') || Object.prototype.hasOwnProperty.call(contact, 'primary_phone')) {
    const value = Object.prototype.hasOwnProperty.call(contact, 'primary_phone_e164') ? contact.primary_phone_e164 : contact.primary_phone;
    const number = canonicalPhone(value);
    return number ? `tel:${number}` : null;
  }
  // Older API responses contained only the configured list, in administrator order.
  return resolvePublicContact(contact).phoneHref;
}

export type ContactPurpose = 'general' | 'orders' | 'delivery' | 'claims' | 'privacy' | 'hr' | 'purchasing' | 'rental';
/** Do not infer appointment of an email/phone from a generic contact. */
export function resolvePurposeContact(contact: ContactInfo | null, purpose: ContactPurpose) {
  const select=(field:'phone'|'email') => {
    const validate=field==='phone'?canonicalPhone:validEmail;
    const rows=(field==='phone'?contact?.phones:contact?.emails)??[];
    const eligible=rows.filter(row=>typeof row==='object'&&row?.purpose===purpose&&validate(contactRowValue(row,field)));
    const preferred=eligible.find(row=>row.is_primary===true)??eligible[0];
    return preferred?contactRowValue(preferred,field):null;
  };
  const phone=select('phone');
  return {phone:displayPublicPhone(phone),phoneHref:phone?`tel:${canonicalPhone(phone)}`:null,email:select('email')};
}

export type PublicSocialKind = 'vk' | 'whatsapp';
export function publicSocialLinks(contact: ContactInfo | null): { kind: PublicSocialKind; url: string }[] {
  const social = [{kind: 'vk', hosts: ['vk.com','vk.ru']}, {kind: 'whatsapp', hosts: ['wa.me','whatsapp.com']}] as const;
  return social.flatMap(({kind,hosts}) => {
    const url = (contact?.social_networks ?? []).map(row => contactText(row?.url)).find(value => {
      try {
        const parsed = new URL(value);
        return parsed.protocol === 'https:' && !parsed.username && !parsed.password && parsed.pathname.length>1
          && hosts.some(host=>parsed.hostname===host || parsed.hostname.endsWith(`.${host}`));
      } catch { return false; }
    });
    return url ? [{kind,url}] : [];
  });
}
