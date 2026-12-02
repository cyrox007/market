import { Link } from 'react-router-dom';
import { FOOTER_CONTACTS } from '../../components/layout/Footer/lib/links';
import { usePageSeo } from '../../hooks/usePageSeo';
import { buildTitle } from '../../constants/seo';

const linkClass = 'underline underline-offset-2 hover:text-brand-green';

export default function Returns() {
  usePageSeo({
    title: buildTitle('Возврат товара'),
    description: 'Как отменить заказ и вернуть товар, купленный в интернет-магазине Светофор Мебели.',
    image: '/logo.png',
    robots: 'index, follow',
    open_graph_title: buildTitle('Возврат товара'),
    locale: 'ru_RU',
  });

  const { phone, email } = FOOTER_CONTACTS;

  return (
    <main className="mx-auto max-w-4xl px-4 py-10 md:py-16">
      <Link to="/" className={linkClass}>Главная</Link>
      <h1 className="mt-5 text-3xl font-bold md:text-5xl">Возврат товара</h1>

      <div className="mt-8 space-y-8 text-ink">
        <section>
          <h2 className="mb-3 text-2xl font-semibold">Если заказ ещё не получен</h2>
          <p>
            От товара, заказанного на сайте, можно отказаться в любое время до его передачи.
            Откройте заказ в разделе <Link to="/orders" className={linkClass}>«Мои заказы»</Link>.
            Если доступна кнопка «Отменить заказ», воспользуйтесь ей. Если доступна кнопка
            «Подать заявку на отмену», отправьте заявку менеджеру. Если этих кнопок нет,
            свяжитесь с нами.
          </p>
          <p className="mt-3">
            Если заказ уже оплачен, статус возврата появится в карточке заказа после регистрации
            возврата. Зачисление может занять дополнительное время.
          </p>
        </section>

        <section>
          <h2 className="mb-3 text-2xl font-semibold">Если товар надлежащего качества</h2>
          <p>
            Товар, купленный на сайте, можно вернуть в течение 14 дней с момента получения,
            если сохранены его товарный вид и потребительские свойства. Если при доставке вам
            не предоставили письменную информацию о порядке и сроках возврата, срок составляет
            три месяца с момента получения.
          </p>
          <p className="mt-3">
            Возврат товара надлежащего качества с индивидуально определёнными свойствами
            возможен, если им может пользоваться другой покупатель. Если товар подходит
            исключительно заказавшему его покупателю, отказаться от него на этом основании нельзя.
          </p>
        </section>

        <section>
          <h2 className="mb-3 text-2xl font-semibold">Если обнаружили недостаток</h2>
          <p>
            Сообщите номер заказа и опишите недостаток. Если удобно, приложите фотографии.
            Вы можете предъявить предусмотренное законом требование, в том числе о ремонте,
            замене, уменьшении цены или возврате денег. Доставку крупногабаритного товара
            и товара весом более 5 кг с недостатком организует продавец за свой счёт.
          </p>
        </section>

        <section>
          <h2 className="mb-3 text-2xl font-semibold">Как вернуть полученный товар</h2>
          <p>
            Напишите на <a className={linkClass} href={'mailto:' + email}>{email}</a> или
            позвоните по номеру <a className={linkClass} href={'tel:+' + phone.replace(/^8/, '7').replace(/\D/g, '')}>{phone}</a>.
            Укажите номер заказа, товар и ваше требование. Подготовьте чек или иное
            подтверждение покупки, если оно есть.
          </p>
          <p className="mt-3">
            Уточните адрес приёма и способ передачи товара. Актуальные телефоны и адреса
            указаны в разделе <Link to="/stores" className={linkClass}>«Магазины»</Link>.
            При возврате товара надлежащего качества из суммы возврата могут вычесть расходы
            продавца на доставку возвращённого товара от покупателя.
          </p>
          <p className="mt-3">
            Деньги возвращаются не позднее 10 календарных дней со дня предъявления требования
            о возврате оплаты. Условия покупки описаны в <Link to="/oferta" className={linkClass}>публичной оферте</Link>.
          </p>
        </section>
      </div>
    </main>
  );
}
