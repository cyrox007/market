{!! \App\Services\Mail\MailTemplateContent::plainText((string) ($customBody ?: ($fallbackBody ?? ''))) !!}

@if(!empty($orderFactUrl))Открыть заказ: {{ $orderFactUrl }}@endif
