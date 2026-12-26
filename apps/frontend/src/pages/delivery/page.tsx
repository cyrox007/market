import { Truck, PackageCheck, Wrench } from 'lucide-react';
import InfoPage from '../../components/layout/InfoPage';
import { usePageSeo } from '../../hooks/usePageSeo';
import { buildTitle } from '../../constants/seo';
import {
  ServiceCard,
  ServiceCheckout,
  ServiceFooter,
  ServiceGrid,
  ServiceNotice,
  ServiceRegion,
  ServiceSection,
} from '../services/ServiceInfo';

export default function Delivery() {
  usePageSeo({
    title: buildTitle('Доставка и сборка'),
    description: 'Расчёт доставки, подъёма и сборки мебели при оформлении заказа.',
    image: '/logo.png',
    robots: 'index, follow',
    open_graph_title: buildTitle('Доставка и сборка'),
    locale: 'ru_RU',
  });

  return (
    <InfoPage
      title="Доставка и сборка"
      label="Доставка"
      description="Узнайте, как получить заказ и выбрать дополнительные услуги."
    >
      <div className="space-y-8">
        <ServiceRegion />
        <ServiceCheckout>
          Стоимость и сроки рассчитываются после выбора товаров и точного адреса доставки. Расчёт в
          корзине учитывает доступные склады, состав заказа и выбранные услуги.
        </ServiceCheckout>
        <ServiceSection title="Доставка и дополнительные услуги">
          <ServiceGrid>
            <ServiceCard icon={Truck} title="Доставка">
              Введите адрес при оформлении заказа. Сайт проверит доступность доставки и рассчитает
              стоимость и сроки для выбранных товаров.
            </ServiceCard>
            <ServiceCard icon={PackageCheck} title="Подъём и занос">
              Доступные варианты подъёма отображаются в разделе дополнительных услуг при оформлении.
              Если требуется, укажите этаж. Стоимость учитывается в расчёте.
            </ServiceCard>
            <ServiceCard icon={Wrench} title="Сборка">
              Возможность и стоимость сборки определяются для конкретных товаров. Если сборка
              обязательна или доступна, это будет указано при оформлении.
            </ServiceCard>
          </ServiceGrid>
        </ServiceSection>
        <ServiceSection title="Подготовка к получению">
          <ServiceNotice>
            Заранее проверьте размеры дверей и свободное место для прохода и установки мебели.
            Согласуйте с менеджером особенности подъезда, подъёма и установки. Не включённые в
            расчёт услуги уточняйте отдельно до их оказания.
          </ServiceNotice>
        </ServiceSection>
        <ServiceFooter path="/delivery" />
      </div>
    </InfoPage>
  );
}
