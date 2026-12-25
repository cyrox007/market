import { Link } from 'react-router-dom';
import { ShieldCheck, FileText, HeartHandshake } from 'lucide-react';
import InfoPage from '../../components/layout/InfoPage';
import Button from '../../components/ui/primitives/Button';
import ClaimsContact from '../../components/support/ClaimsContact';
import { supportTopicUrl } from '../../components/support/service-topics';
import { usePageSeo } from '../../hooks/usePageSeo';
import { buildTitle } from '../../constants/seo';

const cardClass = 'min-w-0 rounded-card border border-surface-border bg-surface p-6 max-vsm:p-4';
const headingClass = 'font-display text-24 font-semibold max-vsm:text-20';

export default function Guarantee() {
  const title = buildTitle('Гарантия');
  usePageSeo({ title, description: 'Гарантийные условия и порядок обращения по качеству мебели.', image: '/logo.png', robots: 'index, follow', open_graph_title: title, locale: 'ru_RU' });
  return (
    <InfoPage title="Гарантия" description="Условия гарантии и обращение по качеству товара.">
      <div className="space-y-8 text-ink">
        <section className="grid items-center gap-4 rounded-card bg-surface-grey p-6 md:grid-cols-[minmax(0,1fr)_auto] max-vsm:p-4">
          <div className="min-w-0">
            <h2 className={headingClass}>Гарантийные условия для вашего заказа</h2>
            <p className="mt-2 text-16 leading-relaxed text-ink-secondary">Срок гарантии зависит от конкретного товара и изготовителя. Гарантийные условия не заменяют права покупателя, установленные законодательством.</p>
          </div>
          <Button to={supportTopicUrl('warranty')} size="sm" className="max-vsm:w-full">Обратиться по гарантии</Button>
        </section>
        <section className="space-y-4" aria-labelledby="guarantee-information">
          <h2 id="guarantee-information" className={headingClass}>Что важно знать</h2>
          <div className="grid grid-cols-1 gap-4 md:grid-cols-3">
            <article className={cardClass + ' space-y-3'}>
              <ShieldCheck className="size-8 text-brand-green" aria-hidden="true" />
              <h3 className="text-18 font-semibold">Гарантийный срок</h3>
              <p className="text-14 leading-relaxed text-ink-secondary">Уточните срок для конкретного товара в его характеристиках и документах изготовителя. Единого срока для всех изделий нет.</p>
            </article>
            <article className={cardClass + ' space-y-3'}>
              <FileText className="size-8 text-brand-green" aria-hidden="true" />
              <h3 className="text-18 font-semibold">Документы и эксплуатация</h3>
              <p className="text-14 leading-relaxed text-ink-secondary">Соблюдайте инструкцию по эксплуатации, при наличии сохраните сведения о покупке и гарантийные документы. Отсутствие чека само по себе не является основанием для отказа.</p>
              <Link to="/documents" className="font-medium text-brand-green hover:underline focus-visible:underline">Документы →</Link>
            </article>
            <article className={cardClass + ' space-y-3'}>
              <HeartHandshake className="size-8 text-brand-green" aria-hidden="true" />
              <h3 className="text-18 font-semibold">Гарантия на сборку</h3>
              <p className="text-14 leading-relaxed text-ink-secondary">Если проблема связана с оказанной услугой сборки, укажите её отдельно. Условия и сроки уточняются по документам конкретного заказа.</p>
            </article>
          </div>
        </section>
        <section className={cardClass + ' space-y-4'} aria-labelledby="guarantee-steps">
          <h2 id="guarantee-steps" className={headingClass}>Если обнаружили недостаток</h2>
          <ol className="list-decimal space-y-2 pl-5 leading-relaxed">
            <li>Опишите товар и недостаток, укажите номер заказа, если он известен. Фотографии и подтверждение покупки помогут при наличии; менеджер уточнит способ передачи материалов.</li>
            <li>Обратитесь в центральную службу. Можно обратиться без входа в аккаунт. Укажите своё требование: ремонт, замену, уменьшение цены или возврат денег в предусмотренных законом случаях.</li>
            <li>Менеджер уточнит дальнейшие действия и при необходимости организует проверку качества. Доставку крупногабаритного товара и товара весом более 5 кг с недостатком организует продавец за свой счёт.</li>
          </ol>
          <Button to={supportTopicUrl('manufacturing-defect')} size="sm">Обратиться по качеству</Button>
        </section>
        <ClaimsContact />
        <nav className="flex flex-wrap gap-3 border-t border-surface-border pt-5" aria-label="Полезные разделы">
          <Button size="sm" variant="outline" to="/returns">Возврат товара</Button>
          <Button size="sm" variant="outline" to="/documents">Документы</Button>
          <Button size="sm" variant="outline" to="/oferta">Публичная оферта</Button>
        </nav>
      </div>
    </InfoPage>
  );
}
