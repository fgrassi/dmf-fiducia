{{-- Atalhos do usuário no topo da sidebar, como um grupo do próprio menu do Filament. A estrela fica ao lado do item ativo do menu (o Filament não deixa pôr botão no item, então o Alpine a cria lá). --}}
<div
    x-data="{
        init() {
            if (! $wire.url) return

            // O item mais fundo que está ativo (o pai de um item ativo também é marcado).
            const li = [...document.querySelectorAll('li.fi-sidebar-item.fi-active')].find((el) => ! el.closest('[data-favorite-url]') && ! el.querySelector('li.fi-active'))
            if (! li) return

            const star = document.createElement('button')
            star.type = 'button'
            // Estilos inline: as classes do Tailwind só existem no CSS se o tema as encontrar no build.
            star.style.cssText = 'position:absolute;inset-inline-end:0.5rem;top:50%;transform:translateY(-50%);padding:0.25rem;line-height:0;color:#9ca3af;cursor:pointer'
            star.innerHTML = '<svg viewBox=&quot;0 0 24 24&quot; stroke=&quot;currentColor&quot; stroke-width=&quot;1.5&quot; style=&quot;width:1rem;height:1rem&quot;><path stroke-linejoin=&quot;round&quot; d=&quot;M11.48 3.499a.562.562 0 0 1 1.04 0l2.125 5.111a.563.563 0 0 0 .475.345l5.518.442c.499.04.701.663.321.988l-4.204 3.602a.563.563 0 0 0-.182.557l1.285 5.385a.562.562 0 0 1-.84.61l-4.725-2.885a.562.562 0 0 0-.586 0L6.982 20.54a.562.562 0 0 1-.84-.61l1.285-5.386a.562.562 0 0 0-.182-.557l-4.204-3.602a.562.562 0 0 1 .321-.988l5.518-.442a.563.563 0 0 0 .475-.345L11.48 3.5Z&quot;/></svg>'
            star.addEventListener('click', () => $wire.toggle())
            li.style.position = 'relative'
            li.appendChild(star)

            Alpine.effect(() => {
                const on = $wire.starred
                star.style.display = Alpine.store('sidebar').isOpen ? '' : 'none'
                star.title = on ? 'Tirar dos favoritos' : 'Adicionar aos favoritos'
                star.style.color = on ? '#f59e0b' : '#9ca3af'
                star.querySelector('svg').setAttribute('fill', on ? 'currentColor' : 'none')
            })
        },
    }"
    data-favorite-url="{{ $url }}"
>
    @if ($items)
        <ul class="fi-sidebar-nav-groups">
            <x-filament-panels::sidebar.group label="Favoritos" :icon="\Filament\Support\Icons\Heroicon::OutlinedStar" :items="$items" />
        </ul>
    @endif
</div>
