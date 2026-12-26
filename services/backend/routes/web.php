<?php

use App\Http\Controllers\Admin\OrderPrintController;
use App\Http\Controllers\Api\ApiMetricsController;
use Illuminate\Support\Facades\Route;

Route::get('/offer/{token}', [\App\Http\Controllers\Api\PrivateOfferController::class, 'redirect'])->middleware('throttle:30,1');

Route::post('/office/operator-diagnostics', \App\Http\Controllers\Admin\OperatorDiagnosticsController::class)
    ->middleware(['auth:web', 'throttle:60,1'])->name('admin.operator-diagnostics');

// Отдельный безопасный GET для счётчика; история не загружается в фоне.
Route::get('/office/staff-push-worker.js', [\App\Http\Controllers\Admin\StaffPushController::class, 'worker']);
Route::middleware(['auth:web', 'throttle:10,1,staff-push'])->prefix('office/staff-notifications/push')->group(function () {
    Route::get('/', [\App\Http\Controllers\Admin\StaffPushController::class, 'status'])->name('admin.staff-push.status');
    Route::post('/', [\App\Http\Controllers\Admin\StaffPushController::class, 'subscribe']);
    Route::delete('/', [\App\Http\Controllers\Admin\StaffPushController::class, 'revoke']);
    Route::post('/resolve', [\App\Http\Controllers\Admin\StaffPushController::class, 'resolve'])->name('admin.staff-push.resolve');
});

Route::get('/office/staff-notifications/unread', \App\Http\Controllers\Admin\StaffNotificationCountController::class)
    ->middleware(['auth:web', 'throttle:120,1,staff-notifications'])->name('admin.staff-notifications.unread');

// Read-only heartbeat for an open operator workspace, including idle/background tabs.
Route::get('/office/session-status', function (\Illuminate\Http\Request $request) {
    abort_unless($request->user('web')?->canAccessPanel(\Filament\Facades\Filament::getPanel('admin_sv')), 403);
    return response()->json([
        'user_id' => (string) $request->user('web')->getAuthIdentifier(),
        'csrf_token' => $request->session()->token(),
    ])->header('Cache-Control', 'no-store, private');
})->middleware('auth:web')->name('admin.session-status');

Route::get('api-docs/metrics', ApiMetricsController::class)
    ->name('api-docs.metrics');

Route::get('/', function () {
    $html = File::get(public_path('index.html'));
    $title = trim(\App\Models\Settings\ContactSettings::query()->find(1)?->home_meta_title ?? '');

    if ($title !== '') {
        $html = preg_replace_callback('/<title>.*?<\/title>/is', fn () => '<title>'.e($title).'</title>', $html, 1);
    }

    return response($html);
});

// Always register routes so route caching cannot bypass the runtime simulator guard.
Route::get('/__local/sber/{id}', [\App\Http\Controllers\LocalSberController::class, 'show'])
    ->middleware(['signed', 'throttle:60,1'])->name('local-sber.show');
Route::post('/__local/sber/{id}', [\App\Http\Controllers\LocalSberController::class, 'decide'])
    ->middleware(['signed', 'throttle:30,1'])->name('local-sber.decide');

Route::get('/{any}', function () {
    return File::get(public_path('index.html'));
})->where('any', '^(?!api|admin_sv|office|filament|livewire|storage).*$');

// Маршрут для печати заказа (требует аутентификации через Filament)
Route::middleware([
    \Illuminate\Cookie\Middleware\EncryptCookies::class,
    \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
    \Illuminate\Session\Middleware\StartSession::class,
    \Filament\Http\Middleware\AuthenticateSession::class,
    \Illuminate\View\Middleware\ShareErrorsFromSession::class,
    \Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class,
    \Filament\Http\Middleware\Authenticate::class,
])->prefix('office')->group(function () {
    Route::get('/orders/{orderId}/print', OrderPrintController::class)
        ->where('orderId', '[0-9]+')
        ->name('admin.orders.print');
});

Route::post('/office/editing-presence', [\App\Http\Controllers\AdminEditingPresenceController::class, 'update'])->middleware(['auth:web', 'throttle:120,1']);
Route::delete('/office/editing-presence', [\App\Http\Controllers\AdminEditingPresenceController::class, 'release'])->middleware(['auth:web', 'throttle:120,1']);
