<?php
namespace App\Services\StaffNotifications;

final class SupportReviewOverdueEvent extends SupportReviewEvent
{
    public const CODE = 'support.review.overdue';
    public function code(): string { return self::CODE; }
    protected function title(): string { return 'Истек срок проверки обращения'; }
}
