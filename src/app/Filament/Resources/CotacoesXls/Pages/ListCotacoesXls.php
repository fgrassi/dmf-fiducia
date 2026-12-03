<?php

namespace App\Filament\Resources\CotacoesXls\Pages;

use App\Actions\CotacaoXls\CreateTariff;
use App\Filament\Resources\CotacoesXls\CotacaoXlsResource;
use App\Models\Armador;
use App\Models\Pessoa;
use App\Models\TipoContainer;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;

class ListCotacoesXls extends ListRecords
{
    protected static string $resource = CotacaoXlsResource::class;

    /** O "Novo Tarifário" do legado: o cliente, os armadores (os do cliente, quando ele tem) e os equipamentos. */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('novo')
                ->label('Novo tarifário')
                ->modalHeading('Novo Tarifário')
                ->modalWidth('2xl')
                ->schema([
                    CotacaoXlsResource::client()
                        ->required()
                        ->live()
                        ->afterStateUpdated(fn (Set $set) => $set('armadores', [])),
                    Select::make('armadores')
                        ->label('Armadores')
                        ->multiple()
                        ->required()
                        ->searchable()
                        ->disabled(fn (Get $get) => ! $get('cliente_id'))
                        ->options(function (Get $get) {
                            $allowed = Pessoa::find($get('cliente_id'))?->allowedCarrierIds() ?? collect();

                            return Armador::query()
                                ->where('nome', '<>', '')
                                ->when($allowed->isNotEmpty(), fn ($q) => $q->whereKey($allowed->all()))
                                ->orderBy('nome')
                                ->pluck('nome', 'armador_id');
                        }),
                    CheckboxList::make('equipamentos')
                        ->label('Equipamentos')
                        ->required()
                        ->columns(3)
                        ->options(fn () => TipoContainer::query()->orderBy('nome')->pluck('nome', 'tipo_container_id')),
                ])
                ->action(function (array $data, Action $action) {
                    try {
                        $quotation = app(CreateTariff::class)((int) $data['cliente_id'], $data['armadores'], $data['equipamentos'], auth()->user());
                    } catch (DomainException $e) {
                        Notification::make()
                            ->title($e->getMessage())
                            ->danger()
                            ->send();
                        $action->halt();
                    }

                    $this->redirect(CotacaoXlsResource::getUrl('view', ['record' => $quotation]));
                }),
        ];
    }
}
