<?php

namespace App\Providers\Filament;

use App\Filament\Auth\Login;
use App\Filament\Support\AlphabeticalNavigationManager;
use Filament\Enums\UserMenuPosition;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationItem;
use Filament\Navigation\NavigationManager;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function register(): void
    {
        parent::register();

        $this->app->scoped(NavigationManager::class, fn () => new AlphabeticalNavigationManager);
    }

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login(Login::class)
            ->brandName('DMF')
            ->brandLogo(fn () => asset('images/dmf-logo.png'))
            ->brandLogoHeight('2.5rem')
            ->colors([
                'primary' => Color::Red,
            ])
            ->sidebarCollapsibleOnDesktop()
            ->userMenu(position: UserMenuPosition::Sidebar)
            ->maxContentWidth(Width::Full)
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->navigationGroups([
                'Reserva',
                'Cadastros',
                'Configurações',
                'Financeiro',
                'Relatórios',
                'Diretórios',
            ])
            ->navigationItems([
                NavigationItem::make('Booking')
                    ->group('Reserva')
                    ->icon('heroicon-o-cube')
                    ->sort(10),
                NavigationItem::make('Cotações')
                    ->group('Reserva')
                    ->icon('heroicon-o-calculator')
                    ->sort(20)
                    ->visible(fn () => (bool) auth()->user()?->hasLegacyCredential(['import', 'export', 'manager'])),
                NavigationItem::make('Cadastros')
                    ->group('Financeiro')
                    ->icon('heroicon-o-folder')
                    ->sort(10),
                NavigationItem::make('Lançamentos')
                    ->group('Financeiro')
                    ->icon('heroicon-o-pencil-square')
                    ->sort(15)
                    ->visible(fn () => (bool) auth()->user()?->hasLegacyCredential('financial')),
                NavigationItem::make('Consultas')
                    ->group('Financeiro')
                    ->icon('heroicon-o-magnifying-glass')
                    ->sort(16)
                    ->visible(fn () => (bool) auth()->user()?->hasLegacyCredential(['financial', 'manager'])),
                NavigationItem::make('Despesas')
                    ->group('Financeiro')
                    ->icon('heroicon-o-banknotes')
                    ->sort(51)
                    ->visible(fn () => (bool) (auth()->user()?->canManageCompanyExpenses() || auth()->user()?->hasLegacyCredential('financial'))),
                NavigationItem::make('Relatórios')
                    ->group('Financeiro')
                    ->icon('heroicon-o-document-chart-bar')
                    ->sort(80)
                    ->visible(fn () => (bool) auth()->user()?->hasLegacyCredential('financial')),
                NavigationItem::make('Configurações Usuários')
                    ->group('Configurações')
                    ->icon('heroicon-o-cog-6-tooth')
                    ->sort(30)
                    ->visible(fn () => (bool) auth()->user()?->hasLegacyCredential(['usuario', 'auxiliares'])),
                NavigationItem::make('Tabelas auxiliares')
                    ->group('Configurações')
                    ->icon('heroicon-o-table-cells')
                    ->sort(40)
                    // as credenciais das tabelas que ficam dentro
                    ->visible(fn () => (bool) auth()->user()?->hasLegacyCredential(['financial', 'auxiliares', 'usuario', 'admin', 'it'])),
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverClusters(in: app_path('Filament/Clusters'), for: 'App\Filament\Clusters')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
