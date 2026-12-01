{{-- Rodapé da aba Despesas: "Atenção: Diferença de Spread (Frete)" de cotacaoImpo/loadDespesas (legado). --}}
@php
    $rows = app(\App\Actions\CotacaoImpo\FreightSpread::class)($getLivewire()->getOwnerRecord()->fresh());
    $money = fn ($value) => number_format($value, 2, ',', '.');
    $rate = fn ($value) => number_format($value, 4, ',', '.');
@endphp

<div>
    @if ($rows)
        <x-filament::section heading="Atenção: Diferença de Spread (Frete)" icon="heroicon-o-exclamation-triangle" icon-color="warning">
            <div style="overflow-x: auto">
                <table style="width: 100%; border-collapse: collapse; font-size: 0.875rem; text-align: right; white-space: nowrap">
                    <thead>
                        <tr style="border-bottom: 1px dotted currentColor">
                            <th style="padding: 0.35rem 0.6rem; text-align: left">Moeda</th>
                            <th style="padding: 0.35rem 0.6rem">B/R</th>
                            <th style="padding: 0.35rem 0.6rem">Tx. Armador</th>
                            <th style="padding: 0.35rem 0.6rem">S/R</th>
                            <th style="padding: 0.35rem 0.6rem">Tx. Cliente</th>
                            <th style="padding: 0.35rem 0.6rem">Diferença</th>
                            <th style="padding: 0.35rem 0.6rem">Diferença em R$</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr>
                                <td style="padding: 0.35rem 0.6rem; text-align: left">{{ $row['currency'] }}</td>
                                <td style="padding: 0.35rem 0.6rem">{{ $money($row['cost']) }}</td>
                                <td style="padding: 0.35rem 0.6rem">{{ $rate($row['carrier_rate']) }}</td>
                                <td style="padding: 0.35rem 0.6rem">{{ $money($row['sale']) }}</td>
                                <td style="padding: 0.35rem 0.6rem">{{ $rate($row['client_rate']) }}</td>
                                <td style="padding: 0.35rem 0.6rem">{{ $rate($row['difference']) }}</td>
                                <td style="padding: 0.35rem 0.6rem; font-weight: 700">R$ {{ $money($row['difference_brl']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @endif
</div>
