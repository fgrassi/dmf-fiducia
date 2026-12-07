<?php

namespace App\Filament\Resources\Correios\Tables;

use App\Actions\Correio\DeleteMailing;
use App\Actions\Correio\UpdateMailing;
use App\Filament\Resources\Correios\CorreioResource;
use App\Models\ControleCorreio;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\TextInputColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** list do legado: número do Sedex e valor se editam na linha. */
class CorreiosTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('estado'))
            ->defaultSort(fn (Builder $query) => $query->orderByDesc('data_envio')->orderByDesc('controle_correio_id'))
            ->paginationPageOptions([50, 100])
            ->defaultPaginationPageOption(50)
            ->recordUrl(fn (ControleCorreio $record) => CorreioResource::getUrl('view', ['record' => $record]))
            ->columns([
                TextColumn::make('controle_correio_id')
                    ->label('Id')
                    ->sortable(),
                TextColumn::make('data_envio')
                    ->label('Data de Envio')
                    ->date('d/m/Y')
                    ->sortable(),
                TextColumn::make('destinatario')
                    ->label('Destinatário')
                    ->searchable(),
                TextColumn::make('estado.nome')
                    ->label('Estado'),
                TextInputColumn::make('num_sedex')
                    ->label('Número Sedex')
                    ->rules(['nullable', 'max:255']),
                TextInputColumn::make('valor')
                    ->label('Valor')
                    ->type('number')
                    ->step(0.01)
                    ->rules(['nullable', 'numeric', 'min:0'])
                    ->updateStateUsing(function (ControleCorreio $record, $state) {
                        try {
                            app(UpdateMailing::class)($record, ['valor' => filled($state) ? (float) $state : null]);
                        } catch (DomainException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return $record->valor;
                        }

                        return $state;
                    }),
            ])
            ->filters([
                Filter::make('busca')
                    ->columnSpanFull()
                    ->columns(2)
                    ->schema([
                        TextInput::make('num_sedex')->label('Número Sedex'),
                        TextInput::make('booking')->label('Booking'),
                    ])
                    ->query(function (Builder $query, array $data) {
                        $like = fn (string $value) => '%'.trim($value).'%';

                        return $query
                            ->when(filled(trim((string) ($data['num_sedex'] ?? ''))), fn (Builder $query) => $query->where('num_sedex', 'like', $like($data['num_sedex'])))
                            ->when(filled(trim((string) ($data['booking'] ?? ''))), fn (Builder $query) => $query->whereIn(
                                'controle_correio_id',
                                DB::table('ctr_correio_embarque')
                                    ->join('embarque', 'embarque.embarque_id', '=', 'ctr_correio_embarque.embarque_id')
                                    ->where('embarque.booking', 'like', $like($data['booking']))
                                    ->select('ctr_correio_embarque.controle_correio_id'),
                            ));
                    }),
            ])
            ->recordActions([
                ViewAction::make()
                    ->label('Exibir'),
                Action::make('excluir')
                    ->label('Excluir')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Confirmar exclusão?')
                    ->action(function (ControleCorreio $record, DeleteMailing $delete) {
                        try {
                            $delete($record);
                        } catch (DomainException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title('Registro Removido com Sucesso')->success()->send();
                    }),
            ]);
    }
}
