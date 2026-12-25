import useSWR from 'swr';
import InfoPage from '../../components/layout/InfoPage';
import EmptyState from '../../components/catalog/EmptyState';
import { Button } from '../../components/ui/primitives';
import { usePageSeo } from '../../hooks/usePageSeo';
import { api } from '../../lib/api';
import { Store, Truck, HeartHandshake, Star, User } from 'lucide-react';
import Icon from '../../components/ui/icons/Icon';
import {
  INFO_BODY,
  INFO_CARD,
  INFO_TITLE,
  InfoCard,
  InfoGrid,
  InfoHelp,
  InfoRelated,
  InfoSection,
} from '../../components/info/InfoSections';

export default function About() {
  const { data, error, isValidating, mutate } = useSWR('/api/about', api.about.get, {
    shouldRetryOnError: false,
  });
  const about = data?.about;
  usePageSeo(about?.seo ?? null);
  return (
    <InfoPage
      title={about?.hero_title || 'О компании'}
      label="О компании"
      description={about?.hero_description}
    >
      <div className="space-y-8">
        {error ? (
          <EmptyState
            title="Не удалось загрузить информацию о компании"
            action={
              <Button isLoading={isValidating} onClick={() => void mutate()}>
                Попробовать снова
              </Button>
            }
          />
        ) : !data ? (
          <p role="status" className={INFO_BODY}>
            Загрузка информации о компании…
          </p>
        ) : !about ? (
          <EmptyState title="Информация о компании пока не опубликована" />
        ) : (
          <>
            {about.hero_image && (
              <img
                src={about.hero_image_fullhd || about.hero_image_hd || about.hero_image}
                alt=""
                className="aspect-[3/1] w-full rounded-card object-cover max-vsm:aspect-video"
              />
            )}
            {(about.story_title || about.story_content || about.story_images?.length) && (
              <InfoSection title={about.story_title || 'О компании'}>
                <div className="space-y-4 rounded-card bg-surface-grey p-7 max-vsm:p-5">
                  {about.story_content?.split('\n\n').map((paragraph, idx) => (
                    <p key={idx} className={INFO_BODY}>
                      {paragraph}
                    </p>
                  ))}
                  {about.story_images && about.story_images.length > 0 && (
                    <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                      {about.story_images.slice(0, 2).map((img, idx) => (
                        <img
                          key={idx}
                          src={img.fullhd || img.hd || img.url}
                          alt=""
                          loading="lazy"
                          className="aspect-video w-full rounded-card object-cover"
                        />
                      ))}
                    </div>
                  )}
                </div>
              </InfoSection>
            )}
            <InfoSection title="Наши направления">
              <InfoGrid>
                <InfoCard icon={Store} title="Наши магазины" to="/stores">
                  Выберите город и найдите информацию о магазинах.
                </InfoCard>
                <InfoCard icon={Truck} title="Услуги для покупателей" to="/delivery">
                  Доставка, самовывоз и сборка: условия уточняются при оформлении.
                </InfoCard>
                <InfoCard icon={HeartHandshake} title="Сотрудничество" to="/suppliers">
                  Предложения по сотрудничеству, аренде и поставкам.
                </InfoCard>
              </InfoGrid>
            </InfoSection>
            {about.statistics &&
              Object.values(about.statistics).some((v) => typeof v === 'number' && v > 0) && (
                <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
                  {(
                    [
                      ['years', 'лет на рынке'],
                      ['stores', 'магазинов'],
                      ['clients', 'клиентов'],
                      ['products', 'товаров в каталоге'],
                    ] as const
                  ).map(([key, label]) => {
                    const val = about.statistics?.[key];
                    return typeof val === 'number' && val > 0 ? (
                      <div key={key} className="rounded-card bg-surface-grey p-4 text-center">
                        <p className="font-display text-24 font-semibold text-brand-green">
                          {val.toLocaleString('ru-RU')}
                        </p>
                        <p className={INFO_BODY}>{label}</p>
                      </div>
                    ) : null;
                  })}
                </div>
              )}
            {about.advantages && about.advantages.length > 0 && (
              <InfoSection title="Наши ценности">
                <InfoGrid>
                  {about.advantages.map((advantage) => (
                    <div key={advantage.id} className={INFO_CARD}>
                      {advantage.icon ? (
                        <Icon name={advantage.icon} className="mb-4 size-8 text-brand-green" />
                      ) : (
                        <Star className="mb-4 size-8 text-brand-green" aria-hidden />
                      )}
                      <h3 className="mb-2 text-18 font-semibold">{advantage.title}</h3>
                      {advantage.description && (
                        <p className={INFO_BODY}>{advantage.description}</p>
                      )}
                    </div>
                  ))}
                </InfoGrid>
              </InfoSection>
            )}
            {about.team_members && about.team_members.length > 0 && (
              <InfoSection title="Наша команда">
                <InfoGrid>
                  {about.team_members.map((member) => (
                    <div key={member.id} className={INFO_CARD}>
                      {member.image ? (
                        <img
                          src={member.image_fullhd || member.image_hd || member.image}
                          alt=""
                          loading="lazy"
                          className="mb-4 aspect-square w-full max-w-48 rounded-card object-cover"
                        />
                      ) : (
                        <User className="mb-4 size-8 text-brand-green" aria-hidden />
                      )}
                      <h3 className="font-semibold">{member.name}</h3>
                      <p className={INFO_BODY}>{member.position}</p>
                    </div>
                  ))}
                </InfoGrid>
              </InfoSection>
            )}
          </>
        )}
        <div className="rounded-card bg-surface-grey p-6">
          <h2 className={INFO_TITLE}>Мебель для вашего дома</h2>
          <p className={`${INFO_BODY} mb-4 mt-2`}>Узнайте, где находится ближайший магазин.</p>
          <Button to="/stores">Найти магазин</Button>
        </div>
        <InfoHelp />
        <InfoRelated
          links={[
            { label: 'Контакты', to: '/contacts' },
            { label: 'Аренда', to: '/rental' },
            { label: 'Вакансии', to: '/careers' },
            { label: 'Поставщикам', to: '/suppliers' },
          ]}
        />
      </div>
    </InfoPage>
  );
}
