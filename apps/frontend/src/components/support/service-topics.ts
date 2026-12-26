/** Только известные темы сервисных страниц. Не принимаем произвольный
 * текст, идентификатор заказа или историю обращения из URL. */
export const SERVICE_TOPICS = {
  'cancel-order': 'Отмена заказа',
  'quality-return': 'Возврат товара надлежащего качества',
  'damaged-item': 'Получен повреждённый товар',
  'missing-parts': 'Недокомплект заказа',
  'manufacturing-defect': 'Недостаток товара',
  'warranty': 'Гарантийное обращение',
} as const;

export type ServiceTopic = keyof typeof SERVICE_TOPICS;

export function parseServiceTopic(value: string | null): ServiceTopic | null {
  return value && Object.prototype.hasOwnProperty.call(SERVICE_TOPICS, value)
    ? value as ServiceTopic : null;
}

export function supportTopicUrl(topic: ServiceTopic): string {
  return '/support?topic=' + topic;
}

/** Тема/номер служат удобным контекстом обычного обращения, не основанием
 * для авторизации, смены статуса или запуска финансовой операции. */
export function supportMessagePrefix(topic: ServiceTopic | null, orderNumber: string | null): string {
  if (!topic) return '';
  return 'Тема: ' + SERVICE_TOPICS[topic] + '\n' + (orderNumber ? 'Заказ №' + orderNumber + '\n' : '') + '\n';
}
