<!doctype html>
<html lang="ru"><head><meta charset="utf-8"></head>
<body style="font-family:Arial,sans-serif;line-height:1.5;color:#222">
{!! \App\Services\Mail\MailTemplateContent::html((string) $customBody) !!}
<p><a href="{{ $staffActionUrl }}" style="display:inline-block;padding:10px 16px;background:#215b95;color:#fff;text-decoration:none;border-radius:4px">Открыть заказ</a></p>
</body></html>
