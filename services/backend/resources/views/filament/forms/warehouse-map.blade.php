@php($prefix = substr($getStatePath(), 0, -strlen('_warehouse_map')))
<div x-data="{
    lat: $wire.entangle('{{ $prefix }}latitude'),
    lon: $wire.entangle('{{ $prefix }}longitude'),
    centre: $wire.entangle('{{ $prefix }}map_centre'),
    manualNumber: {{ ($manualAddress ?? false) ? '$wire.entangle(\''.$prefix.'manual_address.number\')' : 'null' }},
    manualLat: {{ ($manualAddress ?? false) ? '$wire.entangle(\''.$prefix.'manual_address.latitude\')' : 'null' }},
    manualLon: {{ ($manualAddress ?? false) ? '$wire.entangle(\''.$prefix.'manual_address.longitude\')' : 'null' }},
    usesManual() { return this.manualNumber != null && String(this.manualNumber).trim() !== ''; },
    point() { return this.usesManual() ? [this.manualLat, this.manualLon] : [this.lat, this.lon]; },
    pointReady() { return this.point().every(value => value != null && value !== ''); },
    setPoint(lat, lon) {
        if (this.usesManual()) { this.manualLat = lat; this.manualLon = lon; }
        else { this.lat = lat; this.lon = lon; }
    },
    map: null, marker: null, observer: null, timer: null, attempts: 0, failed: false, disposed: false,
    sync() {
        if (!this.map) return;
        const valid = this.pointReady();
        if (valid) {
            const point = this.point().map(Number);
            if (!this.marker) {
                this.marker = L.marker(point, {draggable: true, icon: L.divIcon({html: '📍', className: '', iconSize: [28, 36], iconAnchor: [14, 36]})}).addTo(this.map);
                this.marker.on('dragend', () => { const p = this.marker.getLatLng(); this.setPoint(p.lat,p.lng); });
            }
            this.marker.setLatLng(point);
            this.map.setView(point, 17);
        } else {
            if (this.marker) { this.map.removeLayer(this.marker); this.marker = null; }
            if (this.centre?.bounds) this.map.fitBounds(this.centre.bounds, {padding: [24, 24], maxZoom: this.centre.zoom ?? 16});
            else if (this.centre?.point) this.map.setView(this.centre.point, this.centre.zoom ?? 12);
            else if (Array.isArray(this.centre)) this.map.setView(this.centre, 12);
            else this.map.setView([55.75, 37.62], 5);
        }
    },
    init() {
        this.$nextTick(() => {
            if (this.disposed || this.map) return;
            if (!window.L) {
                if (++this.attempts < 40) this.timer = setTimeout(() => this.init(), 250);
                else this.failed = true;
                return;
            }
            this.failed = false;
            this.map = L.map(this.$refs.canvas).setView([55.75, 37.62], 5);
            this.map.attributionControl.setPrefix(false);
            L.tileLayer(@js(config('address_directory.map_tiles')), {maxZoom: 19, attribution: '© OpenStreetMap contributors'}).addTo(this.map);
            this.map.on('click', (e) => { this.setPoint(e.latlng.lat,e.latlng.lng); this.sync(); });
            this.$watch('lat', () => this.sync());
            this.$watch('lon', () => this.sync());
            this.$watch('manualNumber', () => this.sync());
            this.$watch('manualLat', () => this.sync());
            this.$watch('manualLon', () => this.sync());
            this.$watch('centre', () => this.sync());
            this.observer = new ResizeObserver(() => this.map.invalidateSize());
            this.observer.observe(this.$refs.canvas);
            this.sync();
        });
    },
    retry() { this.attempts = 0; this.failed = false; this.init(); },
    destroy() { this.disposed = true; clearTimeout(this.timer); this.observer?.disconnect(); this.map?.remove(); }
}">
    <p x-cloak x-show="failed" role="alert">Не удалось загрузить карту. Проверьте соединение. <button type="button" x-on:click="retry()">Повторить</button></p>
    <p style="margin-bottom: 8px" x-text="pointReady() ? 'Точка адреса задана. Проверьте положение: сопоставление здания может быть неточным. При необходимости перетащите метку.' : (centre?.message ?? 'Выберите регион, населённый пункт, улицу и дом. Если координат здания нет, укажите точку на карте.')"></p>
    <div wire:ignore x-ref="canvas" style="height: 320px; border-radius: 8px; z-index: 0"></div>
    <p style="margin-top: 8px; font-size: 12px">Подложка карты загружается из OpenStreetMap. Центр населённого пункта не сохраняется как точка адреса.</p>
</div>
