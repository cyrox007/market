import InfoPage from '../../components/layout/InfoPage';
import OrganizationDetails from '../../components/info/OrganizationDetails';
import { InfoHelp, InfoRelated, InfoSection } from '../../components/info/InfoSections';
import { usePublicContact } from '../../hooks/usePublicContact';
import { usePageSeo } from '../../hooks/usePageSeo';
import { buildTitle } from '../../constants/seo';
import EmptyState from '../../components/catalog/EmptyState';
import { Button } from '../../components/ui/primitives';

export default function Requisites() {
  const { contact, error, mutate } = usePublicContact();
  usePageSeo({
    title: buildTitle('Реквизиты'),
    description: 'Реквизиты продавца интернет-магазина Светофор-Мебель.',
    image: '/logo.png',
    robots: 'index, follow',
    open_graph_title: buildTitle('Реквизиты'),
    locale: 'ru_RU',
  });
  return (
    <InfoPage title="Реквизиты" description="Информация о продавце.">
      <div className="space-y-8">
        {error ? (
          <EmptyState
            title="Не удалось загрузить реквизиты"
            action={<Button onClick={() => void mutate()}>Попробовать снова</Button>}
          />
        ) : !contact ? (
          <p role="status">Загрузка реквизитов…</p>
        ) : (
          <InfoSection title="Организация">
            <OrganizationDetails organization={contact.organization} />
          </InfoSection>
        )}
        <InfoHelp />
        <InfoRelated
          links={[
            { label: 'Контакты', to: '/contacts' },
            { label: 'Документы', to: '/documents' },
          ]}
        />
      </div>
    </InfoPage>
  );
}
