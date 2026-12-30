<?php

namespace App\Providers;

use App\Contracts\Gateway\GatewayLoggerInterface;
use App\Models\Inventory\ProductWarehouseStock;
use App\Models\Order\Order;
use App\Models\Payment\PaymentMethod;
use App\Models\Payment\PaymentMethod as AppPaymentMethod;
use App\Models\Product\Color\BaseColor;
use App\Models\Product\Color\ColorElement;
use App\Models\Product\Color\ColorSolution;
use App\Models\Shipping\AdditionalService;
use App\Models\Shipping\Carrier;
use App\Models\Shipping\ShippingLocation;
use App\Models\User;
use App\Observers\ColorSolutionIconObserver;
use App\Observers\ProductWarehouseStockObserver;
use App\Payment\Gateways\RaiffeisenAcquiringGateway;
use App\Payment\Gateways\RaiffeisenEcomGateway;
use App\Payment\Gateways\SberbankAcquiringGateway;
use App\Policies\ColorDictionaryPolicy;
use App\Services\Diagnostics\HttpRequestTrace;
use App\Services\Gateway\DatabaseGatewayLogger;
use App\Services\Inventory\Contracts\InventorySyncInterface;
use App\Services\Inventory\Integrations\Integration1CApiService;
use App\Services\Inventory\StockAvailabilityService;
use App\Services\Inventory\StockService;
use App\Services\Payment\Contracts\PaymentMethodAvailabilityInterface;
use App\Services\Payment\PaymentMethodAvailabilityService;
use App\Services\Payment\RaiffeisenEcomClientFactory;
use App\Services\Payment\RaiffeisenEcomRefundService;
use App\Session\OperatorCacheSessionHandler;
use Filament\Forms\Components\BaseFileUpload;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\ServiceProvider;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Vanilo\Payment\Gateways\NullGateway;
use Vanilo\Payment\PaymentGateways;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(\App\Services\Interior\VisualizationProvider::class, \App\Services\Interior\Generation\GenerationConfiguration::class);
        $this->app->bind(\App\Services\Interior\Generation\ImageProviderTransport::class, \App\Services\Interior\Generation\QwenHttpTransport::class);
        $this->app->bind(\App\Services\Interior\Generation\ResultImageDownloader::class, \App\Services\Interior\Generation\QwenHttpTransport::class);
        $this->app->scoped(\App\Services\Documents\DocumentMediaTransactions::class);
        $this->app->bind(\App\Services\CustomerNotifications\CustomerMailSender::class, \App\Services\CustomerNotifications\OrderMailSender::class);
        $this->app->bind(\App\Services\CustomerNotifications\WebPush\PushTransport::class, \App\Services\CustomerNotifications\WebPush\BrowserPushTransport::class);
        // Регистрируем сервис синхронизации с 1С, если включен
        if (config('services.integration_1c.enabled', false)) {
            $this->app->singleton(InventorySyncInterface::class, function ($app) {
                return new Integration1CApiService();
            });
        }

        // Регистрируем StockService с опциональной синхронизацией
        $this->app->singleton(StockService::class, function ($app) {
            $sync = null;
            if (config('services.integration_1c.enabled', false)) {
                $sync = $app->make(InventorySyncInterface::class);
            }
            return new StockService(
                $sync,
                $app->make(StockAvailabilityService::class),
            );
        });

        // Регистрируем интерфейсы для расчета стоимости доставки и оплаты
        $this->app->singleton(PaymentMethodAvailabilityInterface::class, PaymentMethodAvailabilityService::class);
        $this->app->singleton(GatewayLoggerInterface::class, DatabaseGatewayLogger::class);
        $this->app->singleton(RaiffeisenEcomClientFactory::class);
        $this->app->singleton(RaiffeisenEcomRefundService::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Preserve Sanctum's built-in validity checks; scope pilot tokens to exact routes.
        \Laravel\Sanctum\Sanctum::authenticateAccessTokensUsing([\App\Services\NativePilot\CustomerSession::class, 'authorizeSanctum']);
        foreach ([\Spatie\Permission\Events\RoleAttached::class, \Spatie\Permission\Events\RoleDetached::class, \Spatie\Permission\Events\PermissionAttached::class, \Spatie\Permission\Events\PermissionDetached::class] as $securityEvent) {
            \Illuminate\Support\Facades\Event::listen($securityEvent, static function ($event): void {
                if ($event->model instanceof \App\Models\User && $event->model->exists && \Illuminate\Support\Facades\Schema::hasTable('personal_access_tokens')) {
                    \Illuminate\Support\Facades\DB::transaction(function () use ($event): void {
                        $user = \App\Models\User::query()->lockForUpdate()->find($event->model->id);
                        if ($user) { \App\Services\NativePilot\CustomerSession::revoke($user); }
                    });
                }
            });
        }
        // Эти слушатели работают только в запросе, для которого создана диагностика.
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Routing\Events\RouteMatched::class, function ($event): void {
            HttpRequestTrace::current()?->routeMatched($event->route->uri(), $event->route->getName(), $event->route->parameters());
        });
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\ConnectionEstablished::class, function ($event): void {
            $event->connection->beforeExecuting(function (string $sql): void {
                HttpRequestTrace::current()?->queryStarted($sql);
            });
        });
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\QueryExecuted::class, function ($event): void {
            HttpRequestTrace::current()?->queryFinished($event);
        });
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Http\Client\Events\RequestSending::class, function ($event): void {
            HttpRequestTrace::current()?->outgoingStarted($event->request, $event->request->url(), $event->request->method());
        });
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Http\Client\Events\ResponseReceived::class, function ($event): void {
            HttpRequestTrace::current()?->outgoingFinished($event->request, $event->response->status());
        });
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Http\Client\Events\ConnectionFailed::class, function ($event): void {
            HttpRequestTrace::current()?->outgoingFinished($event->request, null);
        });

        \Filament\Support\Facades\FilamentTimezone::set(config('app.admin_timezone', 'Europe/Moscow'));
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Auth\Events\Login::class, function ($event): void {
            if (request()->hasSession()) {
                request()->session()->put('auth_email_version', (int) $event->user->auth_email_version);
            }
        });
        // A browser opt-in belongs to the current account and device, never another login.
        foreach ([\Illuminate\Auth\Events\Login::class, \Illuminate\Auth\Events\Logout::class] as $authEvent) {
            \Illuminate\Support\Facades\Event::listen($authEvent, function ($event): void {
                $token = request()->cookie(\App\Services\CustomerNotifications\WebPush\PushChannel::COOKIE);
                if ($event->guard === 'web' && \App\Services\CustomerNotifications\WebPush\PushChannel::deviceDigest($token)
                    && \Illuminate\Support\Facades\Schema::hasTable('customer_push_subscriptions')) {
                    app(\App\Services\CustomerNotifications\WebPush\PushChannel::class)->revokeDevice($token);
                }
                $staffToken = request()->cookie(\App\Services\StaffNotifications\WebPush\StaffPushDevices::COOKIE);
                if ($event->guard === 'web' && \App\Services\StaffNotifications\WebPush\StaffPushDevices::deviceDigest($staffToken)
                    && \Illuminate\Support\Facades\Schema::hasTable('staff_push_subscriptions')) {
                    app(\App\Services\StaffNotifications\WebPush\StaffPushDevices::class)->revokeDevice($staffToken);
                }
            });
        }
        \Illuminate\Support\Facades\Session::extend('database', fn ($app) => new \App\Session\OperatorDatabaseSessionHandler(
            $app['db']->connection(config('session.connection')),
            config('session.table'),
            (int) config('session.lifetime'),
            $app,
        ));
        Session::extend('redis', function ($app) {
            $handler = new OperatorCacheSessionHandler(
                clone $app['cache']->store(config('session.store') ?: 'redis'),
                (int) config('session.lifetime'),
            );
            $handler->getCache()->getStore()->setConnection(config('session.connection'));

            return $handler;
        });

        // Delivered only in a successful Livewire response, never on validation failure.
        \Illuminate\Support\Facades\Event::listen(\Filament\Resources\Events\RecordSaved::class, function (\Illuminate\Database\Eloquent\Model $record, array $data, \Filament\Resources\Pages\Page $page): void {
            $page->dispatch('admin-form-saved', componentId: $page->getId());
        });

        foreach ([\App\Models\Pricing\PricingRule::class, \App\Models\Pricing\PricingProductGroup::class, \App\Models\Pricing\PricingCustomerGroup::class] as $pricingModel) {
            \Illuminate\Support\Facades\Gate::policy($pricingModel, \App\Policies\PricingRulePolicy::class);
        }
        Gate::policy(\App\Models\SupportConversation::class, \App\Policies\SupportConversationPolicy::class);
        Gate::policy(Order::class, \App\Policies\OrderPolicy::class);
        Gate::policy(\App\Models\Product\OzonSelectedReview::class, \App\Policies\OzonSelectedReviewPolicy::class);
        Gate::policy(\App\Models\Order\OneClickLead::class, \App\Policies\OneClickLeadPolicy::class);
        foreach ([BaseColor::class, ColorSolution::class, ColorElement::class] as $colorModel) {
            Gate::policy($colorModel, ColorDictionaryPolicy::class);
        }
        foreach ([
            \App\Models\Page\DocumentsPage::class,
            \App\Models\Page\DocumentCategory::class,
            \App\Models\Page\SiteDocument::class,
        ] as $documentModel) {
            Gate::policy($documentModel, \App\Policies\DocumentContentPolicy::class);
        }
        Gate::before(function ($user, string $ability): ?bool {
            if ($user instanceof User && $user->hasSuperAdminRole()) {
                return true;
            }

            return null;
        });

        foreach ([Order::class, User::class, \App\Models\Product\Product::class,
            PaymentMethod::class, \App\Models\Inventory\Warehouse::class,
            \App\Models\Pricing\PricingRule::class, \App\Models\Payment\PaymentRefund::class, \App\Models\Product\ProductCollection::class,
            \App\Models\Product\Category::class, \App\Models\Shipping\WarehouseDeliveryProfile::class, \Vanilo\Payment\Models\PaymentProxy::modelClass()] as $auditedModel) {
            $auditedModel::observe(\App\Observers\ActivityAuditObserver::class);
        }
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Auth\Events\Login::class, function ($event): void {
            $audit = app(\App\Services\Audit\ActivityAudit::class);
            if ($audit->enabled() && $event->user instanceof User && request()->is('office/*', 'livewire/*')) {
                $audit->bestEffort('security', 'admin.login', context: $audit->context($event->user));
            }
        });
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Auth\Events\Logout::class, function ($event): void {
            $audit = app(\App\Services\Audit\ActivityAudit::class);
            if ($audit->enabled() && $event->user instanceof User) {
                $audit->bestEffort('security', 'auth.session_ended', context: $audit->context($event->user));
            }
        });

        ProductWarehouseStock::observe(ProductWarehouseStockObserver::class);
        \Vanilo\Payment\Models\PaymentProxy::modelClass()::observe(\App\Observers\PaidPaymentIdentityObserver::class);
        \Vanilo\Payment\Models\PaymentProxy::modelClass()::observe(\App\Observers\FiscalPaymentObserver::class);
        \App\Models\Payment\PaymentRefund::observe(\App\Observers\FiscalRefundObserver::class);
        Media::observe(ColorSolutionIconObserver::class);
        // SiteDocument uses the configured Spatie observer, so its original
        // file remover cannot run before the owning DB transaction commits.
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\TransactionCommitted::class, static function ($event): void {
            app(\App\Services\Documents\DocumentMediaTransactions::class)->committed($event->connection);
        });
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\TransactionRolledBack::class, static function ($event): void {
            app(\App\Services\Documents\DocumentMediaTransactions::class)->rolledBack($event->connection);
        });

        // Р-4: лимиты частоты на чувствительных эндпоинтах (login — по IP и email).
        RateLimiter::for('auth-strict', fn (Request $r) => Limit::perMinute(10)->by($r->ip() . '|' . mb_strtolower(trim((string) $r->input('email')))));
        RateLimiter::for('auth', fn (Request $r) => Limit::perMinute(20)->by($r->ip()));
        RateLimiter::for('auth-settings', fn (Request $r) => Limit::perMinute(120)->by($r->ip()));
        RateLimiter::for('orders', fn (Request $r) => Limit::perMinute(20)->by($r->ip()));
        RateLimiter::for('sberbank-callback', fn (Request $r) => [
            Limit::perMinute(max(1, min(5000, (int) config('payment.sberbank_acquiring.callback_per_ip', 120))))->by('ip:'.$r->ip()),
            Limit::perMinute(max(1, min(10000, (int) config('payment.sberbank_acquiring.callback_global', 600))))->by('global'),
        ]);
        RateLimiter::for('writes', fn (Request $r) => Limit::perMinute(20)->by($r->ip()));

        foreach (['address-read' => 'read_requests_per_minute', 'address-geo' => 'geo_requests_per_minute'] as $name => $setting) {
            RateLimiter::for($name, fn (Request $request) => Limit::perMinute(
                max(1, (int) config('address_directory.'.$setting))
            )->by($request->user() ? 'user:'.$request->user()->getAuthIdentifier() : 'ip:'.$request->ip())
                ->response(fn (Request $request, array $headers) => response()->json([
                    'message' => 'Слишком много запросов. Повторите после указанного времени ожидания.',
                    'retry_after' => (int) ($headers['Retry-After'] ?? 60),
                ], 429, $headers)));
        }

        // Morph map для Vanilo Payment (payable_type = 'order' → Order::class)
        Relation::morphMap([
            'order' => Order::class,
        ]);

        // Модель способа оплаты — своя (payment_methods таблица проекта)
        \Konekt\Concord\Facades\Concord::registerModel(
            \Vanilo\Payment\Contracts\PaymentMethod::class,
            AppPaymentMethod::class
        );

        // Платёжные шлюзы
        PaymentGateways::register('manual', NullGateway::class);
        PaymentGateways::register('raiffeisen_acquiring', RaiffeisenAcquiringGateway::class);
        PaymentGateways::register('raiffeisen_ecom', RaiffeisenEcomGateway::class);
        PaymentGateways::register('sberbank_acquiring', SberbankAcquiringGateway::class);

        // Устанавливаем русский язык по умолчанию для приложения
        app()->setLocale('ru');

        // Явно указываем модель для параметра address в API роутах, чтобы избежать конфликта с Vanilo
        Route::bind('address', function ($value) {
            return \App\Models\Address\Address::findOrFail($value);
        });

        // Добавляем обратную связь shippingLocations для модели Carrier
        // Это необходимо для работы Filament RelationManager и других компонентов
        Carrier::resolveRelationUsing('shippingLocations', function (Carrier $carrierModel) {
            return $carrierModel->belongsToMany(
                ShippingLocation::class,
                'carrier_shipping_location',
                'carrier_id',
                'shipping_location_id'
            )->withPivot(['base_price', 'free_delivery_threshold', 'delivery_days_min', 'delivery_days_max', 'is_active', 'sort_order'])
                ->withTimestamps()
                ->orderBy('carrier_shipping_location.sort_order');
        });

        // Добавляем обратную связь shippingLocations для модели PaymentMethod
        // Это необходимо для работы Filament RelationManager и других компонентов
        PaymentMethod::resolveRelationUsing('shippingLocations', function (PaymentMethod $paymentMethodModel) {
            return $paymentMethodModel->belongsToMany(
                ShippingLocation::class,
                'payment_method_shipping_location',
                'payment_method_id',
                'shipping_location_id'
            )->withPivot(['is_active', 'sort_order'])
                ->withTimestamps()
                ->orderBy('payment_method_shipping_location.sort_order');
        });

        // Добавляем обратную связь shippingLocations для модели AdditionalService
        // Это необходимо для работы Filament RelationManager и других компонентов
        AdditionalService::resolveRelationUsing('shippingLocations', function (AdditionalService $additionalServiceModel) {
            return $additionalServiceModel->belongsToMany(
                ShippingLocation::class,
                'shipping_location_additional_service',
                'additional_service_id',
                'shipping_location_id'
            )->withPivot(['price', 'is_active', 'sort_order'])
                ->withTimestamps()
                ->orderBy('shipping_location_additional_service.sort_order');
        });

        BaseFileUpload::configureUsing(function (BaseFileUpload $component) {
            $component->appendFiles();
        });
    }
}
