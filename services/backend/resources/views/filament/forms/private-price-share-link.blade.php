<x-filament::section heading="Ссылка для объявления" compact>
    <x-slot name="afterHeader">
        <x-filament::button type="button" size="sm" wire:click="saveAndRotateLink"
            wire:loading.attr="disabled">
            Выпустить новую ссылку
        </x-filament::button>
    </x-slot>
    @if ($shareUrl)
        <div wire:key="private-offer-share-{{ hash('sha256', $shareUrl) }}" x-data="{ message: '' }">
            <div class="flex flex-wrap items-center gap-2">
                <x-filament::input.wrapper class="min-w-0 flex-1">
                    <x-filament::input type="text" readonly x-ref="shareUrl"
                        value="{{ $shareUrl }}" aria-label="Ссылка для объявления" />
                </x-filament::input.wrapper>
                <x-filament::button type="button" color="gray" icon="heroicon-o-clipboard-document"
                    x-on:click="
                        try {
                            await navigator.clipboard.writeText($refs.shareUrl.value)
                            message = 'Ссылка скопирована'
                        } catch {
                            $refs.shareUrl.focus()
                            $refs.shareUrl.select()
                            message = 'Нажмите Ctrl+C или Cmd+C, чтобы скопировать ссылку'
                        }
                    ">
                    Скопировать ссылку
                </x-filament::button>
            </div>
            <p class="text-sm" role="status" x-text="message"></p>
        </div>
    @else
        <p class="text-sm">Ссылка недоступна. Нажмите «Выпустить новую ссылку».</p>
    @endif
    <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">
        При выпуске новой ссылки изменения сохранятся, а прежняя ссылка перестанет действовать.
    </p>
</x-filament::section>
