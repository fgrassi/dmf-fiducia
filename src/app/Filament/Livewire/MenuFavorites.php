<?php

namespace App\Filament\Livewire;

use App\Actions\Menu\MenuFavorites as Favorites;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationItem;
use Illuminate\Contracts\View\View;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** Menu de favoritos no topo da sidebar: atalhos do usuário e a estrela, ao lado do item ativo do menu, que adiciona ou tira a tela aberta. */
class MenuFavorites extends Component
{
    #[Locked]
    public ?string $name = null;

    #[Locked]
    public ?string $url = null;

    #[Locked]
    public bool $starred = false;

    public function mount(?string $name = null, ?string $url = null): void
    {
        [$this->name, $this->url] = [$name, $url];
        $this->starred = $url && app(Favorites::class)->has(auth()->user(), $url);
    }

    /** O item do menu da tela aberta, se houver: só item de menu pode ser favorito, como no legado. */
    public static function current(): array
    {
        $find = function (iterable $items) use (&$find): ?NavigationItem {
            foreach ($items as $item) {
                if ($item->isActive() && ! $item->getChildItems()) {
                    return $item;
                }
                if ($found = $find($item->getChildItems())) {
                    return $found;
                }
            }

            return null;
        };

        foreach (Filament::getNavigation() as $group) {
            if ($item = $find($group->getItems())) {
                return ['name' => (string) $item->getLabel(), 'url' => parse_url($item->getUrl(), PHP_URL_PATH)];
            }
        }

        return [];
    }

    public function toggle(): void
    {
        if ($this->url) {
            app(Favorites::class)->toggle(auth()->user(), $this->name, $this->url);
            $this->starred = ! $this->starred;
        }
    }

    public function remove(int $id): void
    {
        app(Favorites::class)->remove(auth()->user(), $id);
    }

    public function render(): View
    {
        return view('livewire.menu-favorites', ['items' => app(Favorites::class)->listing(auth()->user())->map($this->navigationItem(...))->all()]);
    }

    /** Cada atalho é um item do menu como os outros, com o ✕ de remover depois do nome (o clique não segue o link). */
    private function navigationItem(object $favorite): NavigationItem
    {
        $remove = '<button type="button" title="Remover dos favoritos" wire:click="remove('.$favorite->menu_favorito_id.')" x-on:click.prevent.stop style="line-height: 0; opacity: 0.5"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="width: 0.875rem; height: 0.875rem"><path stroke-linecap="round" d="M6 18 18 6M6 6l12 12" /></svg></button>';

        return NavigationItem::make()
            ->label(new HtmlString('<span style="display: flex; align-items: center; justify-content: space-between; gap: 0.5rem"><span>'.e($favorite->nome).'</span>'.$remove.'</span>'))
            ->url($favorite->url)
            ->isActiveWhen(fn () => false);
    }
}
