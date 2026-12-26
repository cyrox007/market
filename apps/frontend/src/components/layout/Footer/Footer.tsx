import useSWR from 'swr';
import { useSSR } from '../../../contexts/ssr-context';
import { Link } from 'react-router-dom';
import { Clock, Mail, Phone, Users } from 'lucide-react';
import { VkIcon, WhatsAppIcon } from '../../ui/icons/brands';
import { organizationRequisites } from '../../../data/organizationRequisites';
import { api } from '../../../lib/api';
import { FOOTER_COLUMNS, FOOTER_CONTACTS } from './lib/links';
import { PwaControls } from '../../pwa/PwaControls';
import { SupportLauncher } from '../../support/SupportLauncher';

/**
 * Свой контейнер, а не PAGE_CONTAINER: ниже 550 подвал держит 24, остальной сайт — 16.
 * Замеры трёх состояний — market-docs/25-footer.md
 */
const CONTAINER = 'mx-auto flex w-full max-w-[1440px] storefront-container flex-col gap-6 px-[100px] py-10 max-md:px-6';

const SOCIAL = 'flex items-center rounded-lg bg-brand-green p-2.5 text-ink-inverse';

/** Иконки у контактов есть только на десктопе */
const CONTACT_ICON = 'size-6 shrink-0 max-md:hidden';

const LINK_TEXT = 'text-16 font-medium leading-none max-vsm:text-14 max-vsm:font-normal';

export default function Footer() {
  return (
    <footer className="bg-surface-footer">
      <div className={CONTAINER}>
        <div className="flex items-start justify-between gap-10 max-md:flex-col max-md:gap-6">
          <Contacts />

          <div className="flex gap-[54px] max-md:grid max-md:w-full max-md:grid-cols-2 max-md:gap-4 max-vsm:grid-cols-1 max-vsm:gap-[23px]">
            {FOOTER_COLUMNS.map((column) => (
              <nav key={column.title} className="flex flex-col gap-2.5" aria-label={column.title}>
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

        <div className="text-14 font-semibold leading-none text-ink-inverse/[0.46]">
          <div className="flex flex-col gap-3">
            {requisiteLines().map((line) => (
              <p key={line}>{line}</p>
            ))}
            <p className="uppercase">
              © {new Date().getFullYear()} {organizationRequisites.fullName}. Все права защищены.
            </p>
          </div>
        </div>
      </div>
    </footer>
  );
}

/** Источник один — тот же файл, что у оферты и эквайринга */
function requisiteLines() {
  const r = organizationRequisites;
  return [
    `ИНН ${r.inn}, КПП ${r.kpp}, ОГРН ${r.ogrn}, ОКПО ${r.okpo}`,
    `Юридический адрес: ${r.legalAddress}`,
    `Генеральный директор: ${r.director}`,
  ];
}

/**
 * Десктоп — столбец с иконками. Ниже 980 — сетка 2 × 2 без иконок: телефон и почта
 * в первом ряду, часы и соцсети во втором. Ниже 550 — снова столбец.
 */
function Contacts() {
  const initial = useSSR()?.home?.contact;
  const { data } = useSWR('/contact', () => api.contact.get(), {
    revalidateIfStale: initial === undefined,
    revalidateOnFocus: false,
    dedupingInterval: 300_000,
  });
  const socialUrls = (data?.contact?.social_networks ?? []).map(({ url }) => url?.trim() ?? '');
  const socials = [
    { label: 'ВКонтакте', Icon: VkIcon, hosts: ['vk.com', 'vk.ru'] },
    { label: 'WhatsApp', Icon: WhatsAppIcon, hosts: ['wa.me', 'whatsapp.com'] },
  ].flatMap(({ label, Icon, hosts }) => {
    const url = socialUrls.find((value) => {
      const parsed = parseSocialUrl(value);
      return parsed?.protocol === 'https:'
        && parsed.pathname.length > 1
        && hosts.some((host) => parsed.hostname === host || parsed.hostname.endsWith('.' + host));
    });
    return url ? [{ label, Icon, url }] : [];
  });

  return (
    <div className="grid grid-cols-1 gap-4 max-md:w-full max-md:grid-cols-2 max-vsm:grid-cols-1">
      <a
        href={`tel:${FOOTER_CONTACTS.phone.replace(/\D/g, '')}`}
        className="flex items-end gap-3 text-18 font-medium leading-none text-ink-inverse outline-none transition-opacity hover:opacity-80 focus-visible:opacity-80 motion-reduce:transition-none"
      >
        <Phone className={CONTACT_ICON} />
        {FOOTER_CONTACTS.phone}
      </a>

      <SupportLauncher className="text-left text-18 font-medium text-ink-inverse underline">Написать менеджеру</SupportLauncher>

      <a
        href={`mailto:${FOOTER_CONTACTS.email}`}
        className="flex items-center gap-3 text-18 font-medium leading-none text-ink-inverse outline-none transition-opacity hover:opacity-80 focus-visible:opacity-80 motion-reduce:transition-none"
      >
        <Mail className={CONTACT_ICON} />
        {FOOTER_CONTACTS.email}
      </a>

      <p className="flex items-start gap-3 text-18 font-medium text-ink-inverse">
        <Clock className={CONTACT_ICON} />
        <span className="flex flex-col gap-1 leading-none">
          {FOOTER_CONTACTS.hours.map((line) => (
            <span key={line}>{line}</span>
          ))}
        </span>
      </p>

      {socials.length > 0 && (
        <div className="flex items-center gap-3">
          <Users className={`${CONTACT_ICON} text-ink-inverse`} aria-hidden="true" />
          <div className="flex items-center gap-2">
            {socials.map(({ label, Icon, url }) => (
              <a key={label} href={url} target="_blank" rel="noreferrer" aria-label={label} className={SOCIAL}>
                <Icon className="size-6" />
              </a>
            ))}
          </div>
        </div>
      )}
    </div>
  );
}

function parseSocialUrl(value: string) {
  try {
    return new URL(value);
  } catch {
    return null;
  }
}
