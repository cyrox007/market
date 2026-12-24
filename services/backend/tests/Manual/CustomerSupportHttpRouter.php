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
Illuminate\Support\Facades\Http::preventStrayRequests();
$app->handleRequest($request);
