import { buildTitle } from '../constants/seo';
import type { SeoMeta } from './api';

/** Active public information routes. No draft, old-host redirect guess, or archive in indexable set. */
const pages = {
  '/about': ['О компании','Информация о компании и магазинах.'],
  '/contacts': ['Контакты','Контакты интернет-магазина Светофор-Мебель. Адреса магазинов, телефоны, режим работы.'],
  '/stores': ['Магазины','Адреса и контакты магазинов Светофор-Мебель.'],
  '/rental': ['Аренда торговых помещений','Рассмотрим предложения площадей для размещения магазинов.'],
  '/careers': ['Вакансии','Работа в компании «Светофор мебели».'],
  '/suppliers': ['Поставщикам','Сотрудничество с производителями и поставщиками мебели.'],
  '/requisites': ['Реквизиты','Реквизиты продавца интернет-магазина Светофор-Мебель.'],
  '/delivery': ['Доставка и сборка','Расчёт доставки, подъёма и сборки мебели при оформлении заказа.'],
  '/pickup': ['Самовывоз','Условия самовывоза мебели и точки получения заказа.'],
  '/payment': ['Оплата','Доступные способы оплаты заказов в интернет-магазине.'],
  '/returns': ['Возврат товара','Как отменить заказ и вернуть товар, купленный в интернет-магазине Светофор Мебели.'],
  '/guarantee': ['Гарантия','Информация о гарантии и обращениях по недостаткам товара.'],
  '/documents': ['Документы','Документы интернет-магазина Светофор-Мебель.'],
  '/privacy': ['Политика конфиденциальности','Политика в отношении обработки персональных данных при использовании сайта и оформлении заказов.'],
  '/oferta': ['Публичная оферта','Договор розничной купли-продажи товаров дистанционным способом. Условия заказа, оплаты и доставки.'],
  '/cookies': ['Cookie-файлы','Информация об использовании cookie-файлов на сайте и целях их обработки.'],
} as const;
export const PUBLIC_INFO_PATHS = Object.keys(pages);
const legal = new Set(['/privacy','/oferta','/cookies']);

export function infoPageSeo(path: string): SeoMeta | null {
  const normalized=path.replace(/\/$/,'');
  if (/^\/documents\/versions(?:\/|$)/.test(normalized)) {
    return {title:buildTitle('Архив документа'),description:null,image:null,robots:'noindex, follow',open_graph_title:buildTitle('Архив документа'),locale:'ru_RU'};
  }
  if (!Object.prototype.hasOwnProperty.call(pages,normalized)) return null;
  const [name,description] = pages[normalized as keyof typeof pages];
  const title=legal.has(normalized)?name:buildTitle(name);
  return {title,description,image:legal.has(normalized)?null:'/logo.png',robots:'index, follow',open_graph_title:title,locale:'ru_RU'};
}
