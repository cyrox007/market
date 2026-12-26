import InfoPage from '../../components/layout/InfoPage';
import OrganizationDetails from '../../components/info/OrganizationDetails';
import {
  INFO_BODY,
  INFO_CARD,
  InfoCard,
  InfoGrid,
  InfoHelp,
  InfoRelated,
  InfoSection,
} from '../../components/info/InfoSections';
import { Button } from '../../components/ui/primitives';
import EmptyState from '../../components/catalog/EmptyState';
import { usePageSeo } from '../../hooks/usePageSeo';
import { buildTitle } from '../../constants/seo';
import { usePublicContact } from '../../hooks/usePublicContact';
import {
  resolvePublicContact,
  resolvePurposeContact,
  publicSocialLinks,
} from '../../lib/public-contact';
import { Phone, Mail, Store } from 'lucide-react';
import { VkIcon, WhatsAppIcon } from '../../components/ui/icons/brands';

export default function Contacts() {
  const { contact, error, mutate } = usePublicContact();
  const details = resolvePublicContact(contact);
  usePageSeo({
    title: buildTitle('Контакты'),
    description:
      'Контакты интернет-магазина Светофор-Мебель. Адреса магазинов, телефоны, режим работы.',
    image: '/logo.png',
    robots: 'index, follow',
    open_graph_title: buildTitle('Контакты'),
    locale: 'ru_RU',
  });
  const departments = [
    ['general', 'Общие вопросы'],
    ['delivery', 'Доставка и сервис'],
    ['claims', 'Возвраты и претензии интернет-заказов'],
    ['hr', 'Кадры и вакансии'],
    ['purchasing', 'Поставщики'],
    ['rental', 'Аренда'],
  ] as const;
  const socials = publicSocialLinks(contact);
  return (
    <InfoPage title="Контакты" description="Информация о продавце и доступные способы связи.">
      <div className="space-y-8">
        {error ? (
          <EmptyState
            title="Не удалось загрузить контактные данные"
            action={<Button onClick={() => void mutate()}>Попробовать снова</Button>}
          />
        ) : !contact ? (
          <p role="status" className={INFO_BODY}>
            Загрузка контактных данных…
          </p>
        ) : (
          <>
            <InfoGrid>
              <InfoCard icon={Phone} title="Телефон">
                {details.phone && details.phoneHref ? (
                  <a href={details.phoneHref} className="font-semibold text-ink hover:underline">
                    {details.phone}
                  </a>
                ) : (
                  <p>Телефон уточняется.</p>
                )}
                {details.hours.length > 0 && (
                  <div className="mt-2">
                    <p>Интернет-магазин</p>
                    {details.hours.map((line) => (
                      <p key={line}>{line}</p>
                    ))}
                  </div>
                )}
              </InfoCard>
              <InfoCard icon={Mail} title="Электронная почта">
                {details.email ? (
                  <a
                    href={`mailto:${details.email}`}
                    className="break-all font-semibold text-ink hover:underline"
                  >
                    {details.email}
                  </a>
                ) : (
                  'Адрес уточняется.'
                )}
              </InfoCard>
              <InfoCard icon={Store} title="Магазины" to="/stores">
                Адреса, графики и контакты по городам.
              </InfoCard>
            </InfoGrid>
            <InfoSection title="Куда обратиться">
              <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
                {departments.map(([purpose, title]) => {
                  const row = resolvePurposeContact(contact, purpose);
                  return (
                    <div key={purpose} className={INFO_CARD}>
                      <h3 className="font-semibold">{title}</h3>
                      <div className={INFO_BODY}>
                        {row.phone && row.phoneHref && (
                          <a className="block hover:underline" href={row.phoneHref}>
                            {row.phone}
                          </a>
                        )}
                        {row.email && (
                          <a
                            className="block break-all hover:underline"
                            href={`mailto:${row.email}`}
                          >
                            {row.email}
                          </a>
                        )}
                        {!row.phone && !row.email && <p>Выделенный контакт уточняется.</p>}
                      </div>
                    </div>
                  );
                })}
              </div>
            </InfoSection>
            {socials.length > 0 && (
              <InfoSection title="Социальные сети">
                <div className="flex flex-wrap gap-3">
                  {socials.map(({ kind, url }) => {
                    const Icon = kind === 'vk' ? VkIcon : WhatsAppIcon;
                    const label = kind === 'vk' ? 'ВКонтакте' : 'WhatsApp';
                    return (
                      <a
                        key={kind}
                        href={url}
                        target="_blank"
                        rel="noreferrer"
                        className="inline-flex items-center gap-2 rounded-btn border border-surface-border px-4 py-3 hover:bg-surface-grey"
                      >
                        <Icon className="size-6" />
                        {label}
                      </a>
                    );
                  })}
                </div>
              </InfoSection>
            )}
            <InfoSection title="Организация">
              <OrganizationDetails organization={contact.organization} />
            </InfoSection>
          </>
        )}
        <InfoHelp />
        <InfoRelated
          links={[
            { label: 'Магазины', to: '/stores' },
            { label: 'Реквизиты', to: '/requisites' },
            { label: 'Документы', to: '/documents' },
          ]}
        />
      </div>
    </InfoPage>
  );
}
