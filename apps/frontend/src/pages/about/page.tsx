import useSWR from 'swr';
import InfoPage from '../../components/layout/InfoPage';
import EmptyState from '../../components/catalog/EmptyState';
import { Button } from '../../components/ui/primitives';
import { usePageSeo } from '../../hooks/usePageSeo';
import { api } from '../../lib/api';
import Icon from '../../components/ui/icons/Icon';
import { Star, User } from 'lucide-react';

export default function About() {
  const { data, error, isValidating, mutate } = useSWR('/api/about', api.about.get, { shouldRetryOnError: false });
  const aboutData = data?.about;
  usePageSeo(aboutData?.seo ?? null);

  if (error || !aboutData) {
    return (
      <InfoPage title="О нас">
        {error ? (
          <EmptyState title="Не удалось загрузить информацию о компании"
            action={<Button shape="rounded" isLoading={isValidating} onClick={() => void mutate()}>Попробовать снова</Button>}
          />
        ) : data ? (
          <EmptyState title="Информация о компании пока не опубликована" />
        ) : <p role="status" className="text-14 text-ink-secondary">Загрузка информации о компании…</p>}
      </InfoPage>
    );
  }

  const statistics = aboutData.statistics || {};
  const formatNumber = (num?: number) => {
    if (!num) return '0';
    if (num >= 1000000) return `${(num / 1000000).toFixed(1)}M+`;
    if (num >= 1000) return `${(num / 1000).toFixed(0)}K+`;
    return `${num}+`;
  };

  return (
    <InfoPage title={aboutData.hero_title || 'О компании Светофор Мебели'} label="О нас" description={aboutData.hero_description}>
      <div>
        {aboutData.hero_image && (
          <img
            src={aboutData.hero_image_fullhd || aboutData.hero_image_hd || aboutData.hero_image}
            alt=""
            className="mb-10 aspect-[3/1] w-full rounded-card object-cover max-vsm:aspect-video"
          />
        )}
        {/* Our Story */}
        {aboutData.story_title && (
          <div className="mb-16">
            <h2 className="text-3xl font-bold mb-8">{aboutData.story_title}</h2>
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-12 items-center">
              {aboutData.story_content && (
                <div>
                  {aboutData.story_content.split('\n\n').map((paragraph, idx) => (
                    <p key={idx} className="text-gray-700 text-lg mb-4">
                      {paragraph}
                    </p>
                  ))}
                </div>
              )}
              {aboutData.story_images && aboutData.story_images.length > 0 && (
                <div className="grid grid-cols-2 gap-4">
                  {aboutData.story_images.slice(0, 2).map((img, idx) => (
                    <img
                      key={idx}
                      src={img.fullhd || img.hd || img.url}
                      alt={`История ${idx + 1}`}
                      className={`w-full h-64 object-cover object-top rounded-card ${idx === 1 ? 'mt-8' : ''}`}
                    />
                  ))}
                </div>
              )}
            </div>
          </div>
        )}

        {/* Statistics */}
        {(statistics.years || statistics.stores || statistics.clients || statistics.products) && (
          <div className="grid grid-cols-2 md:grid-cols-4 gap-6 mb-16">
            {statistics.years && (
              <div className="bg-red-50 rounded-card p-8 text-center">
                <div className="text-4xl font-bold text-red-600 mb-2">
                  {formatNumber(statistics.years)}
                </div>
                <p className="text-gray-700">лет на рынке</p>
              </div>
            )}
            {statistics.stores && (
              <div className="bg-yellow-50 rounded-card p-8 text-center">
                <div className="text-4xl font-bold text-yellow-600 mb-2">
                  {formatNumber(statistics.stores)}
                </div>
                <p className="text-gray-700">магазинов</p>
              </div>
            )}
            {statistics.clients && (
              <div className="bg-green-50 rounded-card p-8 text-center">
                <div className="text-4xl font-bold text-green-600 mb-2">
                  {formatNumber(statistics.clients)}
                </div>
                <p className="text-gray-700">довольных клиентов</p>
              </div>
            )}
            {statistics.products && (
              <div className="bg-red-50 rounded-card p-8 text-center">
                <div className="text-4xl font-bold text-red-600 mb-2">
                  {formatNumber(statistics.products)}
                </div>
                <p className="text-gray-700">товаров в каталоге</p>
              </div>
            )}
          </div>
        )}

        {/* Our Values / Advantages */}
        {aboutData.advantages && aboutData.advantages.length > 0 && (
          <div className="mb-16">
            <h2 className="text-3xl font-bold mb-8 text-center">Наши ценности</h2>
            <div className="grid grid-cols-1 md:grid-cols-3 gap-8">
              {aboutData.advantages.map((advantage) => {
                const colorClass = advantage.color || 'red';
                const getColorClasses = (color: string) => {
                  const colorMap: Record<string, { border: string; bg: string; text: string }> = {
                    red: { border: 'border-red-600', bg: 'bg-red-600', text: 'text-red-600' },
                    yellow: {
                      border: 'border-yellow-600',
                      bg: 'bg-yellow-600',
                      text: 'text-yellow-600',
                    },
                    green: {
                      border: 'border-green-600',
                      bg: 'bg-green-600',
                      text: 'text-green-600',
                    },
                    blue: { border: 'border-blue-600', bg: 'bg-blue-600', text: 'text-blue-600' },
                  };
                  return colorMap[color] || colorMap.red;
                };
                const colors = getColorClasses(colorClass);
                return (
                  <div
                    key={advantage.id}
                    className={`bg-white border-2 ${colors.border} rounded-card p-8`}
                  >
                    <div
                      className={`w-16 h-16 ${colors.bg} rounded-full flex items-center justify-center mb-6`}
                    >
                      {advantage.icon ? (
                        <Icon name={advantage.icon} className="size-[1em] text-3xl text-white" />
                      ) : (
                        <Star className="size-[1em] text-3xl text-white" />
                      )}
                    </div>
                    <h3 className={`text-2xl font-bold mb-4 ${colors.text}`}>{advantage.title}</h3>
                    {advantage.description && (
                      <p className="text-gray-700">{advantage.description}</p>
                    )}
                  </div>
                );
              })}
            </div>
          </div>
        )}

        {/* Our Team */}
        {aboutData.team_members && aboutData.team_members.length > 0 && (
          <div className="mb-16">
            <h2 className="text-3xl font-bold mb-8 text-center">Наша команда</h2>
            <div className="grid grid-cols-1 md:grid-cols-4 gap-8">
              {aboutData.team_members.map((member) => (
                <div key={member.id} className="text-center">
                  <div className="w-48 h-48 mx-auto mb-4 rounded-full overflow-hidden bg-gray-100">
                    {member.image ? (
                      <img
                        src={member.image_fullhd || member.image_hd || member.image}
                        alt={member.name}
                        className="w-full h-full object-cover object-top"
                      />
                    ) : (
                      <div className="w-full h-full flex items-center justify-center text-gray-400">
                        <User className="size-[1em] text-6xl" />
                      </div>
                    )}
                  </div>
                  <h3 className="font-bold text-lg mb-1">{member.name}</h3>
                  <p className="text-ink-secondary">{member.position}</p>
                </div>
              ))}
            </div>
          </div>
        )}

        {/* CTA */}
        <div className="rounded-card bg-surface-grey p-8 text-center max-vsm:p-4">
          <h2 className="text-3xl font-bold mb-4">Станьте частью нашей истории</h2>
          <p className="text-xl mb-8 opacity-90">
            Посетите наши салоны и убедитесь в качестве нашей мебели
          </p>
          <div className="flex flex-wrap justify-center gap-4">
            <Button to="/stores" shape="rounded">Наши магазины</Button>
            <Button to="/catalog" shape="rounded">Каталог товаров</Button>
          </div>
        </div>
      </div>
    </InfoPage>
  );
}
