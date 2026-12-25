<?php
namespace App\Services\StaffNotifications;
final class SupportMessageEvent extends SupportEvent
{
    public const CODE = 'support.message';
    public function code(): string { return self::CODE; }
    protected function title(): string { return 'Новое сообщение покупателя'; }
    protected function mailCode(): string { return 'support.message.manager'; }
}
