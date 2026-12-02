<x-filament-panels::page>
    <div x-data="{
        region: '', warehouse: '', layer: 'status', busy: false, error: '', selected: null, data: null,
        map: null, polygons: null, markers: null, timer: null, observer: null, disposed: false, attempts: 0,
        labels: {configured:'Настроено', blocked:'Запрещено', unconfigured:'Нет настроенного направления', address_required:'Нужен адрес / координаты', no_priority:'Нет заданного приоритета'},
        statusColors: {configured:'#16a34a', blocked:'#dc2626', unconfigured:'#94a3b8', address_required:'#d97706', no_priority:'#64748b'},
        fieldLabels: {base_price:'Базовая цена', price_per_km:'Доплата за км', delivery_days_min:'Срок от', delivery_days_max:'Срок до'},
        warehouseColor(id) { return 'hsl('+((Math.max(0,(this.data?.warehouses ?? []).findIndex(w => w.id === id))*137.508)%360)+' 65% 43%)'; },
        init() {
            if (this.disposed || this.map) return;
            if (!window.L) {
                if (++this.attempts < 40) this.timer = setTimeout(() => this.init(), 250);
                else this.error = 'Картографическая библиотека не загрузилась.';
                return;
            }
            this.map = L.map(this.$refs.canvas).setView([55.75,37.62],5);
            this.map.attributionControl.setPrefix(false);
            L.tileLayer(@js(config('address_directory.map_tiles')), {maxZoom:19, attribution:'© OpenStreetMap contributors'}).addTo(this.map);
            this.markers = L.layerGroup().addTo(this.map);
            this.observer = new ResizeObserver(() => this.map?.invalidateSize());
            this.observer.observe(this.$refs.canvas);
            if (this.data) this.draw(true);
        },
        color(p) {
            if (p.status !== 'configured') return this.statusColors[p.status] ?? '#94a3b8';
            const s = p.selected;
            if (this.layer === 'warehouse' && s) return this.warehouseColor(s.warehouse_id);
            if (this.layer === 'time' && s?.days_max !== null) return s.days_max <= 3 ? '#16a34a' : s.days_max <= 7 ? '#d97706' : '#7c3aed';
            if (this.layer === 'price' && s?.price !== null) return s.price <= 3000 ? '#16a34a' : s.price <= 5000 ? '#d97706' : '#7c3aed';
            return this.statusColors[p.status];
        },
        async load() {
            if (this.busy) return;
            if (!this.region) { this.data=null; this.selected=null; this.draw(false); return; }
            this.busy = true; this.error = ''; this.selected = null;
            try {
                this.data = await $wire.coverage(this.region, this.warehouse ? Number(this.warehouse) : null);
                this.draw(true);
            } catch (e) { this.error = 'Не удалось получить покрытие. Повторите запрос.'; this.data = null; this.draw(false); }
            finally { this.busy = false; }
        },
        draw(fit) {
            if (!this.map) return;
            if (this.polygons) this.map.removeLayer(this.polygons);
            this.markers.clearLayers();
            this.polygons = L.geoJSON(this.data?.features ?? [], {
                style: f => ({color:this.color(f.properties), weight:2, fillOpacity:.38}),
                onEachFeature: (f, l) => {
                    const label = document.createElement('span'); label.textContent = f.properties.label;
                    l.bindTooltip(label);
                    l.on('click', () => {this.selected = f.properties;});
                }
            }).addTo(this.map);
            for (const w of this.data?.warehouses ?? []) {
                const label = document.createElement('span'); label.textContent = w.name;
                L.circleMarker([w.latitude,w.longitude], {radius:6,color:this.warehouseColor(w.id),fillOpacity:1}).bindTooltip(label).addTo(this.markers);
            }
            if (fit && this.polygons.getBounds().isValid()) this.map.fitBounds(this.polygons.getBounds(), {padding:[16,16]});
        },
        money(v) { return v === null || v === undefined ? '—' : Number(v).toLocaleString('ru-RU')+' ₽'; },
        destroy() { this.disposed=true; clearTimeout(this.timer); this.observer?.disconnect(); this.map?.remove(); }
    }" class="space-y-4">
        <x-filament::section heading="География настроек" description="Покрытие без учёта товара и остатка. Базовые тарифы не включают услуги, фабричные сроки и доплату за расстояние.">
            <div class="grid gap-4 md:grid-cols-3">
                <label>Регион
                    <x-filament::input.wrapper>
                        <x-filament::input.select x-model="region" x-bind:disabled="busy" x-on:change="load()">
                            <option value="">Выберите регион</option>
                            @foreach($this->regions() as $id => $label)
                                <option value="{{ $id }}">{{ $label }}</option>
                            @endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </label>
                <label>Источник
                    <x-filament::input.wrapper>
                        <x-filament::input.select x-model="warehouse" x-bind:disabled="busy" x-on:change="load()">
                            <option value="">По настроенной очереди</option>
                            @foreach($this->warehouses() as $id => $label)
                                <option value="{{ $id }}">{{ $label }}</option>
                            @endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </label>
                <label>Слой
                    <x-filament::input.wrapper>
                        <x-filament::input.select x-model="layer" x-on:change="draw(false)">
                            <option value="status">Покрытие и запреты</option>
                            <option value="warehouse">Приоритетные склады</option>
                            <option value="price">Базовая стоимость</option>
                            <option value="time">Срок перевозки</option>
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </label>
            </div>
            <div class="mt-4 flex flex-wrap gap-3 text-sm">
                <template x-for="(label, key) in labels" :key="key">
                    <span><span class="inline-block h-3 w-3 rounded" :style="'background:'+statusColors[key]"></span> <span x-text="label"></span></span>
                </template>
            </div>
            <p x-show="layer === 'price'" class="mt-2 text-sm">Стоимость: до 3 000 ₽ — зелёный, до 5 000 ₽ — оранжевый, выше — фиолетовый. Красный — запрет.</p>
            <p x-show="layer === 'time'" class="mt-2 text-sm">Перевозка: до 3 дней — зелёный, до 7 — оранжевый, дольше — фиолетовый. Красный — запрет.</p>
            <div x-show="layer === 'warehouse'" class="mt-2 flex flex-wrap gap-3 text-sm">
                <template x-for="w in data?.warehouses ?? []" :key="w.id">
                    <span><span class="inline-block h-3 w-3 rounded" :style="'background:'+warehouseColor(w.id)"></span> <span x-text="w.name"></span></span>
                </template>
            </div>
            <x-filament::button type="button" x-bind:disabled="busy || !region" x-on:click="load()" class="mt-3">Обновить покрытие</x-filament::button>
            <p x-show="busy" role="status" class="mt-2">Загрузка покрытия…</p>
            <p x-show="error" x-text="error" role="alert" class="mt-2 text-danger-600"></p>
            <p x-show="data && !data.features.length" class="mt-2 text-warning-600">Для региона ещё не загружены сопоставленные границы. Не означает запрет доставки. Используйте настройки направлений и проверку доставки.</p>
            <div wire:ignore x-ref="canvas" style="height:520px;z-index:0;border-radius:8px" class="mt-4"></div>
            <p class="mt-2 text-sm">Границы — импортированный снимок. Цвет показывает условия на уровне выбранной территории. У дочерних населённых пунктов могут быть отдельные исключения; проверяйте конкретный адрес. Фактическое оформление использует адресный справочник, не геометрию карты.</p>
        </x-filament::section>
        <x-filament::section heading="Территория">
            <p x-show="!selected">Выберите территорию на карте или в списке ниже.</p>
            <template x-if="selected">
                <div class="space-y-2">
                    <h3 class="font-semibold" x-text="selected.label"></h3>
                    <p x-text="labels[selected.status]"></p>
                    <p>Совпавшие зоны: <span x-text="selected.zones.join(' → ') || 'Нет'"></span></p>
                    <p>Очередь: <span x-text="selected.priorities.join(' → ') || 'Не задана'"></span></p>
                    <p>Источник границ: <span x-text="selected.source+' · '+selected.source_date"></span></p>
                    <template x-for="d in selected.directions" :key="d.warehouse_id">
                        <div class="rounded-lg border p-3 dark:border-gray-700">
                            <p class="font-medium" x-text="d.warehouse+' — '+labels[d.status]"></p>
                            <p x-show="d.profile" x-text="d.profile"></p>
                            <p x-show="d.price !== null" x-text="'Базовая цена: '+money(d.price)+' · за км: '+money(d.per_km)"></p>
                            <p x-show="d.days_min !== null" x-text="'Перевозка: '+d.days_min+'–'+d.days_max+' дн.'"></p>
                            <p x-show="d.free_threshold !== null && d.free_threshold !== undefined" x-text="'Бесплатно от: '+money(d.free_threshold)"></p>
                            <template x-for="(source, key) in d.rule_sources" :key="key">
                                <p class="text-sm" x-text="fieldLabels[key]+': '+source"></p>
                            </template>
                        </div>
                    </template>
                </div>
            </template>
            <div x-show="data?.features.length" class="mt-4 max-h-60 overflow-y-auto">
                <template x-for="f in data?.features ?? []" :key="f.properties.id">
                    <button type="button" class="block w-full border-b py-2 text-left" x-on:click="selected=f.properties">
                        <span x-text="f.properties.label"></span> — <span x-text="labels[f.properties.status]"></span>
                    </button>
                </template>
            </div>
        </x-filament::section>
    </div>
</x-filament-panels::page>
