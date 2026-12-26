<?php

// Только изолированный синтетический HTTP-профиль CI, без внешнего Laravel HTTP.
if (getenv('APP_ENV') !== 'testing' || getenv('DB_HOST') !== '127.0.0.1' || getenv('DB_DATABASE') !== 'activity_audit_ci') {
    http_response_code(503); exit;
}
$public = __DIR__.'/../../public';
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path !== '/' && is_file($public.$path)) { return false; }
define('LARAVEL_START', microtime(true));
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$request = Illuminate\Http\Request::capture();
$app->instance('request', $request);
$app->make(Illuminate\Contracts\Http\Kernel::class)->bootstrap();
// Reproduce hosting PHP GPCS: Laravel sees the process flag, but it does not
// need to be populated in request superglobals. .env.example defaults to false.
if (getenv('SUPPORT_CHAT_BEHAVIOR_SHADOW_ENABLED') === 'true') {
    unset($_SERVER['SUPPORT_CHAT_BEHAVIOR_SHADOW_ENABLED'], $_ENV['SUPPORT_CHAT_BEHAVIOR_SHADOW_ENABLED']);
    // Ensure the Symfony default-env intersection is nonempty even under GPCS.
    $_SERVER['APP_ENV'] = 'testing';
}

Illuminate\Support\Facades\Http::preventStrayRequests();
// Существующий сценарий самовывоза с локальной заглушкой единственного тестового адреса.
Illuminate\Support\Facades\Http::fake(function ($request) {
    if ($request->method() !== 'GET' || basename(parse_url($request->url(), PHP_URL_PATH)) !== 'support-probe-house') {
        throw new RuntimeException('Неожиданный внешний запрос в изолированном checkout профиле.');
    }
    return Illuminate\Support\Facades\Http::response(['target'=>['kind'=>'building','source'=>'gar','externalId'=>'support-probe-house','name'=>'10','latitude'=>52.6,'longitude'=>39.6,'coordinatePrecision'=>'building'], 'path'=>[['kind'=>'region','externalId'=>'region48','name'=>'Липецкая область'],['kind'=>'locality','externalId'=>'city48','name'=>'Липецк']], 'label'=>'Липецк, тестовый дом 10']);
});
// Только тип ошибки и шаблон маршрута; никаких тел, токенов, параметров или traceback.
$app->make(Illuminate\Contracts\Debug\ExceptionHandler::class)->reportable(function (Throwable $failure) use ($request): void {
    $route = $request->route()?->uri() ?? 'unresolved';
    error_log('SUPPORT_FIXTURE_EXCEPTION route='.$route.' class='.$failure::class);
});
// Diagnostic PID only in the already guarded synthetic CLI fixture, never public production.
if (getenv('SUPPORT_INGRESS_CLI_FIXTURE') === 'true') { header('X-Support-Fixture-Worker: '.getmypid()); }
$app->handleRequest($request);
