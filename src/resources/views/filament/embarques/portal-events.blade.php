{{-- Eventos do Portal Integrador (_integracaoPortalEventos do legado): resumo do BL, um bloco por container e a linha do tempo por local. --}}
@php
    $format = fn (?string $value) => $value ? \Illuminate\Support\Carbon::parse($value)->format('d/m/Y H:i') : '-';
    $summary = fn (?array $row) => $row ? collect([$row['title'], $row['location'] ? strtoupper($row['location']) : null, $row['datetime'] ? $format($row['datetime']) : null])->filter()->implode(' · ') : '-';
    $classifiers = ['ACT' => 'Actual', 'EST' => 'Estimated', 'PLN' => 'Planned', 'REQ' => 'Requested'];
    $visible = fn (array $row) => ! $onlyUnread || ! $row['lido'];
    $blNumber = trim((string) $booking->master_bl) ?: (trim((string) $booking->booking) ?: '-');
    $from = strtoupper(trim((string) $booking->portoOrigem?->nome)) ?: '-';
    $to = strtoupper(trim((string) $booking->portoDestino?->nome)) ?: '-';
@endphp

<style>
    .portal-summary { display: flex; flex-wrap: wrap; gap: 2rem; padding: 0.75rem 1rem; margin-bottom: 1rem; border-radius: 0.5rem; background: rgb(0 0 0 / 0.04); font-size: 0.875rem; }
    .portal-summary dt { font-size: 0.75rem; opacity: 0.7; }
    .portal-summary dd { margin: 0; font-weight: 600; }
    .portal-toolbar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 0.5rem; margin-bottom: 0.75rem; font-size: 0.875rem; }
    .portal-block { margin-bottom: 1rem; border: 1px solid rgb(128 128 128 / 0.3); border-radius: 0.5rem; }
    .portal-block-head { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 0.5rem; padding: 0.6rem 0.9rem; font-weight: 600; }
    .portal-block-head small { font-weight: 400; opacity: 0.7; }
    .portal-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(14rem, 1fr)); gap: 0.75rem; padding: 0 0.9rem 0.6rem; font-size: 0.875rem; }
    .portal-grid span { display: block; font-size: 0.75rem; opacity: 0.7; }
    .portal-toggle { display: block; width: 100%; padding: 0.4rem 0.9rem; text-align: left; font-size: 0.8rem; color: rgb(37 99 235); }
    .portal-timeline { margin: 0; padding: 0.5rem 0.9rem 0.9rem; list-style: none; }
    .portal-item { display: grid; grid-template-columns: 9rem 1.5rem 1fr auto; gap: 0.75rem; padding: 0.35rem 0; font-size: 0.875rem; }
    .portal-item.estimated { opacity: 0.65; }
    .portal-item.current .portal-title { color: rgb(22 163 74); }
    .portal-item.unread .portal-title { font-weight: 700; }
    .portal-city { font-weight: 600; }
    .portal-facility, .portal-meta { font-size: 0.75rem; opacity: 0.7; }
</style>

<dl class="portal-summary">
    <div><dt>Bill of Lading number</dt><dd>{{ $blNumber }}</dd></div>
    <div><dt>From</dt><dd>{{ $from }}</dd></div>
    <div><dt>To</dt><dd>{{ $to }}</dd></div>
</dl>

@if (! $sent)
    <p>Esta reserva ainda não foi integrada. Use "Integrar no portal" para consultar o armador.</p>
@elseif ($timeline === [])
    <p>Nenhum evento recebido do portal ainda.</p>
@else
    <div class="portal-toolbar">
        <label style="display: flex; gap: 0.4rem; align-items: center">
            <input type="checkbox" wire:model.live="portalOnlyUnread">
            Somente eventos não lidos
        </label>
        <span class="portal-meta">Horários no fuso da aplicação.</span>
    </div>

    @php $shown = 0; @endphp
    @foreach ($timeline as $container)
        @php
            $items = collect($container['location_groups'])->flatMap(fn ($group) => collect($group['events'])->map(fn ($row, $index) => ['group' => $group, 'row' => $row, 'first' => $index === 0]))->filter(fn ($item) => $visible($item['row']));
            $currentId = collect($container['location_groups'])->flatMap(fn ($group) => $group['events'])->filter(fn ($row) => ! $row['is_estimated'])->sortBy('sort_ts')->last()['id'] ?? null;
            $latest = $container['latest_actual_event'] ?? $container['latest_event'];
        @endphp
        @continue($items->isEmpty())
        @php $shown++; @endphp
        <div class="portal-block" x-data="{ open: false }">
            <div class="portal-block-head">
                <span>
                    {{ $container['label'] }}
                    @if ($container['equipment'] && $container['equipment_type'])
                        <small>| {{ $container['equipment_type'] }}</small>
                    @endif
                </span>
                @if ($container['last_updated'])
                    <small title="{{ $latest ? $summary($latest) : '' }}">Atualizado: {{ \Illuminate\Support\Carbon::parse($container['last_updated'])->diffForHumans() }}</small>
                @endif
            </div>
            <div class="portal-grid">
                <div><span>Data estimada de chegada</span>{{ $container['estimated_arrival_event'] ? $format($container['estimated_arrival_event']['datetime']) : '-' }}</div>
                <div><span>Último evento</span>{{ $summary($latest) }}</div>
            </div>
            <button type="button" class="portal-toggle" x-on:click="open = ! open" x-text="open ? 'Ocultar detalhes' : 'Ver detalhes'"></button>
            <ol class="portal-timeline" x-show="open" x-cloak>
                @foreach ($items as $item)
                    @php($row = $item['row'])
                    <li class="portal-item {{ $row['is_estimated'] ? 'estimated' : '' }} {{ $row['id'] === $currentId ? 'current' : '' }} {{ $row['lido'] ? '' : 'unread' }}">
                        <div>
                            @if ($item['first'])
                                <div class="portal-city">{{ $item['group']['label'] }}</div>
                                @if ($item['group']['facility'] && strcasecmp($item['group']['facility'], $item['group']['label']) !== 0)
                                    <div class="portal-facility">{{ $item['group']['facility'] }}</div>
                                @endif
                            @endif
                        </div>
                        <x-filament::icon :icon="$row['icon']" style="width: 1.25rem; height: 1.25rem" />
                        <div>
                            <div class="portal-title">
                                {{ $row['title'] }}
                                @if ($classifiers[$row['classifier']] ?? null)
                                    <x-filament::badge size="sm" tag="span" style="display: inline-flex">{{ $classifiers[$row['classifier']] }}</x-filament::badge>
                                @endif
                            </div>
                            <div class="portal-meta">{{ $format($row['datetime']) }}@if ($row['vessel']) · {{ $row['vessel'] }}@endif</div>
                        </div>
                        <input type="checkbox" value="{{ $row['id'] }}" wire:model="portalSelected" title="Selecionar evento">
                    </li>
                @endforeach
            </ol>
        </div>
    @endforeach

    @if ($shown === 0)
        <p>Nenhum evento não lido.</p>
    @endif
@endif
