@push('styles')
<style>
.ct-wrap{display:grid;gap:20px}.ct-card{padding:20px;border:1px solid #8885;border-radius:12px;background:#8881}.ct-card h2{font-size:18px;font-weight:600;margin-bottom:12px}.ct-line{display:flex;gap:12px;align-items:center;flex-wrap:wrap;margin:12px 0}.ct-note{color:#9ca3af;font-size:12px}.ct-warning{padding:14px;border:1px solid #d59c30;border-radius:8px;background:#d59c3015}.ct-stages{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px;margin:16px 0}.ct-stage{padding:14px;background:#8882;border-radius:8px}.ct-stage strong{display:block;font-size:22px}.ct-table{width:100%;border-collapse:collapse}.ct-table th,.ct-table td{text-align:left;padding:12px 10px;border-bottom:1px solid #8884;vertical-align:top}.ct-table th{color:#9ca3af}.ct-input{padding:8px 12px;border:1px solid #8886;border-radius:8px;background:transparent;color:inherit;max-width:100%}.ct-table-scroll{overflow-x:auto}.ct-card details{margin:8px 0}.ct-card pre{max-height:240px;overflow:auto;white-space:pre-wrap;overflow-wrap:anywhere;font-size:12px}
</style>
@endpush
<x-filament-panels::page>
<div class="ct-wrap">
<section class="ct-card">
<h2>Перенос каталога из Ozon и 1С</h2>
<p>Артикул Ozon связывает карточку с кодом 1С. Цена и остатки берутся из 1С. Активные карточки пропускаются.</p>
@can('update products')
@php($ozonConnection = $this->ozonConnectionStatus())
<div class="ct-line" role="status">
@if($ozonConnection['client_id'] !== '' && $ozonConnection['has_api_key'])
<x-filament::badge color="success">Ozon настроен</x-filament::badge>
<span>Client ID: <strong>{{ $ozonConnection['client_id'] }}</strong> · API-ключ сохранён</span>
@else
<x-filament::badge color="warning">Ozon не настроен</x-filament::badge>
<span>Введите Client ID и API-ключ, затем сохраните доступ.</span>
@endif
</div>
<form wire:submit="saveOzonCredentials" class="ct-line">
<label>Client ID Ozon <input class="ct-input" inputmode="numeric" wire:model="ozonClientId"></label>
<label>API-ключ Ozon <input type="password" class="ct-input" autocomplete="new-password" wire:model="ozonApiKey"></label>
<x-filament::button type="submit" color="gray">Сохранить доступ</x-filament::button>
</form>
@error('ozonClientId')<p role="alert">{{ $message }}</p>@enderror
@error('ozonApiKey')<p role="alert">{{ $message }}</p>@enderror
@endcan
<div class="ct-line">
@if($this->canApply(ozon: true))
<x-filament::button wire:click="createOzonRun(true)" wire:loading.attr="disabled" wire:target="createOzonRun" wire:confirm="Запустить импорт в текущий каталог? Новые и обновлённые позиции будут опубликованы. Активные карточки будут пропущены.">Запустить перенос товаров</x-filament::button>
@endif
<x-filament::button color="gray" wire:click="createOzonRun" wire:loading.attr="disabled" wire:target="createOzonRun">Только проверить</x-filament::button>
</div>
</section>
<section class="ct-card">
<h2>Доступ к API остатков</h2>
@if(!$apiConfigured)<p>Чтение каталога API выполняется без токена. Ошибки доступа отображаются в журнале товара.</p>@else<p>Токен сохранён. Ошибки доступа отображаются в журнале товара.</p>@endif
@if($this->canApply())<form wire:submit="saveApiToken" class="ct-line"><input type="password" class="ct-input" wire:model="apiToken" placeholder="Токен api.svetofor-mebel.ru" aria-label="Токен API" autocomplete="new-password"><x-filament::button type="submit" color="gray">Сохранить токен</x-filament::button></form><p class="ct-note">Токен хранится зашифрованным и не выводится в журнал. В чат его присылать не нужно.</p>@endif
@if($notice)<p role="status">{{ $notice }}</p>@endif
</section>
<div class="ct-line">@foreach($runs as $previous)<x-filament::button color="gray" wire:click="selectRun({{ $previous->id }})">{{ $previous->apply_enabled?'Перенос':'Проверка' }} №{{ $previous->id }}</x-filament::button>@endforeach</div>
<livewire:catalog-transfer-progress :run-id="$runId" :key="'transfer-progress-'.($runId ?? 'none')" />
<div class="ct-wrap">
<section class="ct-card">
<h2>3. Товары и замечания</h2>
<div class="ct-line"><input class="ct-input" wire:model.live.debounce.500ms="searchCode" placeholder="Поиск по коду 1С"><select class="ct-input" wire:model.live="statusFilter" aria-label="Статус результата"><option value="work">Товары с кодом sku</option><option value="">Все строки</option>@foreach(['pending'=>'В работе','applied'=>'Сохранено и дополнено','applied_waiting'=>'Сохранено, ожидает API','conflict'=>'Конфликты','error'=>'Ошибки','skipped'=>'Пропущено'] as $key=>$label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select></div>
<div class="ct-table-scroll"><table class="ct-table"><thead><tr><th>Код 1С</th><th>Товар на новом сайте</th><th>Цена</th><th>Состояние</th></tr></thead><tbody>
@forelse($rows as $row)
@php($product=$productsById->get($row->applied_product_id))
@php($report=json_decode($row->result??'{}',true))
<tr wire:key="row-{{ $row->id }}"><td>{{ $row->code?:'—' }}<div class="ct-note">Строка {{ $row->row_number }}</div></td><td>
@if($product)<a href="{{ \App\Filament\Resources\Products\ProductResource::getUrl('edit',['record'=>$product->id]) }}">{{ $product->name }}</a><div class="ct-note">ID {{ $product->id }} · {{ $row->product_created?'Создан':'Обновлён' }}</div>@else{{ $report['ozon_name']??json_decode($row->source??'{}',true)['product_data']['name']??'Не сохранён' }}@endif
</td><td>{{ isset($report['proposed_price']) || $row->price!==null ? number_format((float) ($report['proposed_price']??$row->price),2,',',' ').' ₽' : '—' }}</td><td>{{ $row->message }}
@if($row->assets_result)@php($asset=json_decode($row->assets_result,true))<details><summary>Галерея: обработано {{ count($asset['completed']??[]) }} / {{ count($asset['images']??[]) }} файлов; замечаний {{ count($asset['warnings']??[]) }}</summary><p>{{ $row->assets_done ? 'Обработка завершена' : 'Обработка ещё идёт' }}. Завершение с замечаниями не означает, что все изображения загружены.</p>@foreach($asset['warnings']??[] as $warning)<p>{{ $warning }}</p>@endforeach</details>@endif
<details><summary>Источник и подробности</summary><p>{{ $row->file_name }}, строка {{ $row->row_number }}</p><pre>{{ json_encode(json_decode($row->source??'{}'),JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) }}</pre></details>
@if($row->file_name === 'Ozon и 1С')
@if(isset($report['ozon_model_id']))
@php($members=$ozonGroups->get($report['ozon_model_id'], collect()))
<p>Модель Ozon {{ $report['ozon_model_id'] }} · найдено {{ $members->count() }} из {{ $report['ozon_model_count'] }} предложений
@if(isset($report['ozon_parent_id']))
· <a href="{{ \App\Filament\Resources\Products\ProductResource::getUrl('edit',['record'=>$report['ozon_parent_id']]) }}">Общая карточка</a>
@endif
</p>
@if($members->isNotEmpty())<p class="ct-note">Артикулы: {{ $members->pluck('code')->implode(', ') }}</p>@endif
@endif
@foreach($report['issues']??[] as $issue)<p>{{ $issue }}</p>@endforeach
@if(isset($report['ozon_images']))<p>Фото Ozon: {{ count($report['ozon_images']) }} · складов в снимке 1С: {{ count($report['stocks']) }}</p>@endif
@if(isset($report['ozon_category']))<p>Категория Ozon {{ $report['ozon_category'] }} · {{ $report['taxon_id'] ? 'Категория сайта №'.$report['taxon_id'] : 'Требуется сопоставление категории' }}</p>@endif
@else
@php($api=$report['api']??null)
<details><summary>Данные API: {{ $row->api_applied_at ? 'сохранены в карточке' : (($api['status']??'')==='found' ? 'получены, не сохранены' : 'не получены') }}</summary>
@if(($api['status']??'')==='found')
<p>Код 1С: {{ $api['external_id']??$row->code }}. {{ $row->api_applied_at ? 'Остатки и характеристики сохранены: '.$row->api_applied_at : 'Предварительный просмотр — карточка не изменена.' }}</p>
<p>Производитель из таблицы: {{ json_decode($row->source??'{}',true)['product_data']['manufacturer']??'не указан' }}. Заполненные поля таблицы имеют приоритет над API.</p>
<h4>Склады и остатки ({{ count($api['stocks']??[]) }})</h4>
@forelse($api['stocks']??[] as $stock)<p>{{ $stock['stockName']??$stock['warehouseName']??$stock['name']??'Склад' }} · ID {{ $stock['stockId']??$stock['stock_id']??$stock['warehouseId']??$stock['warehouse_id']??'—' }} · {{ $stock['count']??$stock['quantity']??$stock['stock']??'—' }} шт.</p>@empty<p>API вернул пустой список складских остатков.</p>@endforelse
<h4>Характеристики ({{ count($api['characteristics']??[]) }})</h4>
@forelse($api['characteristics']??[] as $attribute)<p>{{ $attribute['name']??'Характеристика' }}: {{ is_array($attribute['values']??null) ? implode(', ',array_filter($attribute['values'], 'is_scalar')) : ($attribute['values']??'—') }}</p>@empty<p>API вернул пустой список характеристик.</p>@endforelse
<details><summary>Полный ответ API</summary><pre>{{ json_encode($api,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) }}</pre></details>
@else<p>Нет подтверждённого ответа API. {{ $row->message }}</p>@endif
</details>
@php($assetReport=json_decode($row->assets_result??'{}',true))
<details><summary>Категории со старого сайта и результат сопоставления</summary>
@if(!empty($assetReport['category_report']))
@foreach($assetReport['category_report'] as $category)<p>Старый сайт: {{ implode(' → ',array_column($category['old_trail']??[], 'name')) ?: 'названия не получены' }} (путь {{ $category['old_path'] }}).</p><p>Новый сайт: {{ implode('; ',array_map(fn($match)=>implode(' → ',$match['trail']??[$match['name']]),$category['matches']??[])) ?: 'точное совпадение не найдено' }}. {{ $category['assigned'] ? 'Назначена товару.' : 'Не назначена — требуется проверка.' }}</p>@endforeach
@elseif(!empty($report['category_trails']))
@foreach($report['category_trails'] as $trail)<p>Старый сайт: {{ implode(' → ',array_column($trail,'name')) }}.</p>@endforeach
<p>Совпадения на новом сайте: {{ implode('; ',array_map(fn($match)=>implode(' → ',$match['trail']??[$match['name']]),$report['category_candidates']??[])) ?: 'не найдены' }}. Только проверка — категории не назначены.</p>
@else<p>Нет сохранённого отчёта с названиями категорий. Это не подтверждение успешного сопоставления.</p>@endif
@foreach($assetReport['warnings']??[] as $warning)@if(str_contains($warning,'Категория'))<p>{{ $warning }}</p>@endif @endforeach
</details>
@endif
</td></tr>
@empty<tr><td colspan="4">Нет строк для выбранного фильтра.</td></tr>@endforelse
</tbody></table></div>
<nav class="ct-line" aria-label="Страницы результатов"><x-filament::button color="gray" wire:click="previousPage" :disabled="$rows->onFirstPage()">Назад</x-filament::button><span>Страница {{ $rows->currentPage() }} из {{ $rows->lastPage() }} · {{ $rows->total() }} строк</span><x-filament::button color="gray" wire:click="nextPage" :disabled="!$rows->hasMorePages()">Далее</x-filament::button></nav>
<details><summary>Журнал обработки</summary>@foreach($events as $event)<p class="ct-note">{{ $event->created_at }} · {{ $event->code }} · {{ $event->message }}</p>@endforeach</details>
</section>
</div>
</div>
</x-filament-panels::page>
