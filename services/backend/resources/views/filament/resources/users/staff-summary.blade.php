@php
    use App\Filament\Resources\ActivityAudit\ActivityAuditPresentation as Audit;
    use App\Filament\Resources\ActivityAudit\ActivityAuditResource;
    use App\Filament\Resources\Orders\OrderResource;
    use App\Models\Order\OrderStatus;
@endphp

<div class="space-y-6">
    @if ($canSeeAudit)
        <x-filament::section heading="Последние действия сотрудника">
            <x-slot name="afterHeader">
                <x-filament::link :href="ActivityAuditResource::getUrl('index', ['filters' => ['actor' => ['id' => $staffId, 'only_actor' => 1]]])">
                    Все действия сотрудника
                </x-filament::link>
            </x-slot>
            @if ($events->isEmpty())
                <p>В журнале пока нет записей о действиях сотрудника.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="text-start">
                                <th scope="col" class="p-2 text-start">Дата</th>
                                <th scope="col" class="p-2 text-start">Действие</th>
                                <th scope="col" class="p-2 text-start">Объект</th>
                                <th scope="col" class="p-2 text-start">Результат</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($events as $event)
                                <tr class="border-t border-gray-200 dark:border-white/10">
                                    <td class="whitespace-nowrap p-2">{{ $event->created_at?->format('d.m.Y H:i') }}</td>
                                    <td class="p-2">{{ Audit::action($event) }}</td>
                                    <td class="p-2">{{ Audit::subject($event) ?? '—' }}</td>
                                    <td class="p-2">{{ Audit::RESULTS[$event->result] ?? $event->result }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-filament::section>
    @endif

    @if ($canSeeOrders)
        <x-filament::section heading="Последние заказы сотрудника">
            @if ($orders->isEmpty())
                <p>Заказов пока нет.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr>
                                <th scope="col" class="p-2 text-start">Заказ</th>
                                <th scope="col" class="p-2 text-start">Дата</th>
                                <th scope="col" class="p-2 text-start">Статус</th>
                                <th scope="col" class="p-2 text-start">Сумма</th>
                                <th scope="col" class="p-2 text-start">Участие сотрудника</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($orders as $order)
                                <tr class="border-t border-gray-200 dark:border-white/10">
                                    <td class="p-2">
                                        @if (OrderResource::canEdit($order))
                                            <a class="text-primary-600 underline dark:text-primary-400" href="{{ OrderResource::getUrl('edit', ['record' => $order]) }}">{{ $order->number }}</a>
                                        @else
                                            {{ $order->number }}
                                        @endif
                                    </td>
                                    <td class="whitespace-nowrap p-2">{{ $order->created_at?->format('d.m.Y H:i') }}</td>
                                    <td class="p-2">{{ OrderStatus::tryFrom($order->status)?->label() ?? $order->status }}</td>
                                    <td class="whitespace-nowrap p-2">{{ number_format((float) $order->total, 2, ',', ' ') }} ₽</td>
                                    <td class="p-2">{{ (int) $order->user_id === (int) $staffId ? 'Личный заказ' : 'Создан сотрудником' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-filament::section>
    @endif
</div>
