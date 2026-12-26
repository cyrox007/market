import { usePublicContact } from '../../../hooks/usePublicContact';
import { publicSocialLinks, resolvePublicContact } from '../../../lib/public-contact';
import type { ContactInfo, PublicOrganization } from '../../../lib/api';
import { Link } from 'react-router-dom';
import { Clock, Mail, Phone, Users } from 'lucide-react';
import { VkIcon, WhatsAppIcon } from '../../ui/icons/brands';
import { organizationRequisites } from '../../../data/organizationRequisites';
import { FOOTER_COLUMNS } from './lib/links';
import { PwaControls } from '../../pwa/PwaControls';
import { SupportLauncher } from '../../support/SupportLauncher';

/**
 * Свой контейнер, а не PAGE_CONTAINER: ниже 550 подвал держит 24, остальной сайт — 16.
 * Замеры трёх состояний — market-docs/25-footer.md
 */
const CONTAINER =
  'mx-auto flex w-full max-w-[1440px] storefront-container flex-col gap-6 px-[100px] py-10 max-md:px-6';

const SOCIAL = 'flex items-center rounded-lg bg-brand-green p-2.5 text-ink-inverse';

/** Иконки у контактов есть только на десктопе */
const CONTACT_ICON = 'size-6 shrink-0 max-md:hidden';

const LINK_TEXT =
  'break-words text-16 font-medium leading-snug max-vsm:text-14 max-vsm:font-normal';

export default function Footer() {
  const { contact } = usePublicContact();
  const organization = resolveOrganization(contact);
  return (
    <footer className="bg-surface-footer">
      <div className={CONTAINER}>
        <div className="flex min-w-0 items-start justify-between gap-8 max-md:flex-col max-md:gap-6">
          <Contacts contact={contact} />

          <div className="flex gap-8 max-md:grid max-md:w-full max-md:grid-cols-2 max-md:gap-4 max-vsm:grid-cols-1 max-vsm:gap-[23px]">
            {FOOTER_COLUMNS.map((column) => (
              <nav
                key={column.title}
                className="flex min-w-0 flex-col gap-2.5"
                aria-label={column.title}
              >
                <h2 className="font-display text-18 font-semibold uppercase leading-none text-ink-inverse max-vsm:text-16">
                  {column.title}
                </h2>
                {column.links.map((link) =>
                  link.to ? (
                    <Link
                      key={link.label}
                      to={link.to}
                      className={`${LINK_TEXT} text-ink-inverse/[0.72] outline-none transition-colors hover:text-ink-inverse focus-visible:text-ink-inverse motion-reduce:transition-none`}
                    >
                      {link.label}
                    </Link>
                  ) : (
                    <span
                      key={link.label}
                      aria-disabled="true"
                      className={`${LINK_TEXT} cursor-default text-ink-inverse/40`}
                    >
                      {link.label}
                    </span>
                  ),
                )}
              </nav>
            ))}
          </div>
        </div>

        <PwaControls />
        <div className="h-px w-full bg-ink-inverse/[0.24]" />

        <div className="break-words text-14 font-semibold leading-snug text-ink-inverse/[0.68]">
          <div className="flex flex-col gap-3">
            {requisiteLines(organization).map((line) => (
              <p key={line}>{line}</p>
            ))}
            <p className="uppercase">
              © {new Date().getFullYear()}{' '}
              {organization.full_name ? `${organization.full_name}. ` : ''}Все права защищены.
            </p>
          </div>
        </div>
      </div>
    </footer>
  );
}

/** Legacy backend / temporary unavailable API retains the existing published seller snapshot. */
function resolveOrganization(contact: ContactInfo | null): PublicOrganization {
  if (contact?.organization) return contact.organization;
  const r = organizationRequisites;
  return {
    full_name: r.fullName,
    short_name: null,
    inn: r.inn,
    kpp: r.kpp,
    ogrn: r.ogrn,
    okpo: r.okpo,
    legal_address: r.legalAddress,
    factual_address: null,
    postal_address: null,
    director: r.director,
  };
}

function requisiteLines(r: PublicOrganization) {
  return [
    [
      [r.inn, 'ИНН'],
      [r.kpp, 'КПП'],
      [r.ogrn, 'ОГРН'],
      [r.okpo, 'ОКПО'],
    ]
      .filter(([value]) => value)
      .map(([value, label]) => `${label} ${value}`)
      .join(', '),
    r.legal_address ? `Юридический адрес: ${r.legal_address}` : null,
    r.director ? `Генеральный директор: ${r.director}` : null,
  ].filter((line): line is string => Boolean(line));
}

/**
 * Десктоп — столбец с иконками. Ниже 980 — сетка 2 × 2 без иконок: телефон и почта
 * в первом ряду, часы и соцсети во втором. Ниже 550 — снова столбец.
 */
function Contacts({ contact }: { contact: ContactInfo | null }) {
  const { phone, phoneHref, email, hours } = resolvePublicContact(contact);
  const socials = publicSocialLinks(contact).map(({ kind, url }) => ({
    url,
    label: kind === 'vk' ? 'ВКонтакте' : 'WhatsApp',
    Icon: kind === 'vk' ? VkIcon : WhatsAppIcon,
  }));

  return (
    <div className="grid grid-cols-1 gap-4 max-md:w-full max-md:grid-cols-2 max-vsm:grid-cols-1">
      {phone && phoneHref && (
        <a
          href={phoneHref}
          className="flex items-end gap-3 break-all text-18 font-medium leading-snug text-ink-inverse outline-none transition-opacity hover:opacity-80 focus-visible:opacity-80 motion-reduce:transition-none"
        >
          <Phone className={CONTACT_ICON} />
          {phone}
        </a>
      )}

      <SupportLauncher className="text-left text-18 font-medium text-ink-inverse underline">
        Написать менеджеру
      </SupportLauncher>

      {email && (
        <a
          href={`mailto:${email}`}
          className="flex items-center gap-3 break-all text-18 font-medium leading-snug text-ink-inverse outline-none transition-opacity hover:opacity-80 focus-visible:opacity-80 motion-reduce:transition-none"
        >
          <Mail className={CONTACT_ICON} />
          {email}
        </a>
      )}

      {hours.length > 0 && (
        <p className="flex items-start gap-3 text-18 font-medium text-ink-inverse">
          <Clock className={CONTACT_ICON} />
          <span className="flex min-w-0 flex-col gap-1 leading-snug">
            {hours.map((line) => (
              <span key={line}>{line}</span>
            ))}
          </span>
        </p>
      )}

      {socials.length > 0 && (
        <div className="flex items-center gap-3">
          <Users className={`${CONTACT_ICON} text-ink-inverse`} aria-hidden="true" />
          <div className="flex items-center gap-2">
            {socials.map(({ label, Icon, url }) => (
              <a
                key={label}
                href={url}
                target="_blank"
                rel="noreferrer"
                aria-label={label}
                className={SOCIAL}
              >
                <Icon className="size-6" />
              </a>
            ))}
          </div>
        </div>
      )}
    </div>
  );
}
