<?php
namespace App\Filament\Resources\PrivatePriceLinks\Pages;
class CreatePrivatePriceLink extends \App\Filament\Resources\Pages\CreateRecord
{
    protected static string $resource = \App\Filament\Resources\PrivatePriceLinks\PrivatePriceLinkResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['starts_at'] ??= now();

        return $data;
    }

    protected function handleRecordCreation(array $data): \Illuminate\Database\Eloquent\Model
    {
        $prepared=(bool)($data['is_prepared']??false);
        $submitted=$data['offer_items']??[];
        unset($data['offer_items']);
        if (!$prepared) return parent::handleRecordCreation($data);
        return \Illuminate\Support\Facades\DB::transaction(function()use($data,$submitted){
            $service=app(\App\Services\Order\PreparedOfferCheckout::class);
            $rows=$service->managerRows($submitted);
            $record=parent::handleRecordCreation([...$data,'product_id'=>$rows[0]['product_id'],'price'=>$rows[0]['price']]);
            $service->syncManagerRows($record,$rows);
            return $record;
        });
    }

    protected function afterCreate(): void
    {
        \Filament\Notifications\Notification::make()->title('Сохраните ссылку для объявления')
            ->body(url('/offer/'.$this->record->rotateToken()))->persistent()->success()->send();
    }
}
