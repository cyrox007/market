<?php

require __DIR__.'/AndroidPilotFixtureGuard.php';
try {androidPilotFixtureGuard();}catch(Throwable){http_response_code(503);exit;}
$path=parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH);
if(!is_string($path)||!preg_match('#\A/api/v1/native-pilot/(?:login|logout|me|orders(?:/[1-9][0-9]*)?|notifications(?:/summary|/[1-9][0-9]*/read)?|settings)\z#D',$path)){http_response_code(404);exit;}
define('LARAVEL_START',microtime(true));
require __DIR__.'/../../vendor/autoload.php';
$app=require __DIR__.'/../../bootstrap/app.php';
$request=Illuminate\Http\Request::capture();$app->instance('request',$request);
$app->make(Illuminate\Contracts\Http\Kernel::class)->bootstrap();
Illuminate\Support\Facades\Http::preventStrayRequests();
Illuminate\Support\Facades\Mail::fake();Illuminate\Support\Facades\Queue::fake();
$app->make(Illuminate\Contracts\Debug\ExceptionHandler::class)->reportable(function(Throwable $failure):void{error_log('ANDROID_PILOT_FIXTURE_ERROR '.get_class($failure));})->stop();
$app->handleRequest($request);
