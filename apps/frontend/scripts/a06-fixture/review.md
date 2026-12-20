# Браузерная проверка замечаний A06

Скрипт `check-a06-review.mjs` построен на стенде A06 и запускает штатный SSR с синтетическим HTTP API (324 карточки, 27 страниц × 12). Отдельный Chromium. Внешние запросы заблокированы; файлы шрифтов локальные. Контрольная версия e216ce9a, дерево 266027e56084164d66a1491ae1eff7d53c8f3544.

Сборка в изолированном checkout: из apps/frontend с установленными зависимостями собрать `NODE_ENV=production npm run build:ssr`, затем `VITE_API_BASE_URL=http://127.0.0.1:19074/api/v1 node ../../node_modules/vite/bin/vite.js build --outDir dist/client --manifest` (обычный frontend build пишет клиентские файлы в каталог backend). Нужны Chrome headless-shell 159 и Playwright.

```bash
export A06_APP=/path/to/checkout/apps/frontend
export A06_OUTPUT=/path/to/evidence A06_SHA=<sha-or-tree>
export A05_CHROME=/path/to/chrome-headless-shell
export A05_FONTS_DIR=/path/to/market/fonts
export PLAYWRIGHT_MODULE=/path/to/playwright-core/index.mjs
A06_API_PORT=19431 MATRIX=range PAGES=19,20,21,25 TARGETS=first,middle,last node check-a06-review.mjs r01
A06_API_PORT=19433 MATRIX=geometry LATE=layout,api,facets DELAYS=300,750,1500,3000 node check-a06-review.mjs r04
A06_API_PORT=19435 MATRIX=forward LATE=layout,api DELAYS=300,750,1500,3000 node check-a06-review.mjs r05
A06_API_PORT=19437 MATRIX=bfcache node check-a06-review.mjs bfcache
```

Второй порт SSR = A06_API_PORT+1. VIEWPORT по умолчанию 1440x900, пример мобильного прогона VIEWPORT=390x844. SHOTS=1/TRACES=1 включают артефакты. Сценарий user-cancel добавляет реальное колесо браузера: USER_CANCEL=1.

- R01 использует штатный «Показать ещё» и истинный Back. В JSON записываются исходные/оставшиеся IDs и их порядок, выбранная карточка, координаты карточки до и после (прямоугольник всей карточки), параметры каждого возвратного API-запроса.
- R04 в варианте layout вставляет в **синтетический браузерный стенд** 200 px тестового пространства над сеткой ровно после одного из заданных интервалов. Это стресс обычного механизма восстановления и не утверждение, что шаблон production сам добавляет этот элемент. В вариантах API/facets даёт локальному SWR устареть и задерживает только реальный перехваченный запрос; пустой delayed означает, что повторного получения ресурса не было и конкретная задержка не была применена. Данные прогрева не подменяются.
- R05 использует настоящие Back и Forward после прокрутки карточки до 800 px (или до доступной высоты). Вариант API фиксирует отдельно события cold PDP и warm Forward; warm запрос, которого нет, не подменяется. Вариант layout имитирует краткий контент перед появлением полной карточки с помощью управляемой CSS-заглушки, отдельной от приложения. PDP статически импортирован; отдельный запрашиваемый чанк для него не найден.
- BFCache: Playwright запущен без стандартного Chromium-ключа, который отключает BFCache; переход идёт на фактически другой документ и origin. Условие подтверждения: тот же уникальный идентификатор документа и `pageshow.persisted === true`. Повторный network document load не называется срабатыванием BFCache.
- Точная геометрия пары сравнивается по |`before.targetY - after.targetY`|, null означает отсутствие якоря. Для Forward измеряется разность `scrollY` PDP. Сам JSON сохраняется как диагностическое наблюдение даже при отрицательном результате.
