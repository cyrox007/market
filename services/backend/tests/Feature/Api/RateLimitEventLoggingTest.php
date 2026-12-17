<?php

namespace Tests\Feature\Api;

use App\Http\Middleware\LogApiRateLimitExceeded;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Mockery;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class RateLimitEventLoggingTest extends TestCase
{
    public function test_api_429_is_logged_with_route_and_hashed_client_only(): void
    {
        config(['app.key' => 'test-app-key']);

        $request = Request::create(
            '/api/v1/auth/login?email=private@example.com',
            'POST',
            [],
            [],
            [],
            ['REMOTE_ADDR' => '203.0.113.10'],
        );
        $route = new class
        {
            public function uri(): string
            {
                return 'api/v1/auth/login';
            }

            public function getName(): string
            {
                return 'api.auth.login';
            }

            public function gatherMiddleware(): array
            {
                return ['throttle:auth-strict'];
            }
        };
        $request->setRouteResolver(fn () => $route);

        $logger = Mockery::mock();
        Log::shouldReceive('channel')
            ->once()
            ->with('rate_limits')
            ->andReturn($logger);
        $logger->shouldReceive('warning')
            ->once()
            ->with('api.rate_limit.exceeded', Mockery::on(function (array $context): bool {
                $serialized = json_encode($context);

                return $context['route'] === 'api.auth.login'
                    && $context['route_uri'] === 'api/v1/auth/login'
                    && $context['method'] === 'POST'
                    && $context['limiter'] === 'auth-strict'
                    && $context['client_type'] === 'ip'
                    && $context['client_hash'] === hash_hmac('sha256', 'ip:203.0.113.10', 'test-app-key')
                    && $context['retry_after'] === '45'
                    && ! str_contains((string) $serialized, '203.0.113.10')
                    && ! str_contains((string) $serialized, 'private@example.com');
            }));

        $response = new Response('Too Many Requests', 429, ['Retry-After' => '45']);
        $returned = (new LogApiRateLimitExceeded())->handle($request, fn () => $response);

        $this->assertSame($response, $returned);
    }

    public function test_authenticated_client_is_hashed_without_logging_user_id(): void
    {
        config(['app.key' => 'test-app-key']);

        $request = Request::create(
            '/api/v1/address-directory/regions',
            'GET',
            [],
            [],
            [],
            ['REMOTE_ADDR' => '203.0.113.20'],
        );
        $request->setUserResolver(fn () => new class
        {
            public function getAuthIdentifier(): int
            {
                return 42;
            }
        });
        $route = new class
        {
            public function uri(): string
            {
                return 'api/v1/address-directory/regions';
            }

            public function getName(): string
            {
                return 'api.address-directory.regions';
            }

            public function gatherMiddleware(): array
            {
                return ['throttle:address-read'];
            }
        };
        $request->setRouteResolver(fn () => $route);

        $logger = Mockery::mock();
        Log::shouldReceive('channel')->once()->with('rate_limits')->andReturn($logger);
        $logger->shouldReceive('warning')
            ->once()
            ->with('api.rate_limit.exceeded', Mockery::on(function (array $context): bool {
                $publicFields = array_diff_key($context, ['client_hash' => true]);

                return $context['client_type'] === 'user'
                    && $context['client_hash'] === hash_hmac('sha256', 'user:42', 'test-app-key')
                    && ! array_key_exists('user_id', $context)
                    && ! array_key_exists('ip', $context)
                    && ! str_contains((string) json_encode($publicFields), '42');
            }));

        (new LogApiRateLimitExceeded())->handle(
            $request,
            fn () => new Response('Too Many Requests', 429, ['Retry-After' => '20']),
        );
    }

    public function test_ip_scoped_limiter_keeps_ip_identity_for_authenticated_users(): void
    {
        config(['app.key' => 'test-app-key']);

        $request = Request::create(
            '/api/v1/orders',
            'POST',
            [],
            [],
            [],
            ['REMOTE_ADDR' => '203.0.113.21'],
        );
        $request->setUserResolver(fn () => new class
        {
            public function getAuthIdentifier(): int
            {
                return 42;
            }
        });
        $route = new class
        {
            public function uri(): string
            {
                return 'api/v1/orders';
            }

            public function getName(): string
            {
                return 'api.orders.store';
            }

            public function gatherMiddleware(): array
            {
                return ['throttle:orders'];
            }
        };
        $request->setRouteResolver(fn () => $route);

        $logger = Mockery::mock();
        Log::shouldReceive('channel')->once()->with('rate_limits')->andReturn($logger);
        $logger->shouldReceive('warning')
            ->once()
            ->with('api.rate_limit.exceeded', Mockery::on(function (array $context): bool {
                return $context['limiter'] === 'orders'
                    && $context['client_type'] === 'ip'
                    && $context['client_hash'] === hash_hmac('sha256', 'ip:203.0.113.21', 'test-app-key');
            }));

        (new LogApiRateLimitExceeded())->handle(
            $request,
            fn () => new Response('Too Many Requests', 429, ['Retry-After' => '20']),
        );
    }

    public function test_numeric_throttle_keeps_ip_identity_for_authenticated_users(): void
    {
        config(['app.key' => 'test-app-key']);

        $request = Request::create(
            '/api/v1/auth/email/change',
            'POST',
            [],
            [],
            [],
            ['REMOTE_ADDR' => '203.0.113.22'],
        );
        $request->setUserResolver(fn () => new class
        {
            public function getAuthIdentifier(): int
            {
                return 42;
            }
        });
        $route = new class
        {
            public function uri(): string
            {
                return 'api/v1/auth/email/change';
            }

            public function getName(): string
            {
                return 'api.auth.email.change';
            }

            public function gatherMiddleware(): array
            {
                return ['Illuminate\\Routing\\Middleware\\ThrottleRequests:6,1'];
            }
        };
        $request->setRouteResolver(fn () => $route);

        $logger = Mockery::mock();
        Log::shouldReceive('channel')->once()->with('rate_limits')->andReturn($logger);
        $logger->shouldReceive('warning')
            ->once()
            ->with('api.rate_limit.exceeded', Mockery::on(function (array $context): bool {
                return $context['limiter'] === '6,1'
                    && $context['client_type'] === 'ip'
                    && $context['client_hash'] === hash_hmac('sha256', 'ip:203.0.113.22', 'test-app-key');
            }));

        (new LogApiRateLimitExceeded())->handle(
            $request,
            fn () => new Response('Too Many Requests', 429, ['Retry-After' => '20']),
        );
    }

    public function test_non_429_responses_are_not_logged(): void
    {
        $request = Request::create('/api/v1/products?search=private', 'GET');
        Log::shouldReceive('channel')->never();

        $response = new Response('OK', 200);
        $returned = (new LogApiRateLimitExceeded())->handle($request, fn () => $response);

        $this->assertSame($response, $returned);
    }
}
