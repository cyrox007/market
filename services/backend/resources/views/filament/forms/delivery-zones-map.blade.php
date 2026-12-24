@php($prefix = substr($getStatePath(), 0, -strlen('_zones_map')))
<div x-data="{
    zones: $wire.entangle('{{ $prefix }}map_candidates'),
    selected: $wire.entangle('{{ $prefix }}map_selected'),
    warehouse: @js($warehousePoint ?? null),
    map: null, layers: null, focus: null, observer: null, timer: null, attempts: 0, failed: false, disposed: false,
    draw() {
        if (!this.map) return;
        this.layers.clearLayers();
        this.focus = L.latLngBounds([]);
        const chosen = (this.selected ?? []).map(String);
        Object.entries(this.zones ?? {}).forEach(([index, zone]) => {
            const active = chosen.includes(String(index));
            const shape = (zone.polygons ?? []).map(rings => rings.map(ring => ring.map(([lon, lat]) => [lat, lon])));
            const polygon = L.polygon(shape, active
                ? {color: '#1e6fd9', weight: 2, fillColor: '#1e6fd9', fillOpacity: 0.25}
                : {color: '#6b7280', weight: 1, dashArray: '4 4', fillOpacity: 0.05})
                .bindTooltip(zone.name + (active ? '' : ' — не выбрана'), {sticky: true})
                .addTo(this.layers);
            if (active || !chosen.length) this.focus.extend(polygon.getBounds());
        });
        if (this.warehouse) {
            L.marker([this.warehouse.latitude, this.warehouse.longitude], {icon: L.divIcon({html: '🏠', className: '', iconSize: [24, 24], iconAnchor: [12, 12]})})
                .bindTooltip('Склад').addTo(this.layers);
        }
    },
    fit() {
        if (this.focus?.isValid()) this.map.fitBounds(this.focus, {padding: [16, 16]});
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
            this.layers = L.featureGroup().addTo(this.map);
            this.$watch('zones', () => { this.draw(); this.fit(); });
            this.$watch('selected', () => this.draw());
            this.observer = new ResizeObserver(() => { this.map.invalidateSize(); this.fit(); });
            this.observer.observe(this.$refs.canvas);
            this.draw();
            this.fit();
        });
    },
    retry() { this.attempts = 0; this.failed = false; this.init(); },
    destroy() { this.disposed = true; clearTimeout(this.timer); this.observer?.disconnect(); this.map?.remove(); }
}">
    <p x-cloak x-show="failed" role="alert">Не удалось загрузить карту. Проверьте соединение. <button type="button" x-on:click="retry()">Повторить</button></p>
    <div wire:ignore x-ref="canvas" style="height: 360px; border-radius: 8px; z-index: 0"></div>
    <p style="margin-top: 8px; font-size: 12px">Синим — зоны этого профиля, пунктиром — остальные зоны файла. Подложка карты загружается из OpenStreetMap.</p>
</div>
