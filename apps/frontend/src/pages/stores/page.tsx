import { useContext, useState } from 'react';
import useSWR from 'swr';
import InfoPage from '../../components/layout/InfoPage';
import EmptyState from '../../components/catalog/EmptyState';
import { Button } from '../../components/ui/primitives';
import { api, type Store } from '../../lib/api';
import { usePageSeo } from '../../hooks/usePageSeo';
import { buildTitle } from '../../constants/seo';
import { RegionContext } from '../../contexts/region-context';
import { canonicalPhone } from '../../lib/public-contact';
import { INFO_BODY, INFO_CARD, InfoHelp, InfoRelated } from '../../components/info/InfoSections';
import { Clock, MapPin, Phone, Mail, Copy, Store as StoreIcon } from 'lucide-react';

type StoreListing = Store & {
  email?: string | null;
  opening_hours?:
    { day: number; is_closed: boolean; intervals: { opens: string; closes: string }[] }[] | null;
  pickup_enabled?: boolean;
  has_own_stock?: boolean;
};
const DAYS = ['Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб', 'Вс'];
function coordinates(store: Store) {
  const pair = store.coordinates_array;
  if (
    !pair ||
    !Number.isFinite(pair.lat) ||
    !Number.isFinite(pair.lng) ||
    Math.abs(pair.lat) > 90 ||
    Math.abs(pair.lng) > 180
  )
    return null;
  return `${pair.lat},${pair.lng}`;
}
function routeUrl(store: Store) {
  const point = coordinates(store);
  return point
    ? `https://www.google.com/maps/dir/?api=1&destination=${encodeURIComponent(point)}`
    : store.address?.trim()
      ? `https://www.google.com/maps/search/?api=1&query=${encodeURIComponent([store.city, store.address].filter(Boolean).join(', '))}`
      : null;
}
function hours(store: StoreListing) {
  const rows = [...(store.opening_hours ?? [])].sort((a, b) => a.day - b.day);
  return rows
    .filter(
      (row) =>
        Number.isInteger(row.day) &&
        row.day > 0 &&
        row.day <= 7 &&
        (row.is_closed || row.intervals?.length),
    )
    .map(
      (row) =>
        `${DAYS[row.day - 1]}: ${row.is_closed ? 'выходной' : row.intervals.map((i) => `${i.opens}–${i.closes}`).join(', ')}`,
    );
}
export default function Stores() {
  const locality = useContext(RegionContext)?.locality;
  const [selectedCity, setSelectedCity] = useState<string | null>(null);
  const [mapId, setMapId] = useState<number | null>(null);
  const [copyMessage, setCopyMessage] = useState('');
  // Use the canonical cities in StoreResource (physical-site city can differ from legacy Store.city).
  const stores = useSWR('/api/stores', () => api.stores.list({}), { shouldRetryOnError: false });
  const all = (stores.data?.data ?? []) as StoreListing[];
  const cities = Array.from(new Set(all.map((store) => store.city?.trim()).filter(Boolean))).sort(
    (a, b) => a.localeCompare(b, 'ru'),
  );
  const defaultCity =
    cities.find(
      (city) => city.toLocaleLowerCase('ru') === locality?.name?.trim().toLocaleLowerCase('ru'),
    ) ?? '';
  const city = selectedCity ?? defaultCity;
  const visible = all.filter((store) => !city || store.city?.trim() === city);
  const points = visible.filter((store) => coordinates(store));
  const mapStore = points.find((store) => store.id === mapId) ?? points[0];
  usePageSeo({
    title: buildTitle('Магазины'),
    description: 'Адреса и контакты магазинов Светофор-Мебель.',
    image: '/logo.png',
    robots: 'index, follow',
    open_graph_title: buildTitle('Магазины'),
    locale: 'ru_RU',
  });
  return (
    <InfoPage
      title="Наши магазины"
      label="Магазины"
      description="Выберите город, чтобы узнать адрес и график магазина."
    >
      <div className="space-y-6">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <p className="text-14 text-ink-secondary">
            {stores.data && `Найдено магазинов: ${visible.length}`}
          </p>
          <label
            className="flex min-w-0 flex-wrap items-center gap-3 text-14 font-medium"
            htmlFor="store-city"
          >
            Город
            <select
              id="store-city"
              value={city}
              onChange={(event) => {
                setSelectedCity(event.target.value);
                setMapId(null);
              }}
              className="max-w-full rounded-btn border border-surface-border bg-surface px-4 py-3"
            >
              <option value="">Все города</option>
              {cities.map((item) => (
                <option key={item}>{item}</option>
              ))}
            </select>
          </label>
        </div>
        {stores.error ? (
          <EmptyState
            title="Не удалось загрузить магазины"
            action={
              <Button isLoading={stores.isValidating} onClick={() => void stores.mutate()}>
                Попробовать снова
              </Button>
            }
          />
        ) : !stores.data ? (
          <p role="status" className={INFO_BODY}>
            Загрузка магазинов…
          </p>
        ) : visible.length === 0 ? (
          <EmptyState title="Магазины не найдены" hint="В выбранном городе пока нет магазинов" />
        ) : (
          <>
            {copyMessage && (
              <p role="status" className={INFO_BODY}>
                {copyMessage}
              </p>
            )}
            <div className="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-3">
              {visible.map((store) => {
                const phone = canonicalPhone(store.phone),
                  route = routeUrl(store),
                  timetable = hours(store),
                  address = [store.city, store.address].filter(Boolean).join(', ');
                return (
                  <article
                    key={store.id}
                    className={`${INFO_CARD} flex flex-col gap-4`}
                    id={`store-${store.id}`}
                  >
                    {store.image && (
                      <img
                        src={store.image_hd || store.image}
                        alt=""
                        loading="lazy"
                        className="aspect-video w-full rounded-btn object-cover"
                      />
                    )}
                    <div>
                      <StoreIcon className="mb-3 size-8 text-brand-green" aria-hidden />
                      <h2 className="text-18 font-semibold break-words">{store.name}</h2>
                      <p className={INFO_BODY}>{store.city}</p>
                    </div>
                    <div className="space-y-3 text-14 break-words">
                      <p className="flex items-start gap-2">
                        <MapPin className="size-5 shrink-0 text-brand-green" aria-hidden />
                        {store.address || 'Адрес уточняется'}
                      </p>
                      {phone && (
                        <a className="flex gap-2 hover:underline" href={`tel:${phone}`}>
                          <Phone className="size-5 shrink-0 text-brand-green" aria-hidden />
                          {store.phone}
                        </a>
                      )}
                      {store.email && /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(store.email) && (
                        <a
                          href={`mailto:${store.email}`}
                          className="flex min-w-0 gap-2 break-all hover:underline"
                        >
                          <Mail className="size-5 shrink-0 text-brand-green" aria-hidden />
                          {store.email}
                        </a>
                      )}
                      <div className="flex items-start gap-2">
                        <Clock className="size-5 shrink-0 text-brand-green" aria-hidden />
                        <div>
                          {timetable.length
                            ? timetable.map((row) => <p key={row}>{row}</p>)
                            : store.hours || 'График уточняется'}
                        </div>
                      </div>
                    </div>
                    {store.description && <p className={INFO_BODY}>{store.description}</p>}
                    <div className="flex flex-wrap gap-2">
                      {store.pickup_enabled && (
                        <span className="rounded-btn bg-surface-grey px-3 py-1 text-14">
                          Самовывоз по подтверждённому заказу
                        </span>
                      )}
                      {store.has_own_stock && (
                        <span className="rounded-btn bg-surface-grey px-3 py-1 text-14">
                          Есть собственный склад
                        </span>
                      )}
                    </div>
                    <div className="mt-auto flex flex-wrap gap-2">
                      {route && (
                        <Button href={route} target="_blank" rel="noopener noreferrer" size="sm">
                          Маршрут
                        </Button>
                      )}
                      {store.address?.trim() && (
                        <Button
                          variant="outline"
                          size="sm"
                          aria-label={`Скопировать адрес: ${store.name}`}
                          onClick={async () => {
                            try {
                              await navigator.clipboard.writeText(address);
                              setCopyMessage('Адрес скопирован.');
                            } catch {
                              setCopyMessage('Не удалось скопировать адрес.');
                            }
                          }}
                        >
                          <Copy size={16} aria-hidden />
                          Адрес
                        </Button>
                      )}
                      {coordinates(store) && (
                        <Button size="sm" variant="outline" onClick={() => setMapId(store.id)}>
                          На карте
                        </Button>
                      )}
                    </div>
                  </article>
                );
              })}
            </div>
            {mapStore && (
              <section className="space-y-3">
                <h2 className="font-display text-24 font-semibold">Расположение магазинов</h2>
                <label className="flex flex-wrap items-center gap-3" htmlFor="store-map-select">
                  Магазин на карте
                  <select
                    id="store-map-select"
                    value={mapStore.id}
                    onChange={(event) => setMapId(Number(event.target.value))}
                    className="max-w-full rounded-btn border border-surface-border px-4 py-3"
                  >
                    {points.map((store) => (
                      <option key={store.id} value={store.id}>
                        {store.name}
                      </option>
                    ))}
                  </select>
                </label>
                <iframe
                  title={`Магазин на карте: ${mapStore.name}`}
                  src={`https://maps.google.com/maps?q=${encodeURIComponent(coordinates(mapStore)!)}&z=15&output=embed`}
                  loading="lazy"
                  className="h-96 w-full rounded-card border-0 max-vsm:h-64"
                  referrerPolicy="no-referrer"
                />
              </section>
            )}
          </>
        )}
        <InfoHelp />
        <InfoRelated
          links={[
            { label: 'Контакты', to: '/contacts' },
            { label: 'Самовывоз', to: '/pickup' },
            { label: 'Доставка и сборка', to: '/delivery' },
          ]}
        />
      </div>
    </InfoPage>
  );
}
