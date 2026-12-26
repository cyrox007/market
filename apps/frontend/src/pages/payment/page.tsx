import { Banknote, CreditCard, FileText } from 'lucide-react';
import useSWR from 'swr';
import InfoPage from '../../components/layout/InfoPage';
import { Button } from '../../components/ui/primitives';
import { useRegion } from '../../hooks/useRegion';
import { usePageSeo } from '../../hooks/usePageSeo';
import { buildTitle } from '../../constants/seo';
import { api, type PaymentMethod } from '../../lib/api';
import { isOnlineCardPaymentMethod } from '../../utils/paymentUtils';
import { selectable } from '../checkout/hooks/useWarehouseCheckout';
import {
  ServiceCard,
  ServiceCheckout,
  ServiceFooter,
  ServiceGrid,
  ServiceNotice,
  ServiceRegion,
  ServiceSection,
} from '../services/ServiceInfo';

function availableStorefrontPayments(methods: PaymentMethod[]) {
  // Same recognized methods and selectable policy as the checkout;
  // do not advertise "coming soon" or methods unsupported by this storefront.
  return methods.filter(
    (method) =>
      (method.code === 'cash' || isOnlineCardPaymentMethod(method.code)) &&
      selectable(method) &&
      method.availability !== 'coming_soon',
  );
}

export default function Payment() {
  const { region, locationReady } = useRegion();
  const methods = useSWR(
    locationReady && region?.id ? ['public-payment-methods', region.id] : null,
    () => api.paymentMethods.list({ region_id: region?.id }),
    { shouldRetryOnError: false },
  );
  const available = !methods.error ? availableStorefrontPayments(methods.data?.data ?? []) : [];

  usePageSeo({
    title: buildTitle('Оплата'),
    description: 'Доступные способы оплаты заказов в интернет-магазине.',
    image: '/logo.png',
    robots: 'index, follow',
    open_graph_title: buildTitle('Оплата'),
    locale: 'ru_RU',
  });

  return (
    <InfoPage
      title="Оплата"
      description="Способы и сумма оплаты подтверждаются при оформлении заказа."
    >
      <div className="space-y-8">
        <ServiceRegion />
        <ServiceCheckout>
          Окончательная сумма зависит от товаров, выбранного способа получения и услуг. Перед
          подтверждением заказа проверьте сумму и доступные способы оплаты.
        </ServiceCheckout>
        <ServiceSection title="Способы оплаты интернет-заказов">
          {!locationReady ? (
            <p role="status">Загрузка региона…</p>
          ) : !region?.id ? (
            <ServiceNotice>
              Способы оплаты для вашего региона пока не подтверждены. Выберите населённый пункт или
              уточните условия при оформлении.
            </ServiceNotice>
          ) : methods.error ? (
            <div role="alert" className="space-y-3">
              <ServiceNotice>
                Не удалось загрузить способы оплаты. Доступность не подтверждена.
              </ServiceNotice>
              <Button variant="outline" onClick={() => void methods.mutate()}>
                Повторить загрузку
              </Button>
            </div>
          ) : !methods.data ? (
            <p role="status">Загрузка способов оплаты…</p>
          ) : !available.length ? (
            <ServiceNotice>
              Нет опубликованных доступных способов оплаты для выбранного региона. Уточните условия
              у менеджера.
            </ServiceNotice>
          ) : (
            <ServiceGrid>
              {available.map((method) => (
                <ServiceCard
                  key={method.id}
                  icon={method.code === 'cash' ? Banknote : CreditCard}
                  title={method.code === 'cash' ? 'Наличными при получении' : method.name}
                >
                  {method.description ||
                    (method.code === 'cash'
                      ? 'Оплата при получении заказа.'
                      : 'Оплата через платёжную форму банка после оформления заказа.')}
                </ServiceCard>
              ))}
            </ServiceGrid>
          )}
        </ServiceSection>
        <ServiceSection title="Оплата и документы">
          <ServiceGrid>
            <ServiceCard icon={FileText} title="Документы о покупке">
              Сохраняйте документы об оплате и получении товара. При вопросах о чеке обратитесь к
              менеджеру с номером заказа.
            </ServiceCard>
            <ServiceCard icon={CreditCard} title="Безопасная оплата">
              Не перечисляйте деньги по неподтверждённым реквизитам. Пользуйтесь официальной формой
              оплаты, если выбранный способ предусматривает онлайн-оплату.
            </ServiceCard>
          </ServiceGrid>
          <ServiceNotice>
            Способы оплаты в розничном магазине могут отличаться. Уточняйте их непосредственно в
            выбранном магазине.
          </ServiceNotice>
        </ServiceSection>
        <ServiceFooter path="/payment" />
      </div>
    </InfoPage>
  );
}
