<?php

namespace App\Providers;

use App\Auth\LegacyUsuarioProvider;
use App\Filament\Livewire\Birthdays;
use App\Filament\Livewire\MenuFavorites;
use App\Filament\Support\ScreenTabs;
use Filament\Support\Facades\FilamentView;
use Filament\Tables\Columns\Column;
use Filament\View\PanelsRenderHook;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Log;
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
        FilamentView::registerRenderHook(PanelsRenderHook::USER_MENU_BEFORE, fn () => auth()->check() ? view('filament.session-countdown') : '');
        FilamentView::registerRenderHook(PanelsRenderHook::GLOBAL_SEARCH_AFTER, fn () => Birthdays::canView() ? Blade::render('@livewire(\App\Filament\Livewire\Birthdays::class)') : '');

        // em desenvolvimento, relação carregada linha a linha vira aviso no log, sem quebrar a tela
        Model::preventLazyLoading($this->app->isLocal());
        Model::handleLazyLoadingViolationUsing(fn (Model $model, string $relation) => Log::warning('Relação carregada linha a linha: '.$model::class."::{$relation}"));

        // abas entre telas que dividem um item do menu
        foreach (ScreenTabs::GROUPS as $tabs) {
            foreach ($tabs as $active) {
                FilamentView::registerRenderHook(
                    PanelsRenderHook::PAGE_HEADER_WIDGETS_BEFORE,
                    fn () => view('filament.screen-tabs', ['tabs' => $tabs, 'active' => $active]),
                    scopes: $active,
                );
            }
        }
    }
}
