import { useMemo } from 'react';
import { Link } from 'react-router-dom';
import LegalContactDetails from '../../components/legal/LegalContactDetails';
import LegalPageTemplate from '../../components/legal/LegalPageTemplate';
import { usePageSeo } from '../../hooks/usePageSeo';
import type { SeoMeta } from '../../lib/api';

export default function CookiesPage() {
  const seo: SeoMeta = useMemo(
    () => ({
      title: 'Cookie-файлы',
      description: 'Информация об использовании cookie-файлов на сайте и целях их обработки.',
      image: null,
      canonical_url: null,
      robots: 'index, follow',
      open_graph_title: 'Cookie-файлы',
      locale: 'ru_RU',
    }),
    [],
  );
  usePageSeo(seo);

  return (
    <LegalPageTemplate
      title="Cookie-файлы"
      heroSubtitle="Как и зачем мы используем cookie"
      breadcrumbLabel="Cookie-файлы"
    >
      <h2>1. Технические cookie</h2>
      <p>Сайт использует cookie для работы сессии и защиты запросов к серверу.</p>
      <ul>
        <li><code>svetofor-mebeli-session</code> связывает запросы браузера с сессией сайта.</li>
        <li><code>XSRF-TOKEN</code> помогает защищать запросы от подделки.</li>
        <li><code>beget</code> запоминает прохождение проверки браузера на стороне хостинга.</li>
      </ul>

      <h2>2. Локальное хранилище браузера</h2>
      <p>
        Выбранный регион и населённый пункт, а также отметка об ознакомлении с уведомлением
        о cookie сохраняются в локальном хранилище браузера.
      </p>

      <h2>3. Управление данными сайта</h2>
      <p>
        Удалить cookie и данные сайта можно в настройках браузера. После очистки может
        потребоваться заново выбрать регион или войти в личный кабинет. Блокировка технических
        cookie может повлиять на работу сайта.
      </p>

      <LegalContactDetails heading="4. Контакты" />
      <p><Link to="/privacy">Политика конфиденциальности</Link></p>
    </LegalPageTemplate>
  );
}
