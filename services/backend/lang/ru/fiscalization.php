<?php

return [
    'queued' => 'В очереди',
    'checking' => 'Ожидается подтверждение',
    'issued' => 'Сформирован',
    'review' => 'Требуется проверка',
    'external' => 'В зоне ответственности банка',
    'ferma_request_failed' => 'Ошибка запроса к Ferma',
    'confirmation_timeout' => 'Истекло время ожидания подтверждения',
    'provider_receipt_unconfirmed' => 'Ferma пока не подтвердила чек',
    'multiple_provider_receipts' => 'Ferma вернула несколько чеков по операции',
    'ferma_kkt_error' => 'ККТ вернула ошибку. Проверьте операцию в Ferma',
    'fiscal_settings_invalid' => 'Проверьте настройки налогообложения и реквизиты кассы',
    'customer_contact_missing' => 'Нет действительного телефона или электронной почты покупателя',
    'custom_service_requires_review' => 'Услуга с договорной ценой требует проверки',
    'amount_requires_allocation' => 'Нужно сверить оплату с зафиксированными позициями заказа',
    'invalid_receipt_item' => 'Проверьте сумму, наименование и НДС позиции',
    'payment_requires_review' => 'Проверьте валюту и платежи по заказу',
    'bank_provider_mismatch' => 'Платёж проведён через другого эквайера',
    'refund_requires_allocation_or_review' => 'Для возврата требуется распределение по позициям или сверка исходного чека',
];
