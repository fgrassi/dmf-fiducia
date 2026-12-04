<?php

namespace App\Filament\Resources\CotacoesImpo\Schemas;

use App\Actions\CotacaoImpo\QuotationWarnings;
use App\Models\CotacaoImpo;
use App\Models\CotacaoImpoArquivo;
use Filament\Actions\Action;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;

/**
 * cotacaoImpo/show (legado): os dados da cotação, com a observação do armador num aviso ao lado dele, os equipamentos e os PDFs já
 * gerados. As despesas ficam na aba própria.
 */
class CotacaoImpoInfolist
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
                        self::text('cliente.nome', 'Cliente'),
                        self::text('fatura', 'Ref. Cliente'),
                        self::text('vendedor.nome', 'Vendedor'),
                        self::text('agente.nome', 'Agente'),
                        self::text('ctt_agente', 'Contato do Agente'),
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
                        TextEntry::make('porto_origem')
                            ->label('Porto Origem')
                            ->state(fn (CotacaoImpo $record) => $record->portoOrigem?->label)
                            ->placeholder('-'),
                        TextEntry::make('porto_destino')
                            ->label('Porto Destino')
                            ->state(fn (CotacaoImpo $record) => $record->portoDestino?->label)
                            ->placeholder('-'),
                        self::text('armador.nome', 'Armador')
                            ->suffixAction(self::carrierNoteAction('verObservacaoArmador')
                                ->icon('heroicon-o-exclamation-triangle')
                                ->color('warning')
                                ->tooltip('Observação do Armador')
                                ->visible(fn (CotacaoImpo $record) => self::carrierNote($record) !== null)),
                        self::text('coloader.nome', 'Coloader'),
                        TextEntry::make('incoterm')
                            ->label('Incoterm')
                            ->state(fn (CotacaoImpo $record) => DB::table('incoterm')->where('incoterm_id', $record->incoterm_id)->value('nome'))
                            ->placeholder('-'),
                        self::text('transit_time', 'Transit Time'),
                        self::text('free_time', 'Free Time'),
                        self::text('frequencia', 'Frequência'),
                        self::text('transbordo', 'Transbordo'),
                        self::date('validade', 'Validade de'),
                        self::date('validade_max', 'Validade até'),
                        self::text('qtd_bl', 'Quantidade de BLs'),
                        self::measure('peso', 'Peso'),
                        self::measure('volume', 'Volume'),
                    ]),
                Section::make('PDF e portal')
                    ->columns(4)
                    ->columnSpanFull()
                    ->schema([
                        IconEntry::make('mostra_armador')
                            ->label('Mostrar o armador no PDF')
                            ->boolean(),
                        self::yesNo('mostra_somatorio', 'Mostrar somatório'),
                        self::yesNo('mostra_somatorio_iof', 'Mostrar somatório IOF'),
                        IconEntry::make('exibir_cliente')
                            ->label('Liberada para o cliente')
                            ->boolean(),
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
                            ->state(fn (CotacaoImpo $record) => $record->equipamentos())
                            ->table([
                                TableColumn::make('Tipo de Container'),
                                TableColumn::make('Quantidade'),
                                TableColumn::make('IMO'),
                            ])
                            ->schema([
                                TextEntry::make('equipment.nome'),
                                TextEntry::make('quantidade'),
                                TextEntry::make('flag_imo')
                                    ->formatStateUsing(fn (bool $state) => $state ? 'Sim' : 'Não'),
                            ])
                            ->placeholder('Nenhum equipamento'),
                    ]),
                Section::make('PDFs gerados')
                    ->columnSpanFull()
                    ->schema([
                        RepeatableEntry::make('arquivos')
                            ->hiddenLabel()
                            ->table([
                                TableColumn::make('Arquivo'),
                                TableColumn::make('Autor'),
                                TableColumn::make('Data'),
                            ])
                            ->schema([
                                TextEntry::make('arquivo')
                                    ->url(fn (?string $state) => $state ? Storage::disk('tracking_uploads')->url(CotacaoImpoArquivo::DIRECTORY.'/'.rawurlencode($state)) : null, shouldOpenInNewTab: true)
                                    ->color('primary'),
                                TextEntry::make('autor.nome')
                                    ->placeholder('-'),
                                TextEntry::make('created_at')
                                    ->dateTime('d/m/Y H:i:s'),
                            ])
                            ->placeholder('Nenhum arquivo gerado'),
                    ]),
            ]);
    }

    /** O aviso com a observação do armador: abre pelo ícone ao lado do armador e sozinho ao abrir a cotação. */
    public static function carrierNoteAction(string $name): Action
    {
        return Action::make($name)
            ->modalHeading(fn (CotacaoImpo $record) => $record->armador?->nome)
            ->modalDescription(fn (CotacaoImpo $record) => new HtmlString(nl2br(e((string) self::carrierNote($record)))))
            ->modalIcon('heroicon-o-exclamation-triangle')
            ->modalIconColor('warning')
            ->modalWidth('md')
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Fechar');
    }

    public static function carrierNote(CotacaoImpo $record): ?string
    {
        return $record->armador_id ? app(QuotationWarnings::class)->carrier((int) $record->armador_id) : null;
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

    private static function yesNo(string $name, string $label): TextEntry
    {
        return self::text($name, $label)->formatStateUsing(fn (string $state) => $state === 's' ? 'Sim' : 'Não');
    }
}
