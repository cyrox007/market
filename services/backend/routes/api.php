<?php

use App\Http\Controllers\Api\AboutController;
use App\Http\Controllers\Api\AddressController;
use App\Http\Controllers\Api\ArticleController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CartController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\CompareController;
use App\Http\Controllers\Api\ContactController;
use App\Http\Controllers\Api\CountersController;
use App\Http\Controllers\Api\NewsletterController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\PaymentMethodController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\RaiffeisenCallbackController;
use App\Http\Controllers\Api\RaiffeisenEcomCallbackController;
use App\Http\Controllers\Api\RegionController;
use App\Http\Controllers\Api\ReviewController;
use App\Http\Controllers\Api\RoomController;
use App\Http\Controllers\Api\SberbankCallbackController;
use App\Http\Controllers\Api\SliderController;
use App\Http\Controllers\Api\StockSettingsController;
use App\Http\Controllers\Api\StoreController;
use App\Http\Controllers\Api\WishlistController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

// API v1 routes
Route::prefix('v1')->group(function () {
    // Explicit, default-off Android technical pilot. No browser session middleware.
    Route::prefix('native-pilot')->name('native-pilot.')->middleware([\App\Http\Middleware\NativePilotGate::class])->group(function () {
        $pilot = \App\Http\Controllers\Api\NativePilotController::class;
        Route::post('/login', [$pilot, 'login'])->middleware(['throttle:auth-strict', 'throttle:30,1'])->name('login');
        Route::middleware([\App\Http\Middleware\NativePilotSession::class, 'throttle:60,1'])->group(function () use ($pilot) {
            Route::get('/me', [$pilot, 'me'])->name('me');
            Route::post('/logout', [$pilot, 'logout'])->name('logout');
            Route::get('/orders', [$pilot, 'orders'])->name('orders');
            Route::get('/orders/{id}', [$pilot, 'order'])->whereNumber('id')->name('order');
            Route::get('/notifications', [\App\Http\Controllers\Api\CustomerNotificationController::class, 'index'])->name('notifications');
            Route::get('/notifications/summary', [\App\Http\Controllers\Api\CustomerNotificationController::class, 'summary'])->name('summary');
            Route::put('/notifications/{id}/read', [\App\Http\Controllers\Api\CustomerNotificationController::class, 'read'])->where('id', '[1-9][0-9]{0,19}')->name('read');
            Route::get('/settings', [$pilot, 'settings'])->name('settings');
            Route::put('/settings', [$pilot, 'updateSettings'])->name('settings.update');
        });
    });

    // Authenticated machine webhook; no customer session or implicit account link.
    Route::post('/integration/telegram/{telegramProfile}/webhook', \App\Http\Controllers\Api\TelegramWebhookController::class)
        ->where('telegramProfile', 'test|production')->middleware('throttle:120,1');

    // Machine-only READ endpoint; never use session/customer authentication.
    Route::get('/integration/1c/orders', [\App\Http\Controllers\Api\OneCOrdersReadController::class, 'index'])
        ->middleware([\App\Http\Middleware\AuthorizeOneCOrdersRead::class]);

    // Catalog read is independent of permission to read and update orders.
    Route::get('/integration/1c/products', [\App\Http\Controllers\Api\OneCProductsReadController::class, 'index'])
        ->middleware([\App\Http\Middleware\AuthorizeOneCOrdersRead::class.':'.\App\Services\Integration\OneCOrdersAccessTokens::READ_PRODUCTS_ABILITY]);

    // Подтверждение выгрузки 1С. Право записи отдельно от GET.
    Route::post('/integration/1c/orders/status',
        [\App\Http\Controllers\Api\OneCOrderStatusController::class, 'update'])
        ->middleware([\App\Http\Middleware\AuthorizeOneCOrderStatusWrite::class]);

    // Explicit, isolated 1C fixture contract. No access to working orders.
    Route::prefix('/integration/1c/test')->middleware([\App\Http\Middleware\EnableOneCTestOrders::class])->group(function (): void {
        Route::get('/orders', [\App\Http\Controllers\Api\OneCTestOrdersController::class, 'index'])
            ->middleware([\App\Http\Middleware\AuthorizeOneCOrdersRead::class.':'.\App\Services\Integration\OneCOrdersAccessTokens::TEST_READ_ABILITY]);
        Route::post('/orders/status', [\App\Http\Controllers\Api\OneCTestOrdersController::class, 'update'])
            ->middleware([\App\Http\Middleware\AuthorizeOneCOrdersRead::class.':'.\App\Services\Integration\OneCOrdersAccessTokens::TEST_WRITE_ABILITY]);
    });

    Route::post('/address-directory/detect', [\App\Http\Controllers\Api\AddressDirectoryController::class, 'detect'])->middleware('throttle:address-geo');
    Route::get('/address-directory/status', [\App\Http\Controllers\Api\AddressDirectoryController::class, 'status'])->middleware('throttle:address-read');
    Route::get('/address-directory/hierarchy/{externalId}', [\App\Http\Controllers\Api\AddressDirectoryController::class, 'hierarchy'])->middleware('throttle:address-read');
    Route::get('/address-directory/{level}', [\App\Http\Controllers\Api\AddressDirectoryController::class, 'index'])
        ->where('level', 'regions|localities|streets|buildings')->middleware('throttle:address-read');
    // Public routes - auth endpoints require session middleware for cookie-based auth
    Route::middleware(['api-session'])->prefix('auth')->group(function () {
        Route::post('/email/confirm', [\App\Http\Controllers\Api\AccountEmailController::class, 'confirm'])->middleware('throttle:10,1');
        Route::get('/settings', \App\Http\Controllers\Api\PublicAuthSettingsController::class)->middleware('throttle:auth-settings');
        Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:auth');
        Route::post('/register/start', [AuthController::class, 'startRegistration'])->middleware('throttle:auth');
        Route::post('/register/resend', [AuthController::class, 'resendRegistrationCode'])->middleware('throttle:auth');
        Route::post('/register/verify', [AuthController::class, 'verifyRegistration'])->middleware('throttle:auth');
        Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:auth-strict');
        Route::post('/password/forgot', [AuthController::class, 'forgotPassword'])->middleware('throttle:auth-strict');
        Route::post('/password/reset', [AuthController::class, 'resetPassword'])->middleware('throttle:auth-strict');
    });

    Route::middleware(['api-session', 'throttle:60,1'])->prefix('support')->group(function () {
        $chat = \App\Http\Controllers\Api\SupportChatController::class;
        Route::post('/session', [$chat, 'session']);
        Route::get('/conversations', [$chat, 'index']);
        Route::post('/conversations', [$chat, 'store']);
        Route::get('/conversations/{id}/messages', [$chat, 'messages'])->whereNumber('id');
        Route::post('/conversations/{id}/messages', [$chat, 'message'])->whereNumber('id');
        Route::post('/conversations/{id}/read', [$chat, 'read'])->whereNumber('id');
    });

    // Categories (public)
    Route::prefix('categories')->group(function () {
        Route::get('/', [CategoryController::class, 'index']);
        Route::get('/tree', [CategoryController::class, 'tree']);
        Route::get('/{slug}', [CategoryController::class, 'show']);
    });

    // Rooms (public) — вторая таксономия каталога (комнаты)
    Route::prefix('rooms')->group(function () {
        Route::get('/', [RoomController::class, 'index']);
        Route::get('/tree', [RoomController::class, 'tree']);
        Route::get('/{slug}', [RoomController::class, 'show']);
    });

    // Products (public)
    Route::get('/manufacturers', \App\Http\Controllers\Api\ManufacturerValuesController::class);
    Route::middleware(['api-session', \App\Http\Middleware\PricingCustomerContext::class])->prefix('products')->group(function () {
        Route::get('/', [ProductController::class, 'index']);
        Route::get('/count', [ProductController::class, 'count']);
        Route::get('/filters', [ProductController::class, 'filters']);
        Route::get('/featured', [ProductController::class, 'featured']);
        Route::get('/new', [ProductController::class, 'new']);
        Route::get('/sale', [ProductController::class, 'sale']);
        Route::get('/search', [ProductController::class, 'search']);
        Route::get('/collections/{slug}', [ProductController::class, 'collection']);
        Route::get('/{id}/visualization-reference', [ProductController::class, 'visualizationReference'])->where('id', '[1-9][0-9]{0,17}')->middleware('throttle:20,1');
        Route::get('/{id}/bundle', [ProductController::class, 'bundle']);
        Route::get('/{id}/related', [ProductController::class, 'related']);
        Route::get('/{id}/ozon-selected-reviews', [ProductController::class, 'ozonSelectedReviews']);
        Route::get('/{productId}/reviews', [ReviewController::class, 'index']);
        Route::post('/{productId}/reviews', [ReviewController::class, 'store'])->middleware('throttle:writes');
        Route::get('/{slug}', [ProductController::class, 'show']);
    });

    // Sliders (public)
    Route::prefix('sliders')->group(function () {
        Route::get('/', [SliderController::class, 'index']);
        Route::get('/home', [SliderController::class, 'home']);
        Route::get('/{slug}', [SliderController::class, 'show']);
    });

    // Articles/News (public)
    Route::prefix('articles')->group(function () {
        Route::get('/', [ArticleController::class, 'index']);
        Route::get('/{slug}', [ArticleController::class, 'show']);
    });

    // Stores (public)
    Route::prefix('stores')->group(function () {
        Route::get('/', [StoreController::class, 'index']);
        Route::get('/cities', [StoreController::class, 'cities']);
        Route::get('/current', [StoreController::class, 'current'])->middleware('throttle:address-read');
        Route::get('/{slug}', [StoreController::class, 'show']);
    });

    // Regions (public)
    Route::prefix('localities')->group(function () {
        Route::get('/regions', [\App\Http\Controllers\Api\CustomerLocalityController::class, 'regions'])->middleware('throttle:address-read');
        Route::post('/detect', [\App\Http\Controllers\Api\CustomerLocalityController::class, 'detect'])->middleware('throttle:address-geo');
        Route::get('/', [\App\Http\Controllers\Api\CustomerLocalityController::class, 'index'])->middleware('throttle:address-read');
        Route::get('/{id}', [\App\Http\Controllers\Api\CustomerLocalityController::class, 'show'])->middleware('throttle:address-read');
    });

    // Contact (public)
    Route::get('/contact', [ContactController::class, 'show']);

    // Stock Settings (public)
    Route::get('/stock-settings', [StockSettingsController::class, 'show']);

    // About (public)
    Route::get('/about', [AboutController::class, 'show']);
    Route::get('/documents', [\App\Http\Controllers\Api\DocumentsController::class, 'show']);
    Route::get('/documents/{document}/view', [\App\Http\Controllers\Api\DocumentsController::class, 'view'])->whereNumber('document');
    Route::get('/documents/{document}/download', [\App\Http\Controllers\Api\DocumentsController::class, 'download'])->whereNumber('document');
    Route::get('/documents/{document}/revision', [\App\Http\Controllers\Api\DocumentsController::class, 'revision'])->whereNumber('document');
    Route::get('/documents/products/{documentProductId}/conformity', [\App\Http\Controllers\Api\DocumentsController::class, 'conformity'])->whereNumber('documentProductId');

    // Newsletter (public)
    Route::prefix('newsletter')->group(function () {
        Route::post('/subscribe', [NewsletterController::class, 'subscribe'])->middleware(['api-session', 'throttle:writes']);
        Route::get('/confirm', [NewsletterController::class, 'confirmForm'])->middleware('signed')->name('newsletter.confirm');
        Route::post('/confirm', [NewsletterController::class, 'confirm'])->middleware(['signed', 'throttle:writes']);
        Route::get('/unsubscribe', [NewsletterController::class, 'unsubscribeForm'])->middleware('signed')->name('newsletter.unsubscribe');
        Route::post('/unsubscribe', [NewsletterController::class, 'unsubscribe'])->middleware(['signed', 'throttle:writes']);
    });

    // Shipping (public)
    Route::middleware(['api-session', \App\Http\Middleware\PricingCustomerContext::class])->prefix('shipping')->group(function () {
        Route::post('/quote', \App\Http\Controllers\Api\WarehouseDeliveryQuoteController::class);
        Route::post('/pickup-options', \App\Http\Controllers\Api\WarehousePickupController::class);
    });

    // Payment Methods (public)
    Route::prefix('payment-methods')->group(function () {
        Route::get('/', [PaymentMethodController::class, 'index']);
    });

    // Счётчики шапки одним запросом (корзина + избранное + сравнение)
    Route::middleware(['api-session'])->get('/counters', [CountersController::class, 'index']);
    Route::middleware(['api-session', \App\Http\Middleware\PricingCustomerContext::class])
        ->get('/storefront/bootstrap', [CountersController::class, 'bootstrap']);

    // Cart (public - uses sessions)
    Route::middleware(['api-session', \App\Http\Middleware\PricingCustomerContext::class])->prefix('cart')->group(function () {
        Route::get('/', [CartController::class, 'index']);
        Route::post('/', [CartController::class, 'add']);
        Route::get('/count', [CartController::class, 'count']);
        Route::put('/{itemId}', [CartController::class, 'update']);
        Route::delete('/{itemId}', [CartController::class, 'remove']);
        Route::delete('/', [CartController::class, 'clear']);
    });

    // Wishlist (public - uses sessions)
    Route::middleware(['api-session'])->prefix('wishlist')->group(function () {
        Route::get('/', [WishlistController::class, 'index']);
        Route::post('/{productId}', [WishlistController::class, 'add']);
        Route::delete('/{productId}', [WishlistController::class, 'remove']);
        Route::post('/{productId}/toggle', [WishlistController::class, 'toggle']);
        Route::get('/count', [WishlistController::class, 'count']);
    });

    // Compare (public - uses sessions)
    Route::middleware(['api-session'])->prefix('compare')->group(function () {
        Route::get('/', [CompareController::class, 'index']);
        Route::post('/{productId}', [CompareController::class, 'add']);
        Route::delete('/{productId}', [CompareController::class, 'remove']);
        Route::delete('/', [CompareController::class, 'clear']);
        Route::get('/count', [CompareController::class, 'count']);
    });

    // Orders: создание и payment-config без auth
    Route::post('/private-offers/activate', [\App\Http\Controllers\Api\PrivateOfferController::class, 'activate'])
        ->middleware(['api-session', 'throttle:30,1']);
    Route::get('/private-offers/current', [\App\Http\Controllers\Api\PrivateOfferController::class, 'current'])
        ->middleware(['api-session', 'throttle:30,1']);
    Route::middleware(['api-session', \App\Http\Middleware\PricingCustomerContext::class])->prefix('orders')->group(function () {
        Route::post('/one-click', \App\Http\Controllers\Api\DirectCheckoutController::class)->middleware('throttle:orders');
        Route::post('/', [OrderController::class, 'store'])->middleware(['throttle:orders', \App\Http\Middleware\CheckoutIdempotency::class]);
        Route::get('/{id}/payment-config', [OrderController::class, 'paymentConfig'])->where('id', '[0-9]+');
    });

    // Protected routes (require authentication)
    Route::middleware(['api-session', 'throttle:orders'])->prefix('order-access')->group(function () {
        Route::get('/{id}', [\App\Http\Controllers\Api\OrderAccessController::class, 'show'])->whereNumber('id');
        Route::post('/{id}/payment-status', [\App\Http\Controllers\Api\OrderAccessController::class, 'refreshPaymentStatus'])->whereNumber('id');
        Route::post('/{id}/cancel', [\App\Http\Controllers\Api\OrderAccessController::class, 'cancel'])->whereNumber('id');
        Route::post('/{id}/cancellation-request', [\App\Http\Controllers\Api\OrderAccessController::class, 'requestCancellation'])->whereNumber('id');
    });
    // Используем api-session для поддержки сессий и auth:sanctum для проверки аутентификации
    Route::middleware(['api-session', 'auth:sanctum'])->group(function () {
        Route::prefix('interior-preparations')->middleware([\App\Http\Middleware\InteriorPreparationPrivacy::class, \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, 'throttle:30,1,interior-preparations'])->group(function () {
            Route::get('/availability', [\App\Http\Controllers\Api\InteriorPreparationController::class, 'availability']);
            Route::get('/', [\App\Http\Controllers\Api\InteriorPreparationController::class, 'index']);
            Route::post('/', [\App\Http\Controllers\Api\InteriorPreparationController::class, 'store'])->middleware('throttle:5,1,interior-upload');
            Route::get('/{id}', [\App\Http\Controllers\Api\InteriorPreparationController::class, 'show'])->whereUuid('id');
            Route::get('/{id}/result', [\App\Http\Controllers\Api\InteriorPreparationController::class, 'result'])->whereUuid('id');
            Route::get('/{id}/photo', [\App\Http\Controllers\Api\InteriorPreparationController::class, 'photo'])->whereUuid('id');
            Route::delete('/{id}', [\App\Http\Controllers\Api\InteriorPreparationController::class, 'cancel'])->whereUuid('id');
        });

        Route::prefix('notifications')->middleware('throttle:60,1')->group(function () {
            Route::get('/', [\App\Http\Controllers\Api\CustomerNotificationController::class, 'index']);
            Route::get('/summary', [\App\Http\Controllers\Api\CustomerNotificationController::class, 'summary']);
            Route::prefix('push')->middleware('throttle:10,1')->group(function () {
                Route::get('/', [\App\Http\Controllers\Api\CustomerPushController::class, 'status']);
                Route::post('/', [\App\Http\Controllers\Api\CustomerPushController::class, 'subscribe']);
                Route::delete('/', [\App\Http\Controllers\Api\CustomerPushController::class, 'revoke']);
                Route::post('/resolve', [\App\Http\Controllers\Api\CustomerPushController::class, 'resolve']);
            });
            Route::put('/{id}/read', [\App\Http\Controllers\Api\CustomerNotificationController::class, 'read'])->where('id', '[1-9][0-9]{0,19}');
        });
        // Auth
        Route::prefix('auth')->group(function () {
            Route::get('/email', [\App\Http\Controllers\Api\AccountEmailController::class, 'status']);
            Route::post('/email/verification', [\App\Http\Controllers\Api\AccountEmailController::class, 'verify'])->middleware('throttle:6,1');
            Route::post('/email/change', [\App\Http\Controllers\Api\AccountEmailController::class, 'change'])->middleware('throttle:6,1');
            Route::delete('/email/change', [\App\Http\Controllers\Api\AccountEmailController::class, 'cancel'])->middleware('throttle:6,1');
            Route::post('/logout', [AuthController::class, 'logout']);
            Route::get('/me', [AuthController::class, 'me']);
            Route::put('/profile', [AuthController::class, 'updateProfile']);
            Route::put('/password', [AuthController::class, 'changePassword']);
            Route::get('/notification-settings', [AuthController::class, 'getNotificationSettings']);
            Route::put('/notification-settings', [AuthController::class, 'updateNotificationSettings']);
        });

        // Addresses
        Route::get('/addresses', [AddressController::class, 'index']);
        Route::post('/addresses', [AddressController::class, 'store']);
        Route::get('/addresses/{address}', [AddressController::class, 'show'])->where('address', '[0-9]+');
        Route::put('/addresses/{address}', [AddressController::class, 'update'])->where('address', '[0-9]+');
        Route::delete('/addresses/{address}', [AddressController::class, 'destroy'])->where('address', '[0-9]+');
        Route::post('/addresses/{address}/set-default', [AddressController::class, 'setDefault'])->where('address', '[0-9]+');

        // Orders
        Route::prefix('orders')->group(function () {
            Route::get('/', [OrderController::class, 'index']);
            Route::get('/summary', [OrderController::class, 'summary']);
            Route::get('/{id}', [OrderController::class, 'show'])->where('id', '[0-9]+');
            Route::post('/{id}/cancel', [OrderController::class, 'cancel'])->where('id', '[0-9]+');
            Route::post('/{id}/repeat', [OrderController::class, 'repeat'])->where('id', '[0-9]+');
        });

        // // Bonuses
        // Route::prefix('bonuses')->group(function () {
        //     Route::get('/balance', [BonusController::class, 'balance']);
        //     Route::get('/history', [BonusController::class, 'history']);
        // });

        // // Chats
        // Route::prefix('chats')->group(function () {
        //     Route::get('/', [ChatController::class, 'index']);
        //     Route::get('/{chat}', [ChatController::class, 'show']);
        //     Route::post('/{chat}/messages', [ChatController::class, 'sendMessage']);
        //     Route::post('/orders/{order}/create', [ChatController::class, 'createOrGet']);
        // });
    });

    // Callback от Райффайзен (без auth)
    Route::post('payment/raiffeisen/callback', RaiffeisenCallbackController::class)
        ->name('payment.raiffeisen.callback');

    // Webhook от Райффайзен e-commerce API (pay.raif.ru)
    Route::post('payment/raiffeisen-ecom/callback', RaiffeisenEcomCallbackController::class)
        ->name('payment.raiffeisen_ecom.callback');

    // Callback от Сбербанка (ecom)
    Route::post('payment/sberbank/callback', SberbankCallbackController::class)
        ->middleware('throttle:sberbank-callback')
        ->name('payment.sberbank.callback');

    if (config('app.debug')) {
        Route::get('payment/raiffeisen/config-check', function () {
            $fromConfig = config('payment.raiffeisen.public_id', '');
            if ((string) $fromConfig === '') {
                $fromConfig = env('RAIFFEISEN_PUBLIC_ID', '');
            }
            $url = config('payment.raiffeisen.url', '');
            if ((string) $url === '') {
                $url = env('RAIFFEISEN_PAYMENT_URL', 'https://pay-test.raif.ru/pay');
            }

            return response()->json([
                'gateway_client_config' => ['publicId' => (string) $fromConfig, 'url' => (string) $url],
                'publicId_set' => (string) $fromConfig !== '',
                'source' => 'config + env fallback',
            ]);
        });
    }
});
