# Документация «Светофора мебели»

**Единая точка входа.** Первичный аудит проведён 03.11.2026 (SHA `3ad09fc`); контракты цветов и адресного кэша дополнительно сверены 06.11.2026 с `develop` после PR #140, #143, #144. Источник истины — реализованный API/сервисы/тесты в конкретной ветке, а не дата документа. **Production может быть старее.**

## С чего начать

| Потребность | Документ |
| --- | --- |
| Что за система и кто за что отвечает | [Архитектура и контракты](system-overview.md) |
| Все документы, включая старые | [Полная инвентаризация с оценкой актуальности](documentation-inventory.md) |
| Что было найдено и исправлено в ходе ревизии | [Аудит 03.11.2026](documentation-audit-20261103.md) |
| Правила поддержки документации | [Регламент](DOCS_POLICY.md) |
| Защита данных, резервные копии, смена провайдера | [Аварийное восстановление](disaster-recovery.md) |
| Запуск Laravel в разработке | [README бэкенда](../services/backend/README.md) |
| Фронтенд и SSR | [README фронтенда](../apps/frontend/README.md); [SSR](../apps/frontend/SSR_README.md) |

## Действующие бизнес-контракты

| Домен | Читайте в первую очередь | Источник для проверки |
| --- | --- | --- |
| Каталог, SKU и цветовые решения | [отдельные SKU и цвета](catalog-individual-sku-api.md), [комплекты](bundle-multi-warehouse-stock.md) | `ProductController`, `ProductColors`, `SellableBundle`, `BundlePricing` |
| AI-конструктор интерьера (AI-01–AI-09) | [Дорожная карта и точный SKU-фотореференс](ai-interior-visualization.md) | `CatalogVisualizationReference`, действующий каталог/корзина; внешний генератор пока не подключён |
| Интеграция 1С | [Чтение товаров, цен, кодов и остатков](onec-direct-products-read-api.md), [чтение заказов](onec-direct-orders-read-api.md), [подтверждение выгрузки](onec-order-status-update-api.md) | `OneCProductsReadController`, `OneCProductExport`, `AuthorizeOneCOrdersRead` |
| Цены и акции | [вывод старых правил](retired-product-region-rules.md), [скидки корзины](cart-discounts-and-delivery-estimates.md) | `PricingEngine`, `CartItemResource` |
| Корзина, заказы и отмена | [API прямого чтения заказов для 1С](onec-direct-orders-read-api.md), [пилот checkout](pilot-checkout-implementation.md), [миниатюры и состав в списках заказов](order-list-items-preview-20261123.md), [основной адрес пользователя](default-address-behavior-20261123.md), [складской контракт](warehouse-only-fulfillment.md) | `CartController`, `OrderController`, `OrderListResource`, `AutomaticOrderRefunds` |
| Клиентские уведомления, PWA и будущий мобильный клиент (карта #276, MVP и расширение #278) | [Карта событий и API v1](customer-order-notifications-contract.md) · [Реализация чата и уведомлений](customer-notifications-support-implementation.md) · [PWA #282](pwa-safe-offline.md) · [Web Push #281](customer-web-push.md) · [Служебный Web Push #310](staff-web-push.md) · [Нативный прототип #283](mobile-native-feasibility.md) | `CustomerOrderPresentation`, `Order`, `GuestOrderAccess`, `MailEventService` |
| Telegram-магазин (выключен по умолчанию) | [Архитектура и границы MVP](telegram-store-architecture.md) · [Адаптер #286](telegram-adapter-implementation.md) · [Каталог и корзина #285](telegram-catalog-implementation.md) · [Гостевое оформление #287](telegram-checkout-implementation.md) · [Пилот #288](telegram-pilot-runbook.md) · [Заказы и уведомления #290](telegram-order-notifications.md) | Общий checkout Market; выключен до приёмки |
| Склады и самовывоз | [складская доставка](warehouse-only-fulfillment.md), [несколько складов](bundle-multi-warehouse-stock.md), [тарифы услуг](warehouse-service-store-cleanup.md) | `WarehouseDeliveryQuote`, `WarehouseServices` |
| Адреса и ГАР | [интеграция адресов](address-directory-frontend-launch.md) | `AddressDirectoryClient`, `DeliveryAddressResolver` |
| Публичные документы | [Страница «Документы»](documents-page.md) | `DocumentsController`, `DocumentsPage`, `DocumentCategory`, `SiteDocument` |
| Пошаговая регистрация | [План разработки](registration-roadmap.md) | `RegistrationDrafts` (внутренний сервис; API ещё не переключён) |
| Операторы | [заказы в админке](admin-orders-workspace.md), [ролевой дашборд](admin-role-dashboard-20261123.md) | Filament-ресурсы заказов, виджеты и права |

Основной API: `/api/v1`; фактический перечень определяется `services/backend/routes/api.php`. Актуальность [OpenAPI](../services/backend/public/api-docs/openapi.json) относительно маршрутов на каждом релизе проверяет [CI-проверка маршрутов](../scripts/check-openapi-routes.mjs).

### Зафиксированные архитектурные решения

1. **Никакого расчёта цен по старым `product_region_rules`**: база SKU + `PricingEngine` + приватные предложения + правила комплекта.
2. **Скидка не вычитается дважды**: `subtotal` уже по текущим ценам; `old_subtotal` и `discount_total` — представление экономии.
3. **Нет записи в календарь доставки**: покупатель не выбирает гарантированные день/интервал; ориентировочные сроки и согласование с менеджером.
4. **Склады — единственный источник исполнения**. Старые API `/api/v1/shipping/calculate`, `/shipping/carriers` и `/regions` не возвращать без отдельного согласованного миграционного проекта.
5. **Адрес здания обязателен для расчёта доставки**. Текстовый fallback может стать заявкой на согласование, но не подтверждённым оплаченным заказом.
6. **Идемпотентность платежей, заказов и резервов** важнее «удобного» повторения запроса после таймаута.

## Исторические документы

Аудиты с датами, старые прототипы ГАР/КЛАДР и ранние схемы тарифов **не удаляем**: они объясняют, почему отказались от решений. Но **не используем как действующее ТЗ**. Актуальный план проверки перед выводом из эксплуатации архивного контента: [«Идеи для интерьера» — инвентаризация и ограничения удаления](interior-ideas-retirement-preflight-20261120.md).

Ключевые: [исследование старой доставки](shipping-legacy-audit-20261021.md), [отложенное удаление legacy](legacy-shipping-api-removal.md), [аудит склада](warehouse-store-audit-20261026.md), [исходный аудит пилота](pilot-order-readiness-20261026.md), [старый план закрытия бэкенда](backend-completion-plan.md). Полный список — в [реестре](documentation-inventory.md).

## Незавершённые изменения, которые легко принять за готовое

- [A07: сравнение адаптивной ширины](a07-storefront-width-review.md) — неутверждённый прототип с отдельным визуальным ревью.

Состояние **на дату ревизии** (проверять заново на GitHub):

- [PR #139](https://github.com/cyrox007/market/pull/139): исправления Сбера и безопасный возврат, **draft**, не часть `develop`.
- [PR #140](https://github.com/cyrox007/market/pull/140): резервная выдача кэша адресов при outage, **merged 06.11.2026**; настройки прогрева и мониторинг требуют отдельной проверки при развёртывании.
- [PR #143](https://github.com/cyrox007/market/pull/143) и [PR #144](https://github.com/cyrox007/market/pull/144): новая модель цветовых решений и компактная выдача в каталоге, корзине, прямом оформлении — **merged 06.11.2026**. Фронтенд PR #142 адаптируется отдельно.

Даже после merge нельзя утверждать «работает на боевом» без проверки развёрнутого SHA, конфигурации и сквозных сценариев.

## Для внесения изменений

При изменении API, цены, заказа, банка, адресов или склада обновлять **одновременно** код, тесты, исходный контракт и ссылки из этого каталога. Новые датированные результаты аудита помещать под исторические, а не объявлять автоматически истиной. Правила — [DOCS_POLICY.md](DOCS_POLICY.md).

### Информационные страницы и документы (цикл L01–L12)

- [L01: глобальные контакты и реквизиты](site-contact-settings-l01.md).
- [L09–L12: редакции документов, подтверждение соответствия, список кандидатов на перенаправления](market-information-pages-L09-L12.md).

Ветки L не означают выкладку на рабочий сайт. До независимой приёмки, подтверждения фактического контакта претензий и согласования новых юридических текстов прежние публичные редакции остаются неизменными. Для обязательных дат в новых миграциях используется явный DATETIME без неявных TIMESTAMP-defaults. Отдельная матрица Required dates legacy MySQL 5.7 проверяет обновление с миграции 2026_12_24_140000 и чистую установку на лабораторном MySQL 5.7.44 со строгим SQL и explicit_defaults_for_timestamp OFF и ON, сохранение прежних данных и отсутствие изменения SQL-режима; проверяются также два TTL F02/F03 и их откат/повторное применение на пустой синтетической выборке. Это не испытание фактической сборки Beget 5.7.21-20; перед рабочим обновлением требуется отдельная проверка в резервной копии. Уже выполненные миграции не пересоздаются и существующие даты не изменяются автоматически. Если в другой установке миграции уже применены со старыми TIMESTAMP, требуется отдельно проверить фактический DDL и при необходимости согласовать прямую миграцию вперёд с сохранением дат; не откатывать рабочие наблюдения или обучающие выборки.

### B2B Market (проектный контракт, не действующая функциональность)

- [#295: модель продаж, организационный контекст, API, приёмка и решения владельца](b2b-sales-api-contract.md). До принятия решений #299/#293 не начинаются; текущий B2C, 1С и оплата не меняются.
