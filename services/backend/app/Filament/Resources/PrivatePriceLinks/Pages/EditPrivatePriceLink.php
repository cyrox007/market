<?php

namespace App\Filament\Resources\PrivatePriceLinks\Pages;

use App\Filament\Resources\Pages\EditRecord;
use App\Filament\Resources\PrivatePriceLinks\PrivatePriceLinkResource;
use App\Models\Pricing\PrivatePriceLink;
use App\Services\Order\PreparedOfferCheckout;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class EditPrivatePriceLink extends EditRecord
{
    protected static string $resource = PrivatePriceLinkResource::class;

    protected bool $rotateLinkOnSave = false;

    #[Locked]
    public string $offerRevision = '';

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
        $rows = $this->managerItems($this->record);
        $data['offer_items'] = $rows;
        $this->offerRevision = $this->revision($this->record, $rows);

        return $data;
    }

    private function managerItems(PrivatePriceLink $record, bool $lock = false): array
    {
        return $record->is_prepared
            ? $record->items()->when($lock, fn ($query) => $query->lockForUpdate())->get(['product_id', 'price', 'quantity'])->toArray()
            : [['product_id' => $record->product_id, 'price' => $record->price, 'quantity' => 1]];
    }

    private function revision(PrivatePriceLink $record, array $rows): string
    {
        // Compare the entire persisted offer, not only updated_at (one-second precision).
        return hash('sha256', serialize([
            $record->getRawOriginal('name'), $record->getRawOriginal('product_id'),
            $record->getRawOriginal('price'), $record->getRawOriginal('is_prepared'),
            $record->getRawOriginal('is_active'), $record->getRawOriginal('starts_at'),
            $record->getRawOriginal('expires_at'), $record->getRawOriginal('token_hash'),
            $rows,
        ]));
    }

    private function unchangedLegacyItem(PrivatePriceLink $record, array $rows): bool
    {
        if (count($rows) !== 1) {
            return false;
        }
        $row = array_values($rows)[0];
        $price = $row['price'] ?? null;

        return (string) ($row['product_id'] ?? '') === (string) $record->product_id
            && (string) ($row['quantity'] ?? '') === '1'
            && is_numeric($price)
            && preg_match('/^\d+(?:\.\d{1,2})?$/D', (string) $price)
            && number_format((float) $price, 2, '.', '') === $record->price;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $submitted = $data['offer_items'] ?? [];
        unset($data['offer_items'], $data['is_prepared'], $data['product_id'], $data['price']);

        return DB::transaction(function () use ($record, $data, $submitted): Model {
            $locked = PrivatePriceLink::query()->whereKey($record->id)->lockForUpdate()->firstOrFail();
            $current = $this->managerItems($locked, true);
            if (!hash_equals($this->revision($locked, $current), $this->offerRevision)) {
                throw ValidationException::withMessages([
                    'data.offer_items' => 'Предложение уже изменено в другом окне. Обновите страницу перед сохранением.',
                ]);
            }

            if ($locked->is_prepared || !$this->unchangedLegacyItem($locked, $submitted)) {
                $service = app(PreparedOfferCheckout::class);
                $rows = PrivatePriceLinkResource::validatedManagerRows($submitted);
                $updated = parent::handleRecordUpdate($locked, [
                    ...$data, 'is_prepared' => true, 'product_id' => $rows[0]['product_id'], 'price' => $rows[0]['price'],
                ]);
                $service->syncManagerRows($updated, $rows);
            } else {
                // Opening or saving only dates/name/activity must not change the old link's behaviour.
                $updated = parent::handleRecordUpdate($locked, $data);
            }
            if ($this->rotateLinkOnSave) {
                $updated->rotateToken();
            }
            // Livewire owns the original record. Refresh its share-link view and revision.
            $record->refresh();
            $this->offerRevision = $this->revision($record, $this->managerItems($record));

            return $record;
        });
    }
}
