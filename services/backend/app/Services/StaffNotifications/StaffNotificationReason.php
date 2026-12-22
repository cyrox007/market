<?php

namespace App\Services\StaffNotifications;

/** Только безопасные коды последней записанной причины, не журнал всех попыток. */
enum StaffNotificationReason: string
{
    case EventProcessingFailed = 'event_processing_failed';
    case PrepareRetryable = 'prepare_retryable';
    case PreparePermanent = 'prepare_permanent';
    case TransportRetryable = 'transport_retryable';
    case TransportPermanent = 'transport_permanent';
    case TransportUncertain = 'transport_uncertain';
    case LeaseExpiredAfterStart = 'lease_expired_after_start';
    case QueueDispatchFailed = 'queue_dispatch_failed';
    case OperatorReopened = 'operator_reopened';
    case SourceOrRecipientMissing = 'source_or_recipient_missing';
    case EventTypeMissing = 'event_type_missing';
    case ChannelUnregistered = 'channel_unregistered';
    case AccessRevoked = 'access_revoked';
    case SubscriptionDisabled = 'subscription_disabled';
    case RecipientUnavailable = 'recipient_unavailable';
    case DeliveryContextUnavailable = 'delivery_context_unavailable';
    case MailActivationMismatch = 'mail_activation_mismatch';

    public function label(): string
    {
        return match ($this) {
            self::EventProcessingFailed => 'Сбой обработки события',
            self::PrepareRetryable => 'Повторяемый сбой подготовки',
            self::PreparePermanent => 'Неустранимый без вмешательства сбой подготовки',
            self::TransportRetryable => 'Транспорт подтвердил отказ',
            self::TransportPermanent => 'Неустранимый без вмешательства сбой транспорта',
            self::TransportUncertain => 'Неопределённый ответ транспорта',
            self::LeaseExpiredAfterStart => 'Истёк lease уже начатой операции',
            self::QueueDispatchFailed => 'Не удалось поставить задание в очередь',
            self::OperatorReopened => 'Оператор разрешил повтор',
            self::SourceOrRecipientMissing => 'Нет исходного события или получателя',
            self::EventTypeMissing => 'Тип события недоступен',
            self::ChannelUnregistered => 'Канал недоступен',
            self::AccessRevoked => 'Доступ отозван',
            self::SubscriptionDisabled => 'Подписка не разрешает доставку',
            self::RecipientUnavailable => 'Получатель недоступен для канала',
            self::DeliveryContextUnavailable => 'Нет контекста доставки',
            self::MailActivationMismatch => 'Эпоха почтового канала не совпадает',
        };
    }

    public function attributes(): array
    {
        return ['reason_code' => $this->value, 'reason_at' => now()];
    }
}
