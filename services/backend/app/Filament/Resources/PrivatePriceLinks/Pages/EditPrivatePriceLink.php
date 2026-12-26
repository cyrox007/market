<?php

namespace App\Filament\Resources\PrivatePriceLinks\Pages;

use App\Filament\Resources\Pages\EditRecord;
use App\Filament\Resources\PrivatePriceLinks\PrivatePriceLinkResource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class EditPrivatePriceLink extends EditRecord
{
    protected static string $resource = PrivatePriceLinkResource::class;

    protected bool $rotateLinkOnSave = false;

    public function saveAndRotateLink(): void
    {
        $this->rotateLinkOnSave = true;
        try {
            $this->saveAndStay();
        } finally {
            $this->rotateLinkOnSave = false;
        }
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        if ($this->record->is_prepared) $data['offer_items']=$this->record->items()->get(['product_id','price','quantity'])->toArray();
        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $submitted=$data['offer_items']??[];
        unset($data['offer_items'],$data['is_prepared']);
        return DB::transaction(function()use($record,$data,$submitted):Model{
            $locked=\App\Models\Pricing\PrivatePriceLink::query()->whereKey($record->id)->lockForUpdate()->firstOrFail();
            if ($locked->is_prepared) {
                $service=app(\App\Services\Order\PreparedOfferCheckout::class);
                $rows=$service->managerRows($submitted);
                $data['product_id']=$rows[0]['product_id']; $data['price']=$rows[0]['price'];
                $updated=parent::handleRecordUpdate($locked,$data);
                $service->syncManagerRows($updated,$rows);
            } else $updated=parent::handleRecordUpdate($locked,$data);
            if ($this->rotateLinkOnSave) $updated->rotateToken();
            // Livewire still owns the original record instance and its share-link view.
            $record->refresh();
            return $record;
        });
    }
}
