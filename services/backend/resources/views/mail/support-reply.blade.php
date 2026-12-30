<!doctype html>
<html lang="ru"><head><meta charset="utf-8"></head>
<body style="font-family:Arial,sans-serif;line-height:1.5;color:#222">
{!! \App\Services\Mail\MailTemplateContent::html($customBody) !!}
@if($guest)<p>Откройте переписку в том же браузере, в котором вы обращались к нам.</p>@else<p>Войдите в свой аккаунт, чтобы открыть переписку.</p>@endif
@if($supportUrl)<p><a href="{{ $supportUrl }}">Открыть обращения</a></p>@endif
</body></html>
