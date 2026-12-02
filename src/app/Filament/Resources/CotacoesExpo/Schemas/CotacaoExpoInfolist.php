<?php

namespace App\Filament\Resources\CotacoesExpo\Schemas;

use App\Models\CotacaoExpo;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\DB;

/** cotacaoExpo/show (legado): os dados da cotação, o destino final e os equipamentos. As despesas ficam na aba própria. */
class CotacaoExpoInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Cotação')
                    ->columns(4)
                    ->columnSpanFull()
                    ->schema([
                        self::text('referencia', 'Referência'),
                        TextEntry::make('status')
                            ->label('Status')
                            ->formatStateUsing(fn (CotacaoExpo $record) => $record->status_name),
                        self::text('cliente.nome', 'Cliente'),
                        self::text('vendedor.nome', 'Vendedor'),
                        self::text('produto.nome', 'Produto'),
                        self::text('autor.nome', 'Criada por'),
                        TextEntry::make('created_at')
                            ->label('Criada em')
                            ->dateTime('d/m/Y H:i')
                            ->placeholder('-'),
                    ]),
                Section::make('Rota e condições')
                    ->columns(4)
                    ->columnSpanFull()
                    ->schema([
                        self::text('armador.nome', 'Armador'),
                        IconEntry::make('mostra_armador')
                            ->label('Mostrar o armador no PDF')
                            ->boolean(),
                        self::text('place_of_receipt', 'Place of Receipt'),
                        TextEntry::make('porto_origem')
                            ->label('Porto Origem')
                            ->state(fn (CotacaoExpo $record) => $record->portoOrigem?->label)
                            ->placeholder('-'),
                        self::text('transbordo', 'Transbordo'),
                        TextEntry::make('porto_destino')
                            ->label('Porto Destino')
                            ->state(fn (CotacaoExpo $record) => $record->portoDestino?->label)
                            ->placeholder('-'),
                        TextEntry::make('destino_final')
                            ->label('Final Destination')
                            ->state(fn (CotacaoExpo $record) => self::finalDestination($record))
                            ->placeholder('Nenhum endereço selecionado')
                            ->extraAttributes(['class' => 'whitespace-pre-line'])
                            ->columnSpan(2),
                        self::text('transit_time', 'Transit Time'),
                        self::text('frequencia', 'Frequência'),
                        self::measure('peso', 'Peso'),
                        self::measure('volume', 'Volume'),
                        self::text('free_time_destino', 'Free Time (destino)'),
                        self::date('effective_date', 'Data Efetiva'),
                        self::date('validade', 'Validade'),
                        TextEntry::make('observacao')
                            ->label('Observações')
                            ->extraAttributes(['class' => 'whitespace-pre-line'])
                            ->placeholder('-')
                            ->columnSpanFull(),
                    ]),
                Section::make('Equipamentos')
                    ->columnSpanFull()
                    ->schema([
                        RepeatableEntry::make('equipamentos')
                            ->hiddenLabel()
                            ->state(fn (CotacaoExpo $record) => $record->equipamentos())
                            ->table([
                                TableColumn::make('Tipo de Container'),
                                TableColumn::make('Quantidade'),
                            ])
                            ->schema([
                                TextEntry::make('equipment.nome'),
                                TextEntry::make('quantidade'),
                            ])
                            ->placeholder('Nenhum equipamento'),
                    ]),
            ]);
    }

    /** Endereço, zip code, país, estado e cidade do destino final, na ordem da tela do legado. */
    private static function finalDestination(CotacaoExpo $quotation): ?string
    {
        $final = $quotation->destino_final_id
            ? DB::table('destino_final as d')
                ->leftJoin('paises as p', 'p.paises_id', '=', 'd.pais_id')
                ->leftJoin('estados as e', 'e.estados_id', '=', 'd.estado_id')
                ->leftJoin('cidades as c', 'c.cidades_id', '=', 'd.cidade_id')
                ->where('d.destino_final_id', $quotation->destino_final_id)
                ->first(['d.endereco', 'd.zip_code', 'p.nome as pais', 'e.nome as estado', 'c.nome as cidade'])
            : null;

        return $final
            ? "Endereço: {$final->endereco}\nZip Code: {$final->zip_code}\nPaís: {$final->pais}\nEstado: {$final->estado}\nCidade: {$final->cidade}"
            : null;
    }

    private static function text(string $name, string $label): TextEntry
    {
        return TextEntry::make($name)
            ->label($label)
            ->placeholder('-');
    }

    private static function date(string $name, string $label): TextEntry
    {
        return self::text($name, $label)->date('d/m/Y');
    }

    private static function measure(string $name, string $label): TextEntry
    {
        return self::text($name, $label)->formatStateUsing(fn ($state) => number_format((float) $state, 4, ',', '.'));
    }
}
