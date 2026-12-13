<?php

namespace App\Providers\Filament;

use App\Filament\Pages\App\Profile;
use App\Filament\Pages\Auth\Login;
use App\Filament\Search\AdminGlobalSearchProvider;
use App\Http\Controllers\Admin\ToggleAdminUiController;
use App\Http\Middleware\AuthenticateAdminPanel;
use App\Http\Middleware\EnsureModuleScreenEnabled;
use App\Http\Middleware\RedirectEmptyAdminHome;
use App\Http\Middleware\RejectBadgeSessions;
use App\Modules\ModuleFilament;
use App\Services\FeatureService;
use App\Support\AdminUi;
use Devletes\FilamentPinnableNavigation\PinnableNavigationPlugin;
use Filament\Actions\Action;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Pages;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Filament\Widgets\AccountWidget;
use Filament\Widgets\FilamentInfoWidget;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\HtmlString;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Kisame76\FilamentTreeTable\FilamentTreeTablePlugin;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login(Login::class)
            ->renderHook(
                PanelsRenderHook::AUTH_LOGIN_FORM_AFTER,
                fn (): HtmlString => new HtmlString(
                    '<div style="text-align:center;margin-top:1rem"><a href="'.e(route('badge.login')).'" style="text-decoration:underline">دخول نقطة البيع بالبادج</a></div>'
                ),
            )
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn (): string => app(FeatureService::class)->labelPrintingEnabled()
                    ? view('filament.labels.print-script')->render()
                    : '',
            )
            ->renderHook(
                PanelsRenderHook::SIDEBAR_NAV_START,
                fn (): string => view('filament.sidebar.collapse-controls')->render(),
            )
            // New admin UI only: seed the collapsed groups before Alpine's sidebar store reads them.
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): string => AdminUi::usesNewUi()
                    ? view('filament.head.new-admin-ui-seed')->render()
                    : '',
            )
            ->brandName(config('app.name', 'Turbo'))
            ->brandLogo('/images/turbo_logo.png')
            ->brandLogoHeight('2rem')
            ->darkModeBrandLogo('/images/turbo_logo_dark_mode.png')
            ->passwordReset()
            ->databaseNotifications()
            ->sidebarCollapsibleOnDesktop()
            //            ->sidebarFullyCollapsibleOnDesktop()
            ->spa()
            ->profile(Profile::class, false)
            ->userMenuItems([
                Action::make('adminUiSwitch')
                    ->label(fn (): string => AdminUi::usesNewUi() ? 'الرجوع إلى الواجهة القديمة' : 'تجربة الواجهة الجديدة')
                    ->icon('heroicon-o-arrows-right-left')
                    ->url(fn (): string => route('filament.admin.admin-ui.toggle'))
                    ->postToUrl()
                    ->visible(fn (): bool => AdminUi::inAudience()),
            ])
            ->authenticatedRoutes(function (): void {
                Route::post('/admin-ui/toggle', ToggleAdminUiController::class)->name('admin-ui.toggle');
            })
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->colors([
                'primary' => Color::Blue,
            ])
            ->plugin(FilamentTreeTablePlugin::make())
            ->plugin(PinnableNavigationPlugin::make())
            // Filament's own search for the old UI; the new UI searches records (see AdminGlobalSearchProvider).
            ->globalSearch(AdminGlobalSearchProvider::class)
            ->globalSearchKeyBindings(['command+k', 'ctrl+k'])
            ->globalSearchFieldKeyBindingSuffix()
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->pages([
                // Pages\Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->plugins(ModuleFilament::plugins())
            ->widgets([
                AccountWidget::class,
                FilamentInfoWidget::class,
            ])
            ->navigationGroups([
                NavigationGroup::make()
                    ->label('التقارير')
                    ->collapsible(),
                NavigationGroup::make()
                    ->label('إدارة المنتجات')
                    ->collapsible(),
                NavigationGroup::make()
                    ->label('المشتريات')
                    ->collapsible(),
                NavigationGroup::make()
                    ->label('إدارة المخزون')
                    ->collapsible(),
                NavigationGroup::make()
                    ->label('إدارة المصروفات')
                    ->collapsible(),
                NavigationGroup::make()
                    ->label('إدارة المبيعات')
                    ->collapsible(),
                NavigationGroup::make()
                    ->label('إدارة المطعم')
                    ->collapsible(),
                NavigationGroup::make()
                    ->label('إدارة النظام')
                    ->collapsible(),

            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            // Persistent so Livewire updates of a hidden screen 404 too.
            ->middleware([
                EnsureModuleScreenEnabled::class,
            ], isPersistent: true)
            ->authMiddleware([
                AuthenticateAdminPanel::class,
                RejectBadgeSessions::class,
                RedirectEmptyAdminHome::class,
            ]);
    }
}
