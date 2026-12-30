<?php

namespace App\Filament\Resources\Products\RelationManagers;

use App\Filament\Resources\Reviews\Schemas\ReviewForm;
use App\Filament\Resources\Reviews\Tables\ResolvesReviewListRecords;
use App\Filament\Resources\Reviews\Tables\ReviewListEntry;
use App\Filament\Resources\Reviews\Tables\ReviewsTable;
use App\Models\Product\Product;
use App\Models\Product\Review;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;

class ProductReviewsRelationManager extends RelationManager
{
    use ResolvesReviewListRecords;

    protected static string $relationship = 'reviews';

    // Preserve the existing review tab and its non-lazy layout.
    protected static bool $isLazy = false;

    protected static ?string $title = 'Отзывы';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof Product && Gate::allows('view', $ownerRecord)
            && parent::canViewForRecord($ownerRecord, $pageClass);
    }

    private function authorizedProduct(): Product
    {
        $product = $this->getOwnerRecord();
        abort_unless($product instanceof Product, 403);
        Gate::authorize('view', $product);
        Gate::authorize('viewAny', Review::class);

        return $product;
    }

    public function mount(): void
    {
        $this->authorizedProduct();
        parent::mount();
    }

    public function table(Table $table): Table
    {
        // The native Eloquent relationship is retained for Filament's original
        // tab access policy, not for reading or mutating the unified table.
        // Scope the same projection/actions on every Livewire record lookup.
        return ReviewsTable::configure($table)
            ->relationship(null)
            ->query(fn () => ReviewListEntry::listing($this->authorizedProduct()))
            ->headerActions([
                Action::make('create_native')
                    ->label('Добавить отзыв')->icon('heroicon-o-plus')
                    ->model(Review::class)
                    ->visible(fn (): bool => ! $this->isReadOnly() && Gate::allows('create', Review::class))
                    ->authorize(fn (): bool => ! $this->isReadOnly() && Gate::allows('create', Review::class))
                    ->schema(fn (Schema $schema): Schema => ReviewForm::configure(
                        $schema->model(Review::class)->operation('create'), includeProduct: false, approvedByDefault: true,
                    ))
                    ->action(function (array $data): void {
                        $product = $this->authorizedProduct();
                        abort_if($this->isReadOnly(), 403);
                        Gate::authorize('create', Review::class);
                        Review::create([
                            ...Arr::only($data, ['name', 'email', 'rating', 'comment']),
                            'is_approved' => (bool) ($data['is_approved'] ?? true),
                            'product_id' => $product->isVariant() ? $product->parent_product_id : $product->id,
                        ]);
                        Notification::make()->title('Отзыв добавлен')->success()->send();
                    }),
            ]);
    }
}
