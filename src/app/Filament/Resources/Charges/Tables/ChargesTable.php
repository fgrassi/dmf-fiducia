<?php

namespace App\Filament\Resources\Charges\Tables;

use App\Actions\Cobranca\Items\DeleteItems;
use App\Actions\Cobranca\Listing\BuildChargeListQuery;
use App\Actions\Cobranca\Maintenance\DeleteCharge;
use App\Enums\Cobranca\ChargeStatus;
use App\Filament\Resources\Charges\ChargeResource;
use App\Models\FinCharges;
use App\Models\FinChargesTypes;
use App\Models\FinClientsBoleto;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Fieldset;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class ChargesTable
{
    private const NFSE_COLORS = [
        'autorizada' => 'success', 'rejeitada' => 'danger', 'erro' => 'danger', 'erro_http' => 'danger',
        'cancelada' => 'gray', 'substituida' => 'info',
    ];

    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->with(['type', 'bl', 'embarque.cliente', 'latestNfse'])
                ->withSum('items as items_total', 'item_value'))
            ->defaultSort('id', 'desc')
            ->defaultPaginationPageOption(50)
            ->columns([
                TextColumn::make('id')->label('Nº')->sortable(),
                TextColumn::make('type.name')->label('Tipo'),
                TextColumn::make('embarque.booking')->label('Booking'),
                TextColumn::make('bl.bl')->label('BL'),
                // TextColumn::make('num_nota_fiscal')->label('Número NF'),
                TextColumn::make('embarque.cliente.nome')->label('Cliente')->wrap(),
                TextColumn::make('total')->label('Valor Total')->alignEnd()
                    // legado: soma dos itens + IOF (não o total_value gravado)
                    ->state(fn (FinCharges $r) => 'R$ '.number_format((float) $r->items_total + (float) $r->valor_iof, 2, ',', '.')),
                TextColumn::make('created_at')->label('Data Criação')->date('d/m/Y')->sortable(),
                TextColumn::make('status')->label('Status')->badge()
                    ->formatStateUsing(fn (ChargeStatus $state) => $state->label())
                    ->color(fn (ChargeStatus $state) => $state->isSettled() ? 'success' : 'gray'),
                IconColumn::make('aging')->label('')
                    ->state(fn (FinCharges $r) => $r->agingColor())
                    ->icon(Heroicon::Flag)
                    ->color(fn (string $state) => $state),
                // listSuccess (legado): o cliente da IC usa boleto no modal da reserva
                IconColumn::make('boleto')->label('Boleto')
                    ->state(fn (FinCharges $r) => $r->embarque && FinClientsBoleto::usesBoleto($r->embarque))
                    ->icon(fn (bool $state) => $state ? Heroicon::Banknotes : null)
                    ->tooltip(fn (bool $state) => $state ? 'Boleto' : null),
                TextColumn::make('nfse')->label('NFSe')->badge()
                    ->state(fn (FinCharges $r) => $r->latestNfse?->status ?? 'nao_gerada')
                    ->formatStateUsing(fn (string $state) => BuildChargeListQuery::NFSE_OPTIONS[$state === 'erro_http' ? 'erro' : $state] ?? ucfirst($state))
                    ->color(fn (string $state) => self::NFSE_COLORS[$state] ?? 'warning'),
            ])
            ->filters([
                Filter::make('busca')
                    ->label('Busca')
                    ->schema([
                        Fieldset::make('Identificação')->columns(3)->schema([
                            TextInput::make('id_cobranca')->label('Num. Cobrança'),
                            TextInput::make('booking')->label('Booking'),
                            TextInput::make('hbl')->label('HBL'),
                            TextInput::make('cliente')->label('Cliente'),
                            TextInput::make('num_nota_fiscal')->label('Número NF'),
                            TextInput::make('id_fpr')->label('Número Recibo'),
                        ]),
                        Fieldset::make('Classificação')->columns(6)->schema([
                            Select::make('ref_type')->label('Tipo')->options(fn () => FinChargesTypes::pluck('name', 'id')),
                            Select::make('status')->label('Status')
                                ->options(collect(ChargeStatus::cases())->mapWithKeys(fn ($s) => [$s->value => $s->label()])),
                            Select::make('status_nfse')->label('Status NFSe')->options(BuildChargeListQuery::NFSE_OPTIONS),
                            Select::make('boleto')->label('Boleto')->options([1 => 'Sim', 0 => 'Não']),
                            TextInput::make('valor_total')->label('Valor Total')->placeholder('1.234,56'),
                            Select::make('grupo_empresa_id')
                                ->label('Grupo de Empresa')
                                ->options(fn () => DB::table('grupo_empresa')->orderBy('nome')->pluck('nome', 'grupo_empresa_id')),
                        ]),
                        Fieldset::make('Datas')->columns(6)->schema([
                            DatePicker::make('created_at')->label('Criação'),
                            DatePicker::make('criacao_ini')->label('Criadas a partir de'),
                            DatePicker::make('data_ini')->label('Baixa de'),
                            DatePicker::make('data_fim')->label('Baixa até'),
                            DatePicker::make('venc_ini')->label('Vencimento de'),
                            DatePicker::make('venc_fim')->label('Vencimento até'),
                        ]),
                    ])
                    ->columnSpanFull()
                    ->query(fn (Builder $query, array $data) => app(BuildChargeListQuery::class)->applyFilters($query, $data)),
            ], layout: FiltersLayout::AboveContentCollapsible)
            ->filtersFormColumns(1)
            ->recordActions([
                // lixeira do listSuccess (legado): com permissão, cobrança aberta e sem NFS-e emitida
                Action::make('excluir')
                    ->label('Excluir')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->iconButton()
                    ->visible(fn (FinCharges $record) => DeleteCharge::allowed(auth()->user())
                        && $record->status === ChargeStatus::Open
                        && ! DeleteItems::hasIssuedNfse($record))
                    ->requiresConfirmation()
                    ->modalHeading('Excluir cobrança')
                    ->modalDescription(fn (FinCharges $record) => ($reasons = DeleteCharge::blockingReasons($record))
                        ? 'Não é possível excluir a cobrança: '.implode(' ', $reasons)
                        : 'Tem certeza que deseja excluir esta cobrança? Itens, documentos, boletos e cotações negociadas também serão removidos.')
                    ->modalSubmitAction(fn (Action $action, FinCharges $record) => $action->disabled((bool) DeleteCharge::blockingReasons($record)))
                    ->action(function (Action $action, FinCharges $record) {
                        try {
                            app(DeleteCharge::class)($record, auth()->user());
                        } catch (DomainException $e) {
                            Notification::make()
                                ->title($e->getMessage())
                                ->danger()
                                ->send();
                            $action->halt();
                        }

                        Notification::make()
                            ->title('Registro excluído com sucesso.')
                            ->success()
                            ->send();
                    }),
            ])
            ->recordUrl(fn (FinCharges $record) => ChargeResource::getUrl('view', ['record' => $record]));
    }
}
