{{-- Keep Filament's native select and renderless methods, but do not serialize
     the available options into the initial HTML (including subsequent renders). --}}
@include('filament-forms::components.select', ['getOptionsForJs' => static fn (): array => []])
