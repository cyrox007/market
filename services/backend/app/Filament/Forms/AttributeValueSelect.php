<?php

namespace App\Filament\Forms;

use App\Filament\Resources\Products\Attributes\AttributeValueQuickCreate;
use App\Models\Product\AttributeValue;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Components\Attributes\ExposedLivewireMethod;
use Livewire\Attributes\Renderless;

/** A value picker whose single/multiple mode can change while editing a row. */
class AttributeValueSelect extends Select
{
    private bool $lazyValues = false;

    private ?int $fixedAttributeId = null;

    /**
     * Load only saved labels during rendering. Filament requests the options
     * through its renderless Livewire method when the dropdown is opened.
     */
    public function withLazyValues(?int $attributeId = null): static
    {
        $this->lazyValues = true;
        $this->fixedAttributeId = $attributeId;

        return $this
            ->view('filament.forms.lazy-attribute-value-select')
            ->searchable()
            ->optionsLimit(100)
            ->options(fn (Get $get): array => self::valueOptions($attributeId ?? $get->integer('attribute_id', isNullable: true)))
            ->getSearchResultsUsing(fn (Get $get, string $search): array => self::valueOptions(
                $attributeId ?? $get->integer('attribute_id', isNullable: true), $search,
            ))
            ->getOptionLabelUsing(fn (Get $get, $value): ?string => self::selectedLabels(
                $attributeId ?? $get->integer('attribute_id', isNullable: true), [$value],
            )[$value] ?? null)
            ->getOptionLabelsUsing(fn (Get $get, array $values): array => self::selectedLabels(
                $attributeId ?? $get->integer('attribute_id', isNullable: true), $values,
            ))
            ->loadingMessage('Загрузка значений…')
            ->searchingMessage('Поиск значений…')
            ->searchPrompt('Поиск по всем значениям характеристики')
            ->extraAlpineAttributes([
                // Filament 4.3 uses the same message class for loading and
                // empty results. Mark only its actual loading state.
                'x-init' => <<<'JS'
                    const showLoadingState = select.showLoadingState.bind(select)
                    select.showLoadingState = (isSearching) => {
                        showLoadingState(isSearching)
                        select.dropdown.querySelector('.fi-select-input-message')?.classList.add('attribute-values-loading')
                    }
                    JS,
            ]);
    }

    private static function valueOptions(?int $attributeId, string $search = ''): array
    {
        if (! $attributeId) {
            return [];
        }

        return AttributeValue::query()
            ->where('attribute_id', $attributeId)
            ->when($search !== '', fn ($query) => $query->where('value', 'like', '%'.$search.'%'))
            ->orderBy('sort_order')
            ->orderBy('value')
            ->orderBy('id')
            ->limit(100)
            ->pluck('value', 'id')
            ->all();
    }

    private static function selectedLabels(?int $attributeId, array $values): array
    {
        if (! $attributeId || $values === []) {
            return [];
        }

        return AttributeValue::query()
            ->where('attribute_id', $attributeId)
            ->whereKey($values)
            ->pluck('value', 'id')
            ->all();
    }

    /**
     * Создание справочного значения для характеристики текущей строки формы.
     */
    public function withQuickCreate(): static
    {
        return $this
            ->disabled(fn (Get $get): bool => ! $get('attribute_id'))
            ->createOptionModalHeading('Создать значение')
            ->createOptionForm([
                TextInput::make('value')
                    ->label('Значение')
                    ->required()
                    ->maxLength(255)
                    ->skipRenderAfterStateUpdated(),
            ])
            ->createOptionUsing(function (array $data, Get $get): int {
                $attributeId = $get('attribute_id');
                $id = AttributeValueQuickCreate::create($data, $attributeId);

                ProductAttributeFormLookup::current()->forgetValues((int) $attributeId);

                return $id;
            });
    }

    public function getLivewireKey(): ?string
    {
        $key = parent::getLivewireKey();

        if ($key === null) {
            return null;
        }

        $key .= '.'.($this->isMultiple() ? 'multiple' : 'single');

        // A different attribute needs a fresh dropdown even if its selection
        // mode is unchanged. Do not retain the previous attribute's options.
        if ($this->lazyValues) {
            $key .= '.'.($this->fixedAttributeId ?? (int) ($this->getContainer()->getRawState()['attribute_id'] ?? 0));
        }

        return $key;
    }

    #[ExposedLivewireMethod]
    #[Renderless]
    public function getOptionLabel(bool $withDefault = true): ?string
    {
        // A request from the previous single-select widget can arrive after the
        // attribute changed to multiple. Do not use its array state as an option
        // key or flatten it: the current widget loads all labels separately.
        if ($this->isMultiple() || is_array($this->getState())) {
            return null;
        }

        return parent::getOptionLabel($withDefault);
    }
}
