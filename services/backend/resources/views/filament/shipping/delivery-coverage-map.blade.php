<div x-data="{
    region: '', warehouse: @js((string) ($this->warehouseContext ?? '')), layer: 'status', busy: false, error: '', selected: null, data: null,
    multi: false, picked: [], profiles: [], profile: '', mode: 'override', basePrice: '', perKm: '', daysMin: '', daysMax: '', preview: null, notice: '',
    map: null, polygons: null, markers: null, timer: null, observer: null, disposed: false, attempts: 0,
    mapState: 'loading', mapError: '', tileWarning: false,
    labels: {configured:'Настроено', blocked:'Запрещено', unconfigured:'Нет настроенного направления', address_required:'Нужен адрес / координаты', no_priority:'Нет заданного приоритета'},
    statusColors: {configured:'#16a34a', blocked:'#dc2626', unconfigured:'#94a3b8', address_required:'#d97706', no_priority:'#64748b'},
    fieldLabels: {base_price:'Базовая цена', price_per_km:'Доплата за км', delivery_days_min:'Срок от', delivery_days_max:'Срок до'},
    warehouseColor(id) { return 'hsl('+((Math.max(0,(this.data?.sources ?? []).findIndex(w => w.id === id))*137.508)%360)+' 65% 43%)'; },
    init() {
        this.$nextTick(() => this.startMap());
    },
    startMap() {
        if (this.disposed || this.map) return;
        clearTimeout(this.timer);
        const canvas = this.$refs.canvas;
        if (!canvas || !canvas.isConnected || !window.L) {
            if (++this.attempts < 40) this.timer = setTimeout(() => this.startMap(), 250);
            else { this.mapState = 'failed'; this.mapError = 'Не удалось загрузить картографическую библиотеку или контейнер.'; }
            return;
        }
        // Filament renders inactive tabs with display:none. Wait until the
        // actual canvas has dimensions; never spend library retries on a hidden tab.
        if (!this.observer) {
            this.observer = new ResizeObserver(() => {
                if (this.disposed || !canvas.clientWidth || !canvas.clientHeight) return;
                if (this.map) this.map.invalidateSize();
                else if (this.mapState !== 'failed') this.startMap();
            });
            this.observer.observe(canvas);
        }
        if (!canvas.clientWidth || !canvas.clientHeight) {
            this.mapState = 'waiting';
            return;
        }
        this.mapError = '';
        this.mapState = 'loading';
        try {
            this.map = L.map(canvas);
            this.map.setView([55.75,37.62],5);
            this.map.attributionControl.setPrefix(false);
            const tiles = L.tileLayer(@js(config('address_directory.map_tiles')), {maxZoom:19, attribution:'© OpenStreetMap contributors'});
            let loaded = 0, failed = 0;
            tiles.on('loading', () => { loaded = 0; failed = 0; });
            tiles.on('tileload', () => { loaded++; });
            tiles.on('tileerror', () => { failed++; this.tileWarning = true; });
            tiles.on('load', () => { this.tileWarning = failed > 0 || loaded === 0; });
            tiles.addTo(this.map);
            this.markers = L.layerGroup().addTo(this.map);
            this.mapState = 'ready';
            this.$nextTick(() => {
                if (this.disposed || !this.map) return;
                this.map.invalidateSize();
                if (this.data) this.draw(true);
            });
        } catch (e) {
            this.map?.remove();
            this.map = null; this.markers = null; this.polygons = null;
            this.mapState = 'failed'; this.mapError = 'Не удалось инициализировать карту. Повторите попытку.';
            console.error('Delivery coverage map initialization failed', e);
        }
    },
    retryMap() {
        if (this.disposed) return;
        clearTimeout(this.timer);
        this.map?.remove();
        this.map = null; this.markers = null; this.polygons = null;
        this.observer?.disconnect(); this.observer = null;
        this.attempts = 0; this.mapError = ''; this.tileWarning = false; this.mapState = 'loading';
        this.init();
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
        this.picked=[]; this.preview=null; this.profiles=[]; this.profile='';
        if (!this.region) { this.data=null; this.selected=null; this.draw(false); return; }
        this.busy = true; this.error = ''; this.selected = null;
        try {
            this.data = await $wire.coverage(this.region, this.warehouse ? Number(this.warehouse) : null);
            if (this.warehouse) this.profiles = await $wire.profiles(Number(this.warehouse));
            this.draw(true);
        } catch (e) { this.error = 'Не удалось получить покрытие. Повторите запрос.'; this.data = null; this.draw(false); }
        finally { this.busy = false; }
    },
    draw(fit) {
        if (!this.map || !this.markers) return;
        if (this.polygons) this.map.removeLayer(this.polygons);
        this.markers.clearLayers();
        this.polygons = L.geoJSON(this.data?.features ?? [], {
            style: f => ({color:this.picked.includes(f.properties.id)?'#0f172a':this.color(f.properties), fillColor:this.color(f.properties), weight:this.picked.includes(f.properties.id)?4:2, dashArray:this.picked.includes(f.properties.id)?'5 3':null, fillOpacity:this.picked.includes(f.properties.id)?.65:.38}),
            onEachFeature: (f, l) => {
                const label = document.createElement('span'); label.textContent = f.properties.label;
                l.bindTooltip(label);
                l.on('click', () => {this.selected = f.properties; if (this.multi) this.toggle(f.properties.id);});
            }
        }).addTo(this.map);
        for (const w of this.data?.warehouses ?? []) {
            const label = document.createElement('span'); label.textContent = w.name;
            L.circleMarker([w.latitude,w.longitude], {radius:6,color:this.warehouseColor(w.id),fillOpacity:1}).bindTooltip(label).addTo(this.markers);
        }
        if (fit && this.polygons.getBounds().isValid()) this.map.fitBounds(this.polygons.getBounds(), {padding:[16,16]});
    },
    toggle(id) {
        if (this.busy || !this.warehouse) return;
        if (this.picked.includes(id)) this.picked=this.picked.filter(x=>x!==id);
        else if (this.picked.length < 50) this.picked=[...this.picked,id];
        else {this.error='Не более 50 территорий за операцию.';return;}
        this.preview=null; this.draw(false);
    },
    payload() {
        return {region:this.region,warehouse:Number(this.warehouse),profile:Number(this.profile),territories:[...this.picked],mode:this.mode,
            base_price:this.basePrice === '' ? null : this.basePrice,price_per_km:this.perKm === '' ? null : this.perKm,delivery_days_min:this.daysMin === '' ? null : this.daysMin,delivery_days_max:this.daysMax === '' ? null : this.daysMax};
    },
    async checkBulk() {
        if (this.busy || !this.profile || !this.picked.length) return;
        this.busy=true;this.error='';this.notice='';this.preview=null;
        try {
            const input=this.payload(); const result=await $wire.previewBulk(input);
            if (result?.ok) this.preview={...result,input}; else this.error=result?.error ?? 'Не удалось проверить изменения.';
        } catch(e) {this.error='Не удалось проверить изменения.';}
        finally {this.busy=false;}
    },
    async saveBulk() {
        if (this.busy || !this.preview) return;
        const plan=this.preview; this.preview=null;this.busy=true;this.error='';
        try {
            const result=await $wire.applyBulk(plan.input,plan.token);
            if (!result?.ok) {this.error=result?.error ?? 'Изменения не сохранены.';return;}
            this.notice='Сохранено территорий: '+result.count+'. Направление: '+result.profile;
            this.busy=false;await this.load();
        } catch(e) {this.error='Не удалось подтвердить сохранение. Обновите карту перед повтором.';}
        finally {this.busy=false;}
    },
    describe(s) { return s.status==='blocked'?'Запрещено':s.status==='configured'?(s.profile ?? 'Настроено'):'Нужен адрес или нет направления'; },
    money(v) { return v === null || v === undefined ? '—' : Number(v).toLocaleString('ru-RU')+' ₽'; },
    destroy() { this.disposed=true; clearTimeout(this.timer); this.observer?.disconnect(); this.map?.remove(); this.map=null; }
}" class="space-y-4"
    x-on:warehouse-delivery-profiles-changed.window="if (warehouse === String($event.detail.warehouseId)) { preview=null; if (region) load(); }"
    x-on:keydown.enter="if ($event.target.matches('input:not([type=checkbox])')) $event.preventDefault()">
    <x-filament::section heading="Карта покрытия доставки" description="Покрытие без учёта товара и остатка. Базовые тарифы не включают услуги, фабричные сроки и доплату за расстояние.">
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
                    <x-filament::input.select x-model="warehouse" x-bind:disabled="busy || @js($this->warehouseContext !== null)" x-on:change="load()">
                        @if($this->warehouseContext === null)
                            <option value="">По настроенной очереди</option>
                        @endif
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
            <template x-for="w in data?.sources ?? []" :key="w.id">
                <span><span class="inline-block h-3 w-3 rounded" :style="'background:'+warehouseColor(w.id)"></span> <span x-text="w.name"></span></span>
            </template>
        </div>
        <x-filament::button type="button" x-bind:disabled="busy || !region" x-on:click="load()" class="mt-3">Обновить покрытие</x-filament::button>
        <p x-show="busy" role="status" class="mt-2">Загрузка покрытия…</p>
        <p x-show="error" x-text="error" role="alert" class="mt-2 text-danger-600"></p>
        <p x-show="data && !data.features.length" class="mt-2 text-warning-600">Для региона ещё не загружены сопоставленные границы. Не означает запрет доставки. Используйте настройки направлений и проверку доставки.</p>
        <div class="mt-3 space-y-2" aria-live="polite">
            <p x-cloak x-show="mapState === 'loading' || mapState === 'waiting'" role="status">Подготовка карты…</p>
            <p x-cloak x-show="mapState === 'failed'" x-text="mapError" role="alert" class="text-danger-600"></p>
            <p x-cloak x-show="tileWarning" role="alert" class="text-warning-600">Не удалось загрузить часть подложки OpenStreetMap. Проверьте соединение или настройки источника карты. Список территорий остаётся доступен.</p>
            <x-filament::button type="button" color="gray" x-cloak x-show="mapState === 'failed' || tileWarning" x-on:click="retryMap()">Повторить загрузку карты</x-filament::button>
        </div>
        <div wire:ignore x-ref="canvas" style="height:520px;width:100%;z-index:0;border-radius:8px" class="mt-4"></div>
        <div class="mt-3 flex flex-wrap items-center gap-3">
            <label><input type="checkbox" x-model="multi" x-bind:disabled="busy || !warehouse" /> Выделять территории на карте</label>
            <span x-text="'Выбрано: '+picked.length"></span>
            <x-filament::button type="button" color="gray" x-bind:disabled="busy || !picked.length" x-on:click="picked=[];preview=null;draw(false)">Снять выделение</x-filament::button>
        </div>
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
                <div class="flex items-center gap-2 border-b py-2">
                    <input type="checkbox" x-bind:disabled="busy || !warehouse" x-bind:checked="picked.includes(f.properties.id)" x-on:change="toggle(f.properties.id)" x-bind:aria-label="f.properties.label" />
                    <button type="button" class="flex-1 text-left" x-on:click="selected=f.properties">
                        <span x-text="f.properties.label"></span> — <span x-text="labels[f.properties.status]"></span>
                    </button>
                </div>
            </template>
        </div>
    </x-filament::section>
    <x-filament::section heading="Массовое редактирование" description="Изменяет исключения одного существующего направления. Выберите склад и территории; остальные правила сохраняются.">
        <p x-show="!warehouse">Для редактирования выберите конкретный склад, а не общую очередь.</p>
        <p x-show="warehouse && !profiles.length">У склада нет активных территориальных направлений. Создайте базовое направление в настройках склада.</p>
        <div x-show="warehouse && profiles.length" class="space-y-3">
            <fieldset x-bind:disabled="busy" class="space-y-3">
                <label class="block">Направление
                    <x-filament::input.wrapper>
                        <x-filament::input.select x-model="profile" x-on:change="preview=null">
                            <option value="">Выберите направление</option>
                            <template x-for="p in profiles" :key="p.id">
                                <option x-bind:value="p.id" x-text="p.name"></option>
                            </template>
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </label>
                <label class="block">Действие
                    <x-filament::input.wrapper>
                        <x-filament::input.select x-model="mode" x-on:change="preview=null">
                            <option value="override">Изменить индивидуальные условия</option>
                            <option value="disabled">Запретить доставку с этого склада</option>
                            <option value="inherit">Удалить индивидуальное правило (наследовать)</option>
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </label>
                <div x-show="mode==='override'" class="grid gap-3 md:grid-cols-2">
                    <label>Базовый тариф, ₽
                        <x-filament::input.wrapper><x-filament::input type="number" min="0" step="0.01" x-model="basePrice" x-on:input="preview=null" /></x-filament::input.wrapper>
                    </label>
                    <label>Доплата за км, ₽
                        <x-filament::input.wrapper><x-filament::input type="number" min="0" step="0.0001" x-model="perKm" x-on:input="preview=null" /></x-filament::input.wrapper>
                    </label>
                    <label>Срок от, дней
                        <x-filament::input.wrapper><x-filament::input type="number" min="0" x-model="daysMin" x-on:input="preview=null" /></x-filament::input.wrapper>
                    </label>
                    <label>Срок до, дней
                        <x-filament::input.wrapper><x-filament::input type="number" min="0" x-model="daysMax" x-on:input="preview=null" /></x-filament::input.wrapper>
                    </label>
                    <p class="text-sm md:col-span-2">Пустые поля оставляют существующие значения. Ноль — явная настройка. Изменение индивидуальных условий заменяет запрет на выбранной территории, но не отменяет запреты родительских зон или других направлений.</p>
                </div>
                <p class="text-sm">Дочерние адреса наследуют новые условия, если у них нет собственных правил. Запрет действует для всех направлений этого склада в указанной территории.</p>
                <x-filament::button type="button" x-bind:disabled="busy || !profile || !picked.length" x-on:click="checkBulk()">Предварительный просмотр</x-filament::button>
            </fieldset>
            <template x-if="preview">
                <div class="space-y-3">
                    <h3 class="font-semibold" x-text="'Будет изменено: '+preview.profile"></h3>
                    <p class="text-sm">Цена и сроки — условия выбранного направления. Статус показывает фактическое покрытие склада на уровне территории, не наличие товара. Вложенные правила сохраняются.</p>
                    <template x-for="row in preview.rows" :key="row.id">
                        <div class="rounded-lg border p-3 dark:border-gray-700">
                            <p class="font-medium" x-text="row.label"></p>
                            <div class="grid gap-3 md:grid-cols-2">
                                <template x-for="side in ['before','after']" :key="side">
                                    <div>
                                        <p class="font-semibold" x-text="side==='before'?'До':'После'"></p>
                                        <p x-text="describe(row[side])"></p>
                                        <p x-show="row[side].price!==null" x-text="money(row[side].price)+' · '+money(row[side].per_km)+'/км'"></p>
                                        <p x-show="row[side].days_min!==null" x-text="row[side].days_min+'–'+row[side].days_max+' дн.'"></p>
                                        <p x-show="row[side].other_profile" class="text-warning-600">Фактически выбрано другое направление.</p>
                                    </div>
                                </template>
                            </div>
                        </div>
                    </template>
                    <x-filament::button type="button" x-bind:disabled="busy" x-on:click="saveBulk()">Подтвердить и сохранить</x-filament::button>
                    <x-filament::button type="button" color="gray" x-on:click="preview=null">Отмена</x-filament::button>
                </div>
            </template>
        </div>
        <p x-show="notice" x-text="notice" role="status" class="mt-3 text-success-600"></p>
        <p x-show="error" x-text="error" role="alert" class="mt-3 text-danger-600"></p>
    </x-filament::section>
</div>
