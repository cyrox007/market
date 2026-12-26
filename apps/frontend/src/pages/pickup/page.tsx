import { Clock, MapPin, PackageCheck, Store as StoreIcon } from 'lucide-react';
import useSWR from 'swr';
import InfoPage from '../../components/layout/InfoPage';
import { Button } from '../../components/ui/primitives';
import { useRegion } from '../../hooks/useRegion';
import { usePageSeo } from '../../hooks/usePageSeo';
import { buildTitle } from '../../constants/seo';
import { api, type Store, type CustomerLocality } from '../../lib/api';
import {
  ServiceCard,
  ServiceCheckout,
  ServiceFooter,
  ServiceGrid,
  ServiceNotice,
  ServiceRegion,
  ServiceSection,
} from '../services/ServiceInfo';

// StoreResource publishes the canonical locality and PickupReadiness result.
// A matching city name alone is not evidence that the store is in that locality.
type PublicPickupStore = Store & {
  pickup_enabled?: boolean;
  locality?: { externalId?: string; source?: string } | null;
};
function confirmedPickupStores(stores: Store[], locality: CustomerLocality): PublicPickupStore[] {
  return (stores as PublicPickupStore[]).filter(
    (store) =>
      store.pickup_enabled === true &&
      !!store.address?.trim() &&
      store.locality?.externalId === locality.externalId &&
      store.locality?.source === locality.source,
  );
}

export default function Pickup() {
  const { locality, locationReady } = useRegion();
  const stores = useSWR(
    locationReady && locality
      ? ['public-pickup-stores', locality.source, locality.externalId]
      : null,
    () => api.stores.list(),
    { shouldRetryOnError: false },
  );
  const points =
    locality && !stores.error ? confirmedPickupStores(stores.data?.data ?? [], locality) : [];

  usePageSeo({
    title: buildTitle('Самовывоз'),
    description: 'Условия самовывоза мебели и точки получения заказа.',
    image: '/logo.png',
    robots: 'index, follow',
    open_graph_title: buildTitle('Самовывоз'),
    locale: 'ru_RU',
  });

  return (
    <InfoPage title="Самовывоз" description="Получение заказа в согласованной точке выдачи.">
      <div className="space-y-8">
        <ServiceRegion />
        <ServiceCheckout>
          Выберите самовывоз при оформлении. Система проверит наличие всех выбранных товаров и
          доступные точки выдачи, покажет адрес и готовность заказа.
        </ServiceCheckout>
        <ServiceSection title="Точки самовывоза в вашем населённом пункте">
          {!locationReady ? (
            <p role="status">Загрузка региона…</p>
          ) : !locality ? (
            <ServiceNotice>
              Выберите населённый пункт, чтобы увидеть подтверждённые точки самовывоза.
            </ServiceNotice>
          ) : stores.error ? (
            <div role="alert" className="space-y-3">
              <ServiceNotice>
                Не удалось загрузить точки самовывоза. Доступность не подтверждена.
              </ServiceNotice>
              <Button variant="outline" onClick={() => void stores.mutate()}>
                Повторить загрузку
              </Button>
            </div>
          ) : !stores.data ? (
            <p role="status">Загрузка точек самовывоза…</p>
          ) : !points.length ? (
            <ServiceNotice>
              В выбранном населённом пункте пока нет подтверждённых публичных точек. Варианты
              получения конкретного заказа, включая другие склады, проверяются при оформлении.
            </ServiceNotice>
          ) : (
            <ServiceGrid>
              {points.map((store) => (
                <ServiceCard key={store.id} icon={StoreIcon} title={store.name}>
                  <p className="flex gap-2">
                    <MapPin className="mt-1 size-4 shrink-0" aria-hidden />
                    {store.address}
                  </p>
                  {store.hours && (
                    <p className="mt-2 flex gap-2">
                      <Clock className="mt-1 size-4 shrink-0" aria-hidden />
                      {store.hours}
                    </p>
                  )}
                  <p className="mt-3 text-14">
                    Готовность конкретного заказа проверяется при оформлении.
                  </p>
                </ServiceCard>
              ))}
            </ServiceGrid>
          )}
        </ServiceSection>
        <ServiceSection title="Порядок получения">
          <ServiceGrid>
            <ServiceCard icon={StoreIcon} title="Выберите точку">
              Проверьте доступность точки для товаров вашего заказа.
            </ServiceCard>
            <ServiceCard icon={Clock} title="Дождитесь готовности">
              Забирайте заказ после подтверждения готовности к выдаче.
            </ServiceCard>
            <ServiceCard icon={PackageCheck} title="Получите заказ">
              Уточните необходимые документы, часы выдачи и срок хранения у менеджера.
            </ServiceCard>
          </ServiceGrid>
        </ServiceSection>
        <ServiceFooter path="/pickup" />
      </div>
    </InfoPage>
  );
}
