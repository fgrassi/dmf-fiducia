<x-filament::tabs label="Telas">
    @foreach ($tabs as $label => $page)
        <x-filament::tabs.item tag="a" :active="$page === $active" :href="$page::getUrl()">
            {{ $label }}
        </x-filament::tabs.item>
    @endforeach
</x-filament::tabs>
