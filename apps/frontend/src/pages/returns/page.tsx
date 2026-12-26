import { Link } from 'react-router-dom';
import { PackageCheck, ShoppingBag, PackageX, ShieldCheck, FileText, Truck, Clock, type LucideIcon } from 'lucide-react';
import InfoPage from '../../components/layout/InfoPage';
import Button from '../../components/ui/primitives/Button';
import ClaimsContact from '../../components/support/ClaimsContact';
import type { ServiceTopic } from '../../components/support/service-topics';
import { SupportTopicAction } from '../../components/support/SupportLauncher';
import { usePageSeo } from '../../hooks/usePageSeo';
import { buildTitle } from '../../constants/seo';

const linkClass = 'underline underline-offset-2 hover:text-brand-green';
const cardClass = 'min-w-0 rounded-card border border-surface-border bg-surface p-6 max-vsm:p-4';
const headingClass = 'font-display text-24 font-semibold max-vsm:text-20';
const scenarios: { icon: LucideIcon; title: string; text: string; topic: ServiceTopic }[] = [
  { icon: Clock, title: 'Хочу отменить заказ', text: 'Товар ещё не получен или нужно уточнить состояние отмены.', topic: 'cancel-order' },
  { icon: ShoppingBag, title: 'Хочу вернуть качественный товар', text: 'Товар не подошёл, сохранены товарный вид и потребительские свойства.', topic: 'quality-return' },
  { icon: PackageX, title: 'Получил повреждённую мебель', text: 'Опишите повреждение и обстоятельства получения заказа.', topic: 'damaged-item' },
  { icon: PackageCheck, title: 'Обнаружил недокомплект', text: 'Укажите, какие детали или позиции из заказа отсутствуют.', topic: 'missing-parts' },
  { icon: ShieldCheck, title: 'Обнаружил недостаток товара', text: 'Расскажите о недостатке и вашем требовании.', topic: 'manufacturing-defect' },
  { icon: FileText, title: 'Хочу обратиться по гарантии', text: 'Уточним условия для конкретного товара и производителя.', topic: 'warranty' },
];

export default function Returns() {
  usePageSeo({
    title: buildTitle('Возврат товара'),
    description: 'Как отменить заказ и вернуть товар, купленный в интернет-магазине Светофор Мебели.',
    image: '/logo.png',
    robots: 'index, follow',
    open_graph_title: buildTitle('Возврат товара'),
    locale: 'ru_RU',
  });

  return (
    <InfoPage title="Возврат товара" description="Порядок возврата зависит от способа покупки и состояния товара. Выберите свою ситуацию.">
      <div className="space-y-8 text-ink">
        <section className="grid items-center gap-4 rounded-card bg-surface-grey p-6 md:grid-cols-[minmax(0,1fr)_auto] max-vsm:p-4" aria-labelledby="return-term">
          <div className="min-w-0">
            <h2 id="return-term" className={headingClass}>30 дней на возврат качественного товара</h2>
            <p className="mt-2 text-16 leading-relaxed text-ink-secondary">Для дистанционных покупок действует дополнительный срок возврата, установленный магазином. Он не ограничивает права покупателя по закону. Возврат интернет-заказа организует центральная служба.</p>
          </div>
          <SupportTopicAction topic="quality-return" className="max-vsm:w-full">Обратиться по возврату</SupportTopicAction>
        </section>

        <section className="space-y-4" aria-labelledby="return-scenarios">
          <h2 id="return-scenarios" className={headingClass}>Выберите ситуацию</h2>
          <div className="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-3">
            {scenarios.map(({ icon: Icon, title, text, topic }) => (
              <article key={topic} className={cardClass + ' flex flex-col gap-3'}>
                <Icon className="size-8 text-brand-green" aria-hidden="true" />
                <h3 className="text-18 font-semibold">{title}</h3>
                <p className="flex-1 text-14 leading-relaxed text-ink-secondary">{text}</p>
                <SupportTopicAction inline topic={topic} label={'Открыть обращение: ' + title} className="text-left font-medium text-brand-green underline-offset-2 hover:underline focus-visible:underline">Открыть обращение <span aria-hidden="true">→</span></SupportTopicAction>
              </article>
            ))}
          </div>
        </section>

        <section className="grid grid-cols-1 gap-4 md:grid-cols-2" aria-label="Условия возврата">
          <article className={cardClass + ' space-y-3'}>
            <h2 className={headingClass}>Если заказ ещё не получен</h2>
            <p>От товара, заказанного на сайте, можно отказаться в любое время до его передачи. Откройте заказ в разделе <Link to="/orders" className={linkClass}>«Мои заказы»</Link>.</p>
            <p>Если доступна кнопка «Отменить заказ», воспользуйтесь ей. Если доступна кнопка «Подать заявку на отмену», отправьте заявку менеджеру. Если этих кнопок нет или заказ оформлен без входа, <SupportTopicAction inline topic="cancel-order" className={linkClass}>свяжитесь с менеджером</SupportTopicAction>.</p>
            <p>Если заказ уже оплачен, статус возврата появится в карточке заказа после регистрации возврата. Зачисление может занять дополнительное время.</p>
          </article>
          <article className={cardClass + ' space-y-3'}>
            <h2 className={headingClass}>Если товар надлежащего качества</h2>
            <p>Товар, купленный дистанционно, можно вернуть в течение 30 дней с момента получения, если сохранены его товарный вид и потребительские свойства. Это дополнительное условие магазина; по закону срок отказа после передачи составляет не менее семи дней.</p>
            <p>Если при доставке не предоставили предусмотренную законом информацию о порядке и сроках возврата, срок составляет три месяца с момента получения.</p>
            <p>Исключение по закону относится к товару надлежащего качества с индивидуально определёнными свойствами, которым может пользоваться исключительно заказавший его покупатель. Сам по себе комплект мебели или выбор стандартного цвета не означает отказа в дистанционном возврате.</p>
          </article>
          <article className={cardClass + ' space-y-3'}>
            <h2 className={headingClass}>Если обнаружили недостаток</h2>
            <p>Сообщите номер заказа и опишите недостаток. Фотографии и документы помогут рассмотреть обращение, если они у вас есть.</p>
            <p>Вы можете предъявить предусмотренное законом требование, в том числе о ремонте, замене, уменьшении цены или возврате денег. Доставку крупногабаритного товара и товара весом более 5 кг с недостатком организует продавец за свой счёт.</p>
            <p>30-дневный дополнительный срок качественного возврата не ограничивает права при недостатке. Подробнее в разделе <Link className={linkClass} to="/guarantee">«Гарантия»</Link>.</p>
          </article>
          <article className={cardClass + ' space-y-3'}>
            <h2 className={headingClass}>Как вернуть полученный товар</h2>
            <p>Обратитесь в центральную службу, сообщите номер заказа, товар и ваше требование. Подготовьте чек или иное подтверждение покупки, если оно есть.</p>
            <p>Уточните способ передачи и адрес приёма. Возможен дистанционный возврат через перевозчика или организацию связи, позволяющий проверить состояние возвращённого товара. Не нужно обращаться лично в любой региональный салон.</p>
            <p>При возврате товара надлежащего качества из суммы возврата могут вычесть расходы продавца на доставку возвращённого товара от покупателя.</p>
            <p>Деньги возвращаются не позднее 10 календарных дней со дня предъявления соответствующего требования о возврате оплаты. Условия покупки описаны в <Link to="/oferta" className={linkClass}>публичной оферте</Link>.</p>
          </article>
        </section>

        <ClaimsContact />
        <nav className="flex flex-wrap gap-3 border-t border-surface-border pt-5" aria-label="Полезные разделы">
          <Button size="sm" variant="outline" to="/guarantee">Гарантия</Button>
          <Button size="sm" variant="outline" to="/documents">Документы</Button>
          <Button size="sm" variant="outline" to="/delivery" leftIcon={<Truck size={18} aria-hidden="true" />}>Доставка и сборка</Button>
        </nav>
      </div>
    </InfoPage>
  );
}
