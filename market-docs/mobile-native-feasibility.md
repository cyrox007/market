# #283 — технический прототип нативного клиента Market

Статус: изолированное исследование осуществимости, не мобильный релиз и не включение нового способа авторизации. База аудита develop `c287402cb67dc23859290ea0ed6a9318a3296a1a`. Продакшн, пользовательские данные, реальные токены, внешние push-провайдеры и магазины приложений не использовались.

## Фактический контракт API

| Сценарий | Результат аудита | Следствие |
| --- | --- | --- |
| `POST /api/v1/auth/login` | Возвращает `user`, открывает web-сессию (cookie), не выдаёт нативный access token | Не имитировать браузерную сессию в нативном клиенте и не переносить cookie в собственное хранилище |
| `GET /api/v1/auth/me`, настройки уведомлений, logout | Используют существующий web guard; logout завершает web-сессию | До пилота нужен единый явный контракт нативного входа, проверки сессии, выхода и отзыва |
| Заказы и уведомления | Общий API и существующее разграничение владельца; ID заказа сам по себе не даёт право доступа | Переиспользовать, не создавать новую модель заказов или уведомлений |
| Sanctum | Модель пользователя и миграция токенов существуют, но открытого нативного жизненного цикла нет | Сам факт наличия Sanctum не означает готовность auth; внутренний тестовый токен не является способом регистрации устройства |
| Push | Старый `push_notifications` не является подтверждённым согласием на доставку на устройство; нет проверенного нативного реестра устройств | Отдельный явный opt-in, отзыв, привязка устройства к проверенной сессии до #280 |

Тест `NativeClientFeasibilityTest` подтверждает текущий контракт на синтетических пользователях Laravel: вход, профиль, собственный заказ/уведомления, запрет доступа к чужим, выход и переключение аккаунта. Отдельная внутренняя фикстура подтверждает несовпадение жизненного цикла web и нативной сессии. Это тест границ API, а не новый способ входа. Runtime backend не изменён. Никаких запросов к реальному сайту.

## Стек и границы

Выбор: React Native + Expo (стабильный совместимый SDK, CNG), TypeScript, минимальный нативный экран. Expo 58.1.5, React Native 0.88.2, React 19.3.0; версии точно закреплены в `prototypes/mobile-market/package.json` и lockfile. Отдельный пакет вне workspace не меняет версии React/Vite действующей витрины. Общие бизнес-правила остаются на сервере; переносим дизайн-токены и типы после проверки, а не web-компоненты DOM. PWA и будущий нативный клиент независимы. Нет EAS-регистрации, автообновления через внешнего провайдера, регистрации реального устройства, OS push permission, production domain association, нового server API или хранения токенов.

Прототип запускает два синтетических аккаунта, показывает свой заказ и счётчик уведомлений, обрабатывает типизированные test-only deep links, демонстрирует выход и локальный opt-in/отзыв фиктивной регистрации. Данные и handle живут только в памяти; запросы реализованы локальным fixture API, без сетевого транспорта. Проверки включают смену пользователя, поздние ответы, отзыв согласия, недопустимые ссылки и чужой заказ. Ссылки не содержат сессию, персональные данные или параметры подтверждения; настоящий App Links/Universal Links потребует отдельной настройки и проверки домена и подписанного приложения. Проект не заявляет защищённый нативный вход только на основании mock.

## Следующий этап #280

1. Явно согласовать и реализовать защищённый нативный жизненный цикл существующей учётной записи: выдача ограниченной сессии, проверка, ротация/истечение, отзыв/выход, отказ без нарушения web guard; защищённое системное хранилище только после принятия контракта, никакого копирования web cookie.
2. Первый пилот: вход, профиль/настройки, собственные заказы (список и карточка), центр уведомлений и индикатор, переходы по типизированным ссылкам; гостевой сценарий остаётся на web. Выход, смена аккаунта и отзыв устройства не должны сохранять старые данные.
3. Реестр устройств/согласия, безопасная привязка и отзыв, idempotency/retry, общий событийный контур #275/#279. Не дублировать бизнес-логику и не включать маркетинг автоматически.
4. Реальные Android/iOS сборки, тестовые устройства и test-only доставка после согласования инфраструктуры и владельцем. Отдельный журнал фактических испытаний, не смешивать bundle, native compile, установку и доставку.

Оценка первого пилота после принятия архитектуры: 12–20 инженерных дней: жизненный цикл auth 3–5; UI и маршруты 3–4; устройство/согласие/интеграция доставки 3–5; регрессия, CI и физические испытания 3–6. Внешнее согласование, доступы, регистрация и модерация магазинов не включены. #280 зависит также от #279; публичный релиз #300 — отдельный этап после принятия #296. Каталог, корзина, оформление/оплата и полноценное мобильное приложение не входят в #283.

## Проверки и выпуск

Локальные команды (Node как в `package.json`): `npm ci`, `npm test`, `npm run typecheck`, `npm run bundle:android`, `npm run bundle:ios` в `prototypes/mobile-market`. JavaScript/Hermes export не равен APK/AAB или сборке Xcode. На текущем Linux-процессе проверено отсутствие Android SDK/Gradle/adb/emulator/KVM и полного JDK (есть только Java 21 JRE), нет Xcode/macOS; физический телефон и рабочий Windows-ПК владельца не используются. Локально не следует имитировать APK. Реальная установка, OS permissions, работа на реальном Android/iOS и реальная доставка push — отдельные, пока неподтверждённые проверки.

### Воспроизводимая Android CNG/компиляция синтетического APK

В существующем Expo SDK58.1.5/RN0.88.2 lockfile закреплены шаблон `expo/template.tgz`, Gradle wrapper 9.4.1, Android compile SDK37, target36, min24, build-tools37.0.0 и NDK27.1.12297006. Android permission INTERNET и POST_NOTIFICATIONS исключены из этого синтетического пакета (`test.market.nativeprototype`); локальная модель и fake push не требуют сети или реального разрешения. Auto-update отключён, backup отключён, действующий `market-prototype://` остаётся только тестовым deep link. Настоящие доменные ассоциации не настраиваются.

Проверенный локально способ CNG без SDK и внешних запросов в отдельном чистом checkout:

```bash
cd prototypes/mobile-market
npm ci
bash scripts/android-proof.sh --prebuild-only
```

Скрипт проверяет точные зависимости, генерирует native-каталог из локального tar файла установленного Expo, не меняет package/lock, проверяет generated Android manifest/applicationId/scheme/signing/updates/backup/permission removals. `MARKET_NATIVE_ANDROID_CNG_PASS` означает только успешную генерацию, **не APK**. Для реальной компиляции нужен полный JDK17 (совместимый с AGP9.2), Android SDK с указанными пакетами и заранее принятыми лицензиями оператором. В обычном GitHub Actions Ubuntu job добавлена отдельная compile-only проверка после существующих JS/unit проверок. Используются официальные SDK, Maven/Gradle зависимости, без EAS, production API, внешних push-провайдеров или магазинных аккаунтов.

```bash
# На выделенном Linux/Android SDK стенде с установленными pinned пакетами:
cd prototypes/mobile-market
npm ci
bash scripts/android-proof.sh
```

`assembleRelease` здесь означает **синтетический release-variant с embedded Hermes**, а не релиз магазина: используется только стандартная debug подпись из Expo-шаблона, ARM64 ABI. APK проверяется `aapt`, `apksigner`, сравнением SHA256 сертификата с локальным debug keystore, наличием реальных dex/native libs и embedded Hermes bytecode; дополнительно проверяются отсутствие INTERNET/POST_NOTIFICATIONS в результирующем APK и test package/scheme. Лишь после успешной проверки сохраняются `dist/native-proof/market-native-synthetic-arm64.apk` и `proof.json` с SHA256/размерами и exact Git SHA/tree. CI artifact хранится 3 дня; не включаются keystore, учётные данные или generated проект. `MARKET_NATIVE_ANDROID_APK_PASS` означает реальную компиляцию и проверку архива, **не установку, физический тест, реальный push или публичную сборку**. Ошибка инструментария/компиляции блокирует CI, а не заменяется export/заглушкой. Не выполнять `assembleDebug` как доказательство автономного бинарника: debug variant может рассчитывать на Metro.

### Оставшиеся проверки iOS и физического устройства

Нативный iOS compile требует macOS/Xcode/CocoaPods, отсутствующих в текущем облачном Linux. Обычная iOS JS bundle проверка сохранена. На отдельно согласованном macOS без магазинных подписей — CNG + симуляторный compile:

```bash
# Отдельный чистый checkout, каталог prototypes/mobile-market на macOS:
npm ci
EXPO_NO_TELEMETRY=1 CI=1 npm exec -- expo prebuild --platform ios --no-install
(cd ios && pod install)
(cd ios && xcodebuild -workspace MarketPrototype.xcworkspace -scheme MarketPrototype -configuration Debug -sdk iphonesimulator -destination 'generic/platform=iOS Simulator' CODE_SIGNING_ALLOWED=NO build)
```

Эти iOS команды не исполнялись, отсутствие поддерживаемой среды не выдаётся за PASS. ARM64 APK compile не доказывает запуск интерфейса на Android; установка и сценарии тестового входа A/B, выхода, внешнего test-only deep link, недоступного заказа и fake opt-in/revoke должны быть отдельно проведены на согласованном устройстве/симуляторе; фактическая регистрация устройства в push/provider и доставка не допускаются до принятого auth/consent контракта #280/#279 и разрешения владельца. #283 остаётся открытой до подтверждения реально требуемых испытаний. Ни Metro, ни симуляторная сборка не заменяют эти доказательства.

Перед фактической публикацией нужно проверить актуальные SDK/target API, подписи и права владельца, App Links/Universal Links, политику приватности/удаление аккаунта и данные в карточке приложения, тестовый аккаунт для проверки. Google Play требует target API по актуальному графику, Apple — сборку актуальными SDK/Xcode. Требования изменяются; следующий этап обязан сверить их повторно. Никаких соглашений, подписей или отправки сборок в магазины на этом шаге.

## Первичные источники

- [Expo SDK](https://docs.expo.dev/versions/latest/), [локальная нативная разработка](https://docs.expo.dev/guides/local-app-development/), [deep linking](https://docs.expo.dev/linking/into-your-app/), [сборка для распространения](https://docs.expo.dev/deploy/build-project/).
- [React Native: окружение](https://reactnative.dev/docs/set-up-your-environment).
- [Google Play: target API](https://support.google.com/googleplay/android-developer/answer/11926878?hl=en-US), [удаление аккаунта](https://support.google.com/googleplay/android-developer/answer/13327111?hl=en).
- [Apple: обязательные SDK](https://developer.apple.com/support/upcoming-requirements/requirement-20260428a/), [App Review](https://developer.apple.com/app-store/review/guidelines/), [удаление аккаунта](https://developer.apple.com/help/app-review/guideline-reference/5-1-1-account-deletion/).

### Android: отдельная проверка запуска на эмуляторе

Для проверки фактического запуска изолированного прототипа используется отдельный стандартный Linux runner GitHub Actions с аппаратным KVM и AOSP Android 16/API36 x86_64, без физического телефона владельца. Существующая ARM64 сборка не повторяется: из неизменных Expo/RN package/lock и CNG собирается только `x86_64` release-variant с embedded Hermes и синтетической debug-подписью. Перед установкой проверяются ABI/ELF, DEX, версия HBC99, подпись, SDK, пакет, test-only scheme и отсутствие INTERNET/POST_NOTIFICATIONS. Никаких production API, аккаунтов или реальных push.

`mobile-native-android-runtime.yml` подтверждает KVM и устанавливает только официальные пакеты SDK с предварительно принятыми лицензиями runner; при недоступности оборудования/образа завершает проверку ошибкой. APK устанавливается на выделенное виртуальное устройство в авиарежиме; UI проверяется через штатный ADB, Android UI Automator, активную Activity, PID, настоящие скриншоты и XML. Проверяем начальный экран, тёплую и холодную ссылку, некорректную ссылку, тестовый вход A/B, собственный и недоступный заказ, выход и отсутствие данных предыдущего аккаунта. `runtime-proof.json` создаётся только после всех проверок. Скриншоты, XML, APK и SHA сохраняются как временный CI artifact. Эмулятор не подтверждает физическое устройство, реальный вход/доставку, подпись магазина или релиз.

Источники: [GitHub-hosted runners](https://docs.github.com/en/actions/reference/runners/github-hosted-runners), [Android KVM](https://developer.android.com/studio/run/emulator-acceleration), [SDK Platform release notes](https://developer.android.com/tools/releases/platforms), [ADB](https://developer.android.com/tools/adb), [проверка deep links](https://developer.android.com/training/app-links/create-deeplinks).
