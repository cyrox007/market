<?php
namespace App\Filament\Resources\Orders\Pages;

use App\Filament\Resources\Orders\OrderResource;
use Filament\Resources\Pages\ViewRecord;

/** Old bookmarks send operators to the workspace; read-only permissions stay read-only. */
class ViewOrder extends ViewRecord
{
    protected static string $resource = OrderResource::class;

    public function mount(int|string $record): void
    {
        parent::mount($record);
        if (OrderResource::canEdit($this->record) && ! request()->boolean('staff_notification')) {
            $this->redirect(OrderResource::getUrl('edit', ['record' => $this->record]));
            return;
        }
        app(\App\Services\Audit\ActivityAudit::class)->staffRecordOpened($this->getRecord());
    }

    protected function getHeaderActions(): array { return []; }
    public function getTitle(): string { return 'Заказ № '.$this->record->number.' от '.$this->record->created_at?->format('d.m.Y'); }
}