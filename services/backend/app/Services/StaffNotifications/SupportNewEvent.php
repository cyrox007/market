<?php
namespace App\Services\StaffNotifications;
final class SupportNewEvent extends SupportEvent
{
    public const CODE = 'support.new';
    public function code(): string { return self::CODE; }
    protected function title(): string { return 'Новое обращение покупателя'; }
    protected function mailCode(): string { return 'support.new.manager'; }
}
