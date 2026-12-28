{!! \App\Services\Mail\MailTemplateContent::plainText($customBody) !!}

@if($guest)Откройте переписку в том же браузере, в котором вы обращались к нам.
@else Войдите в свой аккаунт, чтобы открыть переписку.
@endif
@if($supportUrl)Открыть обращения: {{ $supportUrl }}@endif
