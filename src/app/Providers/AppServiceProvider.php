<?php

namespace App\Providers;

use App\Auth\LegacyUsuarioProvider;
use App\Filament\Livewire\Birthdays;
use App\Filament\Livewire\MenuFavorites;
use App\Filament\Resources\AccountingCovers\AccountingCoverResource;
use App\Filament\Resources\AccountingCovers\Pages\ListAccountingCovers;
use App\Filament\Resources\ManualAccountingCovers\ManualAccountingCoverResource;
use App\Filament\Resources\ManualAccountingCovers\Pages\ListManualAccountingCovers;
use Filament\Support\Facades\FilamentView;
use Filament\Tables\Columns\Column;
use Filament\View\PanelsRenderHook;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Auth::provider('legacy-usuario', fn ($app, array $config) => new LegacyUsuarioProvider($app['hash'], $config['model']));

        // cabeçalhos de todas as tabelas quebram em várias linhas em vez de esticar a coluna
        Column::configureUsing(fn (Column $column) => $column->wrapHeader());

        // campo "Pesquisar no menu" no topo da sidebar
        FilamentView::registerRenderHook(PanelsRenderHook::SIDEBAR_NAV_START, fn () => view('filament.sidebar-search'));
        FilamentView::registerRenderHook(PanelsRenderHook::SIDEBAR_NAV_START, fn () => auth()->check() ? Blade::render('@livewire(\App\Filament\Livewire\MenuFavorites::class, $params)', ['params' => MenuFavorites::current()]) : '');
        FilamentView::registerRenderHook(PanelsRenderHook::GLOBAL_SEARCH_AFTER, fn () => Birthdays::canView() ? Blade::render('@livewire(\App\Filament\Livewire\Birthdays::class)') : '');

        // abas "Capas normais" / "Capas manuais" no topo das duas listas (são dois resources, em tabelas diferentes)
        foreach (['normal' => ListAccountingCovers::class, 'manual' => ListManualAccountingCovers::class] as $active => $page) {
            FilamentView::registerRenderHook(
                PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_BEFORE,
                fn () => view('filament.covers.tabs', ['active' => $active, 'normalUrl' => AccountingCoverResource::getUrl(), 'manualUrl' => ManualAccountingCoverResource::getUrl()]),
                scopes: $page,
            );
        }
    }
}
