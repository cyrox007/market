<?php

namespace App\Filament\Resources\Products\RelationManagers;

use App\Models\Product\Product;
use App\Filament\Support\GuardsProductAggregate;
use App\Filament\Resources\Products\ProductResource;
use App\Services\Product\SellableBundle;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SellableBundleGroupsRelationManager extends RelationManager
{
    use GuardsProductAggregate;

    protected static string $relationship = 'sellableBundleGroups';
    protected static ?string $title = 'Группы составляющих комплекта';
    protected static ?string $recordTitleAttribute = 'name';

    public static function canViewForRecord($ownerRecord, string $pageClass): bool
    {
        return ! $ownerRecord->isVariant() && $ownerRecord->isVariable()
            && parent::canViewForRecord($ownerRecord, $pageClass);
    }

    public function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('pivot.sort_order')->label('Порядок'),
            TextColumn::make('name')->label('Группа товара'),
        ])->headerActions([
            Action::make('verifyKit')
                ->label('Проверить готовность всех цветов')
                ->icon('heroicon-o-check-circle')
                ->action(function (): void {
                    $root = $this->getOwnerRecord();
                    $offers = $root->variants()->active()->get();
                    if ($offers->isEmpty() || ! $root->sellableBundleGroups()->exists()) {
                        throw ValidationException::withMessages(['bundle' => 'Укажите группы и создайте торговые предложения.']);
                    }
                    foreach ($offers as $offer) {
                        app(SellableBundle::class)->composition($root->id, $offer->id);
                    }
                    Notification::make()->title('Все активные цветовые предложения имеют корректный состав.')->success()->send();
                }),
            Action::make('addGroup')
                ->authorize(fn (): bool => ProductResource::canEdit($this->getOwnerRecord()))
                ->databaseTransaction()
                ->beforeFormFilled(fn () => $this->rememberAggregate('addGroup'))
                ->beforeFormValidated(fn () => $this->guardAggregate('addGroup', 'component_group_id'))
                ->after(fn () => $this->auditAggregate('addGroup'))
                ->label('Добавить группу составляющих')
                ->icon('heroicon-o-plus')
                ->form([
                    Select::make('component_group_id')
                        ->label('Группа товара: шкаф, антресоль и т. д.')
                        ->searchable()->required()
                        ->getSearchResultsUsing(function (string $search): array {
                            $root = $this->getOwnerRecord();
                            return Product::query()->active()->whereNull('parent_product_id')
                                ->where('id', '!=', $root->id)
                                ->where(fn ($q) => $q->where('name', 'like', '%'.$search.'%')
                                    ->orWhere('sku', 'like', '%'.$search.'%'))
                                ->limit(50)->get()
                                ->filter(fn (Product $group) => app(SellableBundle::class)->groupIsEligible($group, $root))
                                ->mapWithKeys(fn (Product $group) => [$group->id => $group->name])->all();
                        })
                        ->getOptionLabelUsing(fn ($value): ?string => Product::find($value)?->name),
                ])
                ->action(function (array $data): void {
                    $root = $this->getOwnerRecord();
                    $group = Product::findOrFail($data['component_group_id']);
                    if (! app(SellableBundle::class)->groupIsEligible($group, $root)
                        || $root->sellableBundleGroups()->where('products.id', $group->id)->exists()
                        || $root->sellableBundleGroups()->count() >= 29) {
                        throw ValidationException::withMessages(['component_group_id' => 'Недопустимая или уже добавленная группа.']);
                    }
                    DB::transaction(function () use ($root, $group): void {
                        $root->sellableBundleGroups()->attach($group->id, [
                            'sort_order' => (int) $root->sellableBundleGroups()->count(),
                        ]);
                        // Treat the root as a virtual kit as soon as its first component
                        // group is added. Unmapped offers fail closed, never sell separately.
                        if (! $root->is_sellable_bundle) {
                            $root->forceFill(['is_sellable_bundle' => true])->save();
                        }
                    });
                    Product::flushAllProductCaches();
                    Notification::make()->title('Группа добавлена. Продажа каждого цвета недоступна до полного сопоставления его SKU.')->warning()->send();
                }),
        ])->recordActions([
            Action::make('removeGroup')
                ->authorize(fn (): bool => ProductResource::canEdit($this->getOwnerRecord()))
                ->databaseTransaction()
                ->mountUsing(fn () => $this->rememberAggregate('removeGroup'))
                ->before(fn () => $this->guardAggregate('removeGroup', 'record'))
                ->after(fn () => $this->auditAggregate('removeGroup'))
                ->label('Убрать группу')
                ->icon('heroicon-o-trash')
                ->color('danger')
                ->requiresConfirmation()
                ->action(function (Product $record): void {
                    $root = $this->getOwnerRecord();
                    DB::transaction(function () use ($root, $record): void {
                        $root->sellableBundleGroups()->detach($record->id);
                        // Keep kit mode on even with no groups: incomplete kits remain
                        // unavailable rather than silently becoming standalone SKUs.
                    });
                    Product::flushAllProductCaches();
                    Notification::make()->title('Группа удалена. Проверьте состав всех предложений.')->warning()->send();
                }),
        ])->defaultSort('sellable_bundle_groups.sort_order');
    }
}
