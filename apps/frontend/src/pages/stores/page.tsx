import { useState } from 'react';
import useSWR from 'swr';
import InfoPage from '../../components/layout/InfoPage';
import EmptyState from '../../components/catalog/EmptyState';
import { Button } from '../../components/ui/primitives';
import { api } from '../../lib/api';
import type { Store } from '../../lib/api';
import { usePageSeo } from '../../hooks/usePageSeo';
import { buildTitle } from '../../constants/seo';
import {
  Clock,
  Eye,
  Gift,
  MapPin,
  Phone,
  Share2,
  Smile,
  Store as StoreIcon,
} from 'lucide-react';

export default function Stores() {
  const [selectedCity, setSelectedCity] = useState('');
  const [shareMessage, setShareMessage] = useState('');
  const cities = useSWR('/api/stores/cities', api.stores.cities, { shouldRetryOnError: false });
  const stores = useSWR(
    ['/api/stores', selectedCity],
    () => api.stores.list({ city: selectedCity || undefined }),
    { shouldRetryOnError: false },
  );
  const filteredStores = stores.data?.data ?? [];

  usePageSeo({
    title: buildTitle('Магазины'),
    description: 'Адреса и контакты магазинов Светофор-Мебель.',
    image: '/logo.png',
    robots: 'index, follow',
    open_graph_title: buildTitle('Магазины'),
    locale: 'ru_RU',
  });

  // Получаем код для Яндекс карты или формируем URL для Google Maps
  const getMapContent = () => {
    if (filteredStores.length === 0) return null;

    // Если есть Яндекс карта у первого магазина, используем её
    const firstStore = filteredStores[0];
    if (firstStore.yandex_map) {
      // Если это iframe код, извлекаем src
      const iframeMatch = firstStore.yandex_map.match(/src=["']([^"']+)["']/);
      const src = iframeMatch?.[1] ?? firstStore.yandex_map;
      if (/^https?:\/\//i.test(src)) return { src };
    }

    // Иначе используем Google Maps
    if (firstStore.coordinates_array) {
      return {
        type: 'google',
        src: `https://www.google.com/maps/embed?pb=!1m18!1m12!1m3!1d2000!2d${firstStore.coordinates_array.lng}!3d${firstStore.coordinates_array.lat}!2m3!1f0!2f0!3f0!3m2!1i1024!2i768!4f13.1!3m3!1m2!1s0x0%3A0x0!2z${firstStore.coordinates_array.lat}%2C${firstStore.coordinates_array.lng}!5e0!3m2!1sru!2sru!4v1234567890`,
      };
    }

    return {
      type: 'google',
      src: 'https://www.google.com/maps/embed?pb=!1m18!1m12!1m3!1d2245.4926492354165!2d37.61842315!3d55.75124425!2m3!1f0!2f0!3f0!3m2!1i1024!2i768!4f13.1!3m3!1m2!1s0x46b54a50b315e573%3A0xa886bf5a3d9b2e68!2z0JzQvtGB0LrQstCw!5e0!3m2!1sru!2sru!4v1234567890',
    };
  };

  const getRouteUrl = (store: Store) => {
    if (store.coordinates_array) {
      return `https://www.google.com/maps/dir/?api=1&destination=${store.coordinates_array.lat},${store.coordinates_array.lng}`;
    }
    return `https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(store.address)}`;
  };

  return (
    <InfoPage title="Наши магазины" label="Магазины" description="Посетите наши салоны и выберите мебель вживую">
      <div>
        {/* Filter */}
        <div className="flex items-center justify-between mb-8 flex-wrap gap-4">
          {stores.data && <p className="text-14 text-ink-secondary">Найдено магазинов: {filteredStores.length}</p>}
          <div className="flex items-center gap-3">
            <label htmlFor="store-city" className="text-14 text-ink-secondary">Город</label>
            <select id="store-city" value={selectedCity}
              onChange={(event) => setSelectedCity(event.target.value)}
              className="max-w-full rounded-btn border border-surface-border bg-surface px-4 py-2"
            >
              <option value="">Все города</option>
              {cities.data?.cities.map((city) => <option key={city} value={city}>{city}</option>)}
            </select>
          </div>
        </div>

        {(stores.error || cities.error) && (
          <EmptyState title={stores.error ? 'Не удалось загрузить магазины' : 'Не удалось загрузить города'}
            action={
              <Button shape="rounded" isLoading={stores.isValidating || cities.isValidating}
                onClick={() => {
                  if (stores.error) void stores.mutate();
                  if (cities.error) void cities.mutate();
                }}>
                Попробовать снова
              </Button>
            }
          />
        )}
        {!stores.error && !stores.data && <p role="status" className="text-14 text-ink-secondary">Загрузка магазинов…</p>}
        {shareMessage && <p role="status" className="mb-4 text-14 text-ink-secondary">{shareMessage}</p>}
        {/* Map */}
        {filteredStores.length > 0 &&
          (() => {
            const mapContent = getMapContent();
            if (!mapContent) return null;

            return (
              <div className="bg-surface-grey rounded-2xl overflow-hidden mb-12 h-96 max-vsm:h-64">
                <iframe title="Магазины на карте" src={mapContent.src} width="100%" height="100%"
                  style={{ border: 0 }} allowFullScreen loading="lazy"
                />
              </div>
            );
          })()}

        {/* Stores Grid */}
        {!stores.error && stores.data && filteredStores.length === 0 && (
          <EmptyState title="Магазины не найдены" hint="В выбранном городе пока нет магазинов" />
        )}
        {filteredStores.length > 0 && (
          <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-8">
            {filteredStores.map((store) => (
              <div
                key={store.id}
                className="bg-white border border-surface-border rounded-card overflow-hidden hover:shadow-lg transition-shadow"
              >
                <div className="h-48 overflow-hidden bg-surface-grey">
                  {store.image ? (
                    <img
                      src={store.image}
                      alt={store.name}
                      className="w-full h-full object-cover object-top"
                    />
                  ) : (
                    <div className="w-full h-full flex items-center justify-center text-gray-400">
                      <StoreIcon className="size-[1em] text-6xl" />
                    </div>
                  )}
                </div>
                <div className="p-6">
                  <h3 className="text-xl font-bold mb-2">{store.name}</h3>
                  <p className="text-ink-secondary mb-4">{store.city}</p>

                  <div className="space-y-3 mb-6">
                    <div className="flex items-start gap-3">
                      <div className="w-6 h-6 flex items-center justify-center flex-shrink-0">
                        <MapPin className="size-[1em] text-brand-green" />
                      </div>
                      <p className="text-ink">{store.address}</p>
                    </div>
                    <div className="flex items-start gap-3">
                      <div className="w-6 h-6 flex items-center justify-center flex-shrink-0">
                        <Phone className="size-[1em] text-brand-green" />
                      </div>
                      <a
                        href={`tel:${store.phone.replace(/[^+\d]/g, '')}`}
                        className="text-ink hover:text-brand-green"
                      >
                        {store.phone}
                      </a>
                    </div>
                    {store.hours && (
                      <div className="flex items-start gap-3">
                        <div className="w-6 h-6 flex items-center justify-center flex-shrink-0">
                          <Clock className="size-[1em] text-brand-green" />
                        </div>
                        <p className="text-ink">{store.hours}</p>
                      </div>
                    )}
                  </div>

                  <div className="flex gap-3">
                    <Button href={getRouteUrl(store)} target="_blank" rel="noopener noreferrer"
                      size="sm" shape="rounded" className="flex-1">
                      Построить маршрут
                    </Button>
                    <Button variant="outline" size="sm" shape="rounded" className="!px-3"
                      aria-label={`Скопировать ссылку: ${store.name}`}
                      onClick={async () => {
                        try {
                          await navigator.clipboard.writeText(window.location.href);
                          setShareMessage('Ссылка скопирована.');
                        } catch {
                          setShareMessage('Не удалось скопировать ссылку.');
                        }
                      }}>
                      <Share2 className="size-5" aria-hidden />
                    </Button>
                  </div>
                </div>
              </div>
            ))}
          </div>
        )}

        {/* Benefits */}
        <div className="mt-16 grid grid-cols-1 md:grid-cols-3 gap-8">
          <div className="text-center p-8 bg-red-50 rounded-2xl">
            <div className="w-16 h-16 bg-red-600 rounded-full flex items-center justify-center mx-auto mb-4">
              <Eye className="size-[1em] text-3xl text-white" />
            </div>
            <h3 className="text-xl font-bold mb-2">Посмотрите вживую</h3>
            <p className="text-ink-secondary">
              Оцените качество материалов и удобство мебели в наших салонах
            </p>
          </div>
          <div className="text-center p-8 bg-yellow-50 rounded-2xl">
            <div className="w-16 h-16 bg-yellow-600 rounded-full flex items-center justify-center mx-auto mb-4">
              <Smile className="size-[1em] text-3xl text-white" />
            </div>
            <h3 className="text-xl font-bold mb-2">Консультация</h3>
            <p className="text-ink-secondary">
              Наши специалисты помогут подобрать идеальную мебель для вас
            </p>
          </div>
          <div className="text-center p-8 bg-green-50 rounded-2xl">
            <div className="w-16 h-16 bg-green-600 rounded-full flex items-center justify-center mx-auto mb-4">
              <Gift className="size-[1em] text-3xl text-white" />
            </div>
            <h3 className="text-xl font-bold mb-2">Специальные предложения</h3>
            <p className="text-ink-secondary">Эксклюзивные скидки для посетителей салонов</p>
          </div>
        </div>
      </div>
    </InfoPage>
  );
}
