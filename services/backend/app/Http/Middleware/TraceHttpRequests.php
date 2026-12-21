<?php

namespace App\Http\Middleware;

use App\Services\Diagnostics\HttpRequestTrace;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class TraceHttpRequests
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('http_diagnostics.enabled') || ! $request->is('office', 'office/*', 'livewire/*', 'api/*')) {
            return $next($request);
        }
        $trace = new HttpRequestTrace($request);
        $request->attributes->set(HttpRequestTrace::ATTRIBUTE, $trace);
        if (! app()->runningInConsole()) {
            register_shutdown_function($trace->shutdown(...));
        }
        try {
            $response = $next($request);
            $response->headers->set('X-Request-ID', $trace->id());

            return $response;
        } catch (Throwable $error) {
            $trace->exception($error);
            throw $error;
        }
    }

    public function terminate(Request $request, Response $response): void
    {
        $trace = $request->attributes->get(HttpRequestTrace::ATTRIBUTE);
        if ($trace instanceof HttpRequestTrace) {
            $trace->finish($response->getStatusCode());
        }
    }
}
