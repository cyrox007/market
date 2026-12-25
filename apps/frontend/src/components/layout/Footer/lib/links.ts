export interface FooterLink {
  label: string;
  to?: string;
}

export interface FooterColumn {
  title: string;
  links: FooterLink[];
}

/** Ссылка без `to` рисуется приглушённой и не кликается: маршрута под раздел ещё нет */
export const FOOTER_COLUMNS: FooterColumn[] = [
  {
    title: 'Компания',
    links: [
      { label: 'О компании', to: '/about' },
      { label: 'Магазины', to: '/stores' },
      { label: 'Контакты', to: '/contacts' },
      { label: 'Аренда', to: '/rental' },
      { label: 'Вакансии', to: '/careers' },
      { label: 'Поставщикам', to: '/suppliers' },
    ],
  },
  {
    title: 'Клиентам',
    links: [
      { label: 'Доставка и сборка', to: '/delivery' },
      { label: 'Самовывоз', to: '/pickup' },
      { label: 'Оплата', to: '/payment' },
      { label: 'Возврат товара', to: '/returns' },
      { label: 'Гарантия', to: '/guarantee' },
      { label: 'Акции', to: '/collections/sale' },
    ],
  },
  {
    title: 'Документы',
    links: [
      { label: 'Реквизиты', to: '/requisites' },
      { label: 'Документы', to: '/documents' },
      { label: 'Публичная оферта', to: '/oferta' },
      { label: 'Политика конфиденциальности', to: '/privacy' },
      { label: 'Согласие на обработку данных', to: '/consent' },
      { label: 'Обработка cookie-файлов', to: '/cookies' },
    ],
  },
];

export const FOOTER_CONTACTS = {
  phone: '8 (800) 222-85-86',
  email: 'info@svetofor-mebel.ru',
  hours: ['Пн–Пт 9:00–18:00'],
  vk: 'https://vk.com',
  whatsapp: 'https://wa.me/78002228586',
};
