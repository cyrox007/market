<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prependToPriorityList(
            \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            \App\Http\Middleware\EnsureAccountEmailSession::class,
        );
        $middleware->prepend(\App\Http\Middleware\DiagnoseOperatorRequests::class);
        $middleware->prepend(\App\Http\Middleware\TraceHttpRequests::class);
        // Public cache hint only; grants themselves remain in the server session.
        $middleware->encryptCookies(except: ['has_private_offer']);
        // Р-4: за reverse-proxy берём реальный IP клиента из X-Forwarded-For,
        // иначе rate limiting схлопнет всех в один IP (адрес прокси) и даст ложные 429.
        $middleware->trustProxies(
            at: '*',
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_PROTO
                | Request::HEADER_X_FORWARDED_PORT,
        );

        // CORS middleware применяется глобально для всех API запросов
        $middleware->web(append: [
            \App\Http\Middleware\EnsureAccountEmailSession::class,
        ], replace: [
            \Illuminate\Session\Middleware\StartSession::class => \App\Http\Middleware\StartBlockingSession::class,
        ]);

        $middleware->api(prepend: [
            \App\Http\Middleware\LogApiRateLimitExceeded::class,
            \Illuminate\Http\Middleware\HandleCors::class,
            \App\Http\Middleware\MeasureApiTiming::class,
            \App\Http\Middleware\PublicReferenceCache::class,
            \App\Http\Middleware\ApiJsonEncoding::class,
        ]);

        // Create a custom middleware group for API routes that need sessions
        // CORS должен применяться до session middleware
        $middleware->group('api-session', [
            \App\Http\Middleware\StartBlockingSession::class,
            \Illuminate\Cookie\Middleware\EncryptCookies::class,
            \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            \App\Http\Middleware\EnsureAccountEmailSession::class,
            \App\Http\Middleware\AuditUserActivity::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Единый JSON-формат ошибок API; CORS-заголовки навешивает HandleCors (config/cors.php).
        $exceptions->render(function (\Throwable $e, $request) {
            $privateCustomerApi = $request->is('api/v1/native-pilot/*', 'api/v1/notifications', 'api/v1/notifications/*', 'api/v1/support/*', 'api/v1/newsletter/confirm', 'api/v1/interior-preparations', 'api/v1/interior-preparations/*');
            $isProductExportValidation = $e instanceof ValidationException
                && $request->is('api/v1/integration/1c/products');

            if ($request->is('api/*') && ($request->expectsJson() || $isProductExportValidation)) {
                if ($e instanceof \Illuminate\Http\Exceptions\HttpResponseException) {
                    $response = $e->getResponse();
                    if ($privateCustomerApi) { $response->headers->set('Cache-Control', 'private, no-store'); $response->headers->set('Vary', 'Cookie, Authorization'); }
                    return $response;
                }
                $status = 500;
                $payload = [
                    'message' => $e->getMessage() ?: 'Server Error',
                ];

                if ($e instanceof ValidationException) {
                    $status = $e->status;
                    $payload = [
                        'message' => $e->getMessage() ?: 'The given data was invalid.',
                        'errors' => $e->errors(),
                    ];
                } elseif ($e instanceof AuthenticationException) {
                    $status = 401;
                } elseif ($e instanceof HttpExceptionInterface) {
                    $status = $e->getStatusCode();
                }

                if ($privateCustomerApi) {
                    $payload['message'] = match (true) {
                        $status === 401 => 'Требуется вход в аккаунт.',
                        $status === 404 => 'Запись отсутствует или недоступна.',
                        $status >= 500 => 'Сервис временно недоступен. Повторите позже.',
                        default => $payload['message'],
                    };
                }
                $response = response()->json($payload, $status, $e instanceof HttpExceptionInterface ? $e->getHeaders() : []);
                if ($privateCustomerApi) { $response->headers->set('Cache-Control', 'private, no-store'); $response->headers->set('Vary', 'Cookie, Authorization'); }
                return $response;
            }
        });
    })->create();
