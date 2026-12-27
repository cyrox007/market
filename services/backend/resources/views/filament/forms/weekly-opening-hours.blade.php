<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <div
        data-weekly-schedule="{{ $getStatePath() }}"
        x-data="{
            state: $wire.entangle('{{ $getStatePath() }}'),
            disabled: @js($isDisabled()),
            templateOpen: '09:00', templateClose: '18:00',
            rows() { return Array.isArray(this.state) ? this.state : this.state && typeof this.state === 'object' ? Object.values(this.state) : []; },
            day(n) { return this.rows().find(row => Number(row.day) === n); },
            status(n) {
                const row = this.day(n);
                return !row ? 'unknown' : [true, 1, '1'].includes(row.is_closed) ? 'closed' : 'working';
            },
            intervals(n) { return this.day(n)?.intervals ?? []; },
            validTime(value) { return /^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/.test(value); },
            templateValid() { return this.validTime(this.templateOpen) && this.validTime(this.templateClose) && this.templateOpen < this.templateClose; },
            change(n, status, intervals = null) {
                if (this.disabled) return;
                const rows = this.rows().filter(row => Number(row.day) !== n);
                if (status !== 'unknown') {
                    const replacement = {day: n, is_closed: status === 'closed', intervals: status === 'closed' ? [] :
                        (intervals ?? [{opens: this.templateOpen, closes: this.templateClose}])};
                    // Preserve the order and exact other days on a partial edit.
                    const index = this.rows().findIndex(row => Number(row.day) === n);
                    if (index === -1) rows.push(replacement); else rows.splice(index, 0, replacement);
                }
                this.state = rows;
            },
            applyWeek(all) {
                if (this.disabled || !this.templateValid()) return;
                this.state = [1,2,3,4,5,6,7].map(day => {
                    const closed = !all && day >= 6;
                    return {day, is_closed: closed, intervals: closed ? [] : [{opens: this.templateOpen, closes: this.templateClose}]};
                });
            },
            changeTime(n, index, key, value) {
                const intervals = this.intervals(n).map((row, i) => i === index ? {...row, [key]: value} : {...row});
                this.change(n, 'working', intervals);
            },
            addInterval(n) {
                if (this.intervals(n).length >= 5) return;
                this.change(n, 'working', [...this.intervals(n), {opens: '', closes: ''}]);
            },
            removeInterval(n, index) {
                if (this.intervals(n).length <= 1) return;
                this.change(n, 'working', this.intervals(n).filter((row, i) => i !== index));
            }
        }"
        class="space-y-3"
    >
        <div class="rounded-lg border border-gray-200 dark:border-gray-700 p-3 space-y-3">
            <div class="text-sm font-medium">Быстро заполнить неделю</div>
            <div class="flex flex-wrap items-end gap-2">
                <div class="w-24 max-w-full">
                    <label class="text-xs" for="{{ $getId() }}-template-open">С</label>
                    <x-filament::input.wrapper>
                        <x-filament::input type="text" inputmode="numeric" x-mask="99:99" maxlength="5" placeholder="ЧЧ:ММ" class="tabular-nums" data-schedule-time id="{{ $getId() }}-template-open" x-model="templateOpen" x-bind:disabled="disabled" />
                    </x-filament::input.wrapper>
                </div>
                <div class="w-24 max-w-full">
                    <label class="text-xs" for="{{ $getId() }}-template-close">До</label>
                    <x-filament::input.wrapper>
                        <x-filament::input type="text" inputmode="numeric" x-mask="99:99" maxlength="5" placeholder="ЧЧ:ММ" class="tabular-nums" data-schedule-time id="{{ $getId() }}-template-close" x-model="templateClose" x-bind:disabled="disabled" />
                    </x-filament::input.wrapper>
                </div>
                <x-filament::button type="button" size="sm" x-on:click="applyWeek(false)" x-bind:disabled="disabled || !templateValid()">Пн–Пт рабочие, Сб–Вс выходные</x-filament::button>
                <x-filament::button type="button" size="sm" color="gray" x-on:click="applyWeek(true)" x-bind:disabled="disabled || !templateValid()">Всю неделю</x-filament::button>
            </div>
            <p class="text-xs text-gray-500 dark:text-gray-400">Кнопки заменяют график всей недели по выбранным часам. Затем можно изменить отдельные дни и перерывы.</p>
        </div>
        <div class="divide-y divide-gray-200 dark:divide-gray-700 rounded-lg border border-gray-200 dark:border-gray-700">
            @foreach ([1 => 'Понедельник', 2 => 'Вторник', 3 => 'Среда', 4 => 'Четверг', 5 => 'Пятница', 6 => 'Суббота', 7 => 'Воскресенье'] as $day => $name)
                <div data-weekday="{{ $day }}" class="flex flex-wrap items-start gap-2 p-2.5">
                    <div class="w-28 sm:w-32 max-w-full text-sm font-medium pt-2" id="{{ $getId() }}-day-{{ $day }}">{{ $name }}</div>
                    <div class="flex-1 min-w-[120px] sm:flex-none sm:w-36 max-w-full">
                        <x-filament::input.wrapper>
                            <x-filament::input.select aria-label="{{ $name }}: статус" x-bind:value="status({{ $day }})" x-on:change="change({{ $day }}, $event.target.value)" x-bind:disabled="disabled">
                                <option value="unknown">Не задано</option>
                                <option value="working">Рабочий день</option>
                                <option value="closed">Выходной</option>
                            </x-filament::input.select>
                        </x-filament::input.wrapper>
                    </div>
                    <div x-cloak x-show="status({{ $day }}) === 'working'" class="flex flex-wrap items-center gap-2 basis-full sm:flex-1 min-w-0">
                        <template x-for="(interval, index) in intervals({{ $day }})" :key="index">
                            <div class="flex flex-wrap items-center gap-1" data-working-interval>
                                <div class="w-28 shrink-0 max-w-full">
                                    <x-filament::input.wrapper>
                                        <x-filament::input type="text" inputmode="numeric" x-mask="99:99" maxlength="5" placeholder="ЧЧ:ММ" class="tabular-nums" data-schedule-time aria-label="{{ $name }}: с" x-bind:value="interval.opens" x-on:input="changeTime({{ $day }}, index, 'opens', $event.target.value)" x-bind:disabled="disabled" />
                                    </x-filament::input.wrapper>
                                </div>
                                <span aria-hidden="true">–</span>
                                <div class="w-28 shrink-0 max-w-full">
                                    <x-filament::input.wrapper>
                                        <x-filament::input type="text" inputmode="numeric" x-mask="99:99" maxlength="5" placeholder="ЧЧ:ММ" class="tabular-nums" data-schedule-time aria-label="{{ $name }}: до" x-bind:value="interval.closes" x-on:input="changeTime({{ $day }}, index, 'closes', $event.target.value)" x-bind:disabled="disabled" />
                                    </x-filament::input.wrapper>
                                </div>
                                <button type="button" x-show="intervals({{ $day }}).length > 1" x-bind:disabled="disabled" x-on:click="removeInterval({{ $day }}, index)" class="text-sm p-2 hover:underline" aria-label="{{ $name }}: удалить интервал">×</button>
                            </div>
                        </template>
                        <button type="button" x-show="intervals({{ $day }}).length < 5" x-bind:disabled="disabled" x-on:click="addInterval({{ $day }})" class="text-sm font-medium p-2 hover:underline">+ Добавить интервал</button>
                    </div>
                    <span x-cloak x-show="status({{ $day }}) === 'closed'" class="text-sm text-gray-500 dark:text-gray-400 pt-2">Закрыто</span>
                </div>
            @endforeach
        </div>
    </div>
</x-dynamic-component>
