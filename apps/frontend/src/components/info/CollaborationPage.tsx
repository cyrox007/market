import {
  Building2,
  MapPin,
  Mail,
  Store,
  PackageCheck,
  BriefcaseBusiness,
  ShoppingBag,
  FileText,
  HeartHandshake,
} from 'lucide-react';
import InfoPage from '../layout/InfoPage';
import {
  InfoCard,
  InfoGrid,
  InfoHelp,
  InfoRelated,
  InfoSection,
  INFO_BODY,
  INFO_TITLE,
} from './InfoSections';
import { usePageSeo } from '../../hooks/usePageSeo';
import { buildTitle } from '../../constants/seo';
import { usePublicContact } from '../../hooks/usePublicContact';
import { resolvePurposeContact } from '../../lib/public-contact';
import { Button } from '../ui/primitives';

const pages = {
  rental: {
    title: 'Аренда торговых помещений',
    description: 'Рассмотрим предложения площадей для размещения магазинов.',
    cards: [
      [
        Building2,
        'Помещение',
        'Укажите общую и торговую площадь, состояние помещений и возможные условия аренды.',
      ],
      [
        MapPin,
        'Расположение',
        'Укажите адрес, доступность транспорта, парковки и подходы покупателей.',
      ],
      [Mail, 'Предложение', 'Приложите описание объекта, план и контактные данные.'],
    ],
  },
  hr: {
    title: 'Вакансии',
    description: 'Работа в компании «Светофор мебели».',
    cards: [
      [Store, 'Розничные магазины', 'Актуальные вакансии уточняются.'],
      [PackageCheck, 'Склад и логистика', 'Актуальные вакансии уточняются.'],
      [BriefcaseBusiness, 'Офис', 'Актуальные вакансии уточняются.'],
    ],
  },
  purchasing: {
    title: 'Поставщикам',
    description: 'Сотрудничество с производителями и поставщиками мебели.',
    cards: [
      [ShoppingBag, 'Ассортимент', 'Подготовьте описание товаров и условия поставок.'],
      [FileText, 'Документы', 'Уточните необходимые документы о продукции.'],
      [HeartHandshake, 'Сотрудничество', 'Оставьте контактные данные для обсуждения.'],
    ],
  },
} as const;
export default function CollaborationPage({ purpose }: { purpose: keyof typeof pages }) {
  const data = pages[purpose];
  const { contact, error, mutate } = usePublicContact();
  const details = resolvePurposeContact(contact, purpose);
  usePageSeo({
    title: buildTitle(data.title),
    description: data.description,
    image: '/logo.png',
    robots: 'index, follow',
    open_graph_title: buildTitle(data.title),
    locale: 'ru_RU',
  });
  return (
    <InfoPage title={data.title} description={data.description}>
      <div className="space-y-8">
        <div className="rounded-card bg-surface-grey p-7 max-vsm:p-5">
          <h2 className={INFO_TITLE}>Связаться с компанией</h2>
          {error ? (
            <div className="mt-3 space-y-3">
              <p>Не удалось загрузить контакт.</p>
              <Button variant="outline" onClick={() => void mutate()}>
                Попробовать снова
              </Button>
            </div>
          ) : !contact ? (
            <p role="status" className={INFO_BODY}>
              Загрузка контакта…
            </p>
          ) : (
            <div className={`${INFO_BODY} mt-3 space-y-2`}>
              {details.email && (
                <a
                  className="block break-all font-medium text-brand-green hover:underline"
                  href={`mailto:${details.email}`}
                >
                  {details.email}
                </a>
              )}
              {details.phone && details.phoneHref && (
                <a
                  className="block font-medium text-brand-green hover:underline"
                  href={details.phoneHref}
                >
                  {details.phone}
                </a>
              )}
              {!details.email && !details.phone && <p>Выделенный контакт уточняется.</p>}
            </div>
          )}
        </div>
        <InfoSection title={purpose === 'hr' ? 'Направления работы' : 'Что указать в предложении'}>
          <InfoGrid>
            {data.cards.map(([icon, title, description]) => (
              <InfoCard key={title} icon={icon} title={title}>
                {description}
              </InfoCard>
            ))}
          </InfoGrid>
        </InfoSection>
        <InfoHelp />
        <InfoRelated
          links={[
            { label: 'О компании', to: '/about' },
            { label: 'Контакты', to: '/contacts' },
            { label: 'Магазины', to: '/stores' },
          ]}
        />
      </div>
    </InfoPage>
  );
}
