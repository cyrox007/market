import type { ContactInfo, Store } from '../../../lib/api';
import { contactText, publicSocialLinks, resolvePublicContact, type PublicSocialKind } from '../../../lib/public-contact';

export type SocialKind = PublicSocialKind;
export interface ProductContacts {
  phone: string | null;
  phoneHref: string | null;
  phoneHours: string;
  store: { address: string; hours: string | null } | null;
  social: { kind: SocialKind; url: string }[];
}

/** Configured global contacts and actual store in the customer's city; no demo address/social URL. */
export function buildProductContacts(contact: ContactInfo | null, stores: Store[], city: string | null): ProductContacts {
  const {phone,phoneHref,hours}=resolvePublicContact(contact);
  const wanted=city?.trim().toLowerCase();
  const local=wanted?stores.find(s=>s.city?.trim().toLowerCase()===wanted):undefined;
  const store=local?{address:`г. ${local.city}, ${local.address}`,hours:contactText(local.hours)||null}
    :contactText(contact?.address)?{address:contactText(contact?.address),hours:null}:null;
  return {phone,phoneHref,phoneHours:hours.join('   '),store,social:publicSocialLinks(contact)};
}
