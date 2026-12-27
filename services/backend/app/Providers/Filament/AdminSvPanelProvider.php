<?php

namespace App\Providers\Filament;

use App\Filament\Pages\CatalogSyncPage;
use App\Filament\Pages\StaffNotificationPreferences;
use Filament\Actions\Action;
use App\Http\Middleware\EnsureAccountEmailSession;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Filament\View\PanelsRenderHook;
use Filament\Widgets\AccountWidget;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use App\Http\Middleware\StartBlockingSession as StartSession;
use Illuminate\Support\HtmlString;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use SpyApp\ThemeEdinburgh\ThemeEdinburghPlugin;

class AdminSvPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->assets([
                \Filament\Support\Assets\Css::make('warehouse-leaflet', resource_path('vendor/leaflet/leaflet.css')),
                \Filament\Support\Assets\Js::make('staff-web-push', resource_path('js/staff-web-push.js')),
                \Filament\Support\Assets\Js::make('warehouse-leaflet', resource_path('vendor/leaflet/leaflet.js')),
            ])
            ->id('admin_sv')
            ->path('office')
            // В Filament 4.3 topbar напрямую монтирует штатный компонент
            // без ACL Staff Notifications; используем штатную точку расширения.
            ->renderHook(
                PanelsRenderHook::GLOBAL_SEARCH_AFTER,
                fn (): string => auth('web')->user()?->canAccessPanel($panel)
                    ? view('filament.staff-notification-center')->render()
                    : '',
            )
            ->userMenuItems([
                Action::make('staff-notification-preferences')
                    ->label('Настройки уведомлений')
                    ->icon('heroicon-o-bell')
                    ->url(fn (): string => StaffNotificationPreferences::getUrl(panel: 'admin_sv'))
                    ->extraAttributes(['data-testid' => 'staff-preferences-menu-link']),
            ])
            ->login()
            ->plugin(ThemeEdinburghPlugin::make())
            ->viteTheme('resources/css/filament/admin_sv/theme.css')
            ->maxContentWidth(Width::Full)
            // brandName попадает в заголовок вкладки, brandLogo — в подпись шапки.
            ->brandName('Светофор-Мебель')
            ->brandLogo(fn () => new HtmlString('Основной экран'))
            ->favicon(asset('favicon.ico').'?v=2')
            ->sidebarCollapsibleOnDesktop()
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn (): string => view('filament.session-recovery')->render(),
            )
            ->renderHook(PanelsRenderHook::BODY_END, fn (): string => view('filament.editing-presence')->render())
            ->colors([
                'primary' => Color::Red,
            ])
            ->navigationGroups([
                'Товары',
                'Заказы',
                'Продажи',
                'Доставка',
                'Контент',
                'Новости',
                'Блоки товаров',
                'Пользователи',
                'Права доступа',
                'Аудит и безопасность',
                'Интеграции',
                'Настройки',
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                CatalogSyncPage::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([
                AccountWidget::class,
                \App\Filament\Widgets\FilamentInfoForSuperAdminWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                EnsureAccountEmailSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
