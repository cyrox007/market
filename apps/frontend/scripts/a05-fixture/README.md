# A05: локальный SSR-стенд для браузерных замеров

Соберите frontend штатными командами проекта (клиент и SSR). Стенд стартует реальный SSR на loopback и подставляет только синтетические HTTP-ответы; все маршруты браузера ограничены loopback и локально воспроизводимыми ответами для Google Fonts. Сборку приложения не меняет. Требуется Node.js 22.2+ (для CRC32 PNG) и Playwright/Core из тестовой среды. Если npm-версия не входит в эту рабочую копию, задайте абсолютный путь к её `index.mjs` через `PLAYWRIGHT_MODULE`. Для уже установленного Chromium задайте `A05_CHROME`, для Firefox — `ENGINE=firefox`, `PLAYWRIGHT_BROWSERS_PATH` и при необходимости отдельный доступный `TMPDIR`.

Из `apps/frontend` предварительно подготовьте проверенные копии файлов во временной папке:

```sh
out=$(mktemp -d)
mkdir -p "$out/fonts"
while IFS= read -r url; do
  curl -fsS --proto '=https' "$url" -o "$out/fonts/${url##*/}"
done <scripts/a05-fixture/font-urls.txt
(cd "$out/fonts" && sha256sum -c "$OLDPWD/scripts/a05-fixture/SHA256SUMS")
```

CSS сохранён из исходного архива измерений: Inter v21 и Onest v11, веса и диапазоны Unicode не подменены. Бинарные шрифты не входят в репозиторий.

```sh
export A05_OUTPUT="$out"
export SIZES=320x568,360x640,375x667,390x844,414x896,549x844,550x844,768x1024,769x1024,820x1180,979x900,980x900,1024x768,1239x900,1240x900,1280x600,1366x768,1440x900,1920x1080
FONT_MODE=fast WINDOW=600 node scripts/check-a05-browser.mjs current-fast
SIZES=390x844,1440x900 FONT_MODE=slow FONT_DELAY=700 WINDOW=920 node scripts/check-a05-browser.mjs current-slow
SIZES=390x844,1440x900 FONT_MODE=blocked node scripts/check-a05-browser.mjs current-blocked
SIZES=390x844,1440x900 PRODUCT_CONTRACT=1 REGION_MODE=locality API_DELAY=300 node scripts/check-a05-browser.mjs current-product
SIZES=390x844,1440x900 PRODUCT_CONTRACT=1 PAGES=regular REGION_MODE=interactive API_DELAY=300 CART_PROBE=1 node scripts/check-a05-browser.mjs current-product-interaction
SIZES=320x568,390x844,1440x900 PRODUCT_CONTRACT=1 PAGES=regular REGION_MODE=interactive CART_PROBE=1 QUANTITY_PROBE=1 node scripts/check-a05-browser.mjs current-product-quantity
```

Для отдельной проверки восстановления авторизации используйте `SESSION_COOKIE=1 PRODUCT_CONTRACT=1`: задаётся только синтетический cookie локального стенда.

Для сравнения с другой готовой сборкой задайте `A05_APP=/absolute/path/to/apps/frontend`; для параллельного запуска выберите уникальный `A05_API_PORT` (второй соседний порт используется SSR). `SHOTS=1` сохранит скриншоты; `TRACES=1` сохранит трассы Playwright (лучше ограничить число маршрутов и размеров). По умолчанию изображение представляет собой синтетический PNG, для сопоставления с прежними числовыми измерениями можно задать `A05_IMAGE_FIXTURE` на исходный fixture.jpg из архива, одинаковый для всех кандидатов. JSON хранит CLS/LCP/FCP, следы движения, HTTP шрифтов, FontFaceSet и, для Chromium, фактическое семейство и количество отрисованных глифов CDP. Firefox не сообщает метрику CLS в данной среде, отсутствие метрики не равно нулю. Абсолютные времена не являются порогом CI и не представляют production.
