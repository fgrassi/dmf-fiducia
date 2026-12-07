<?php

namespace App\Filament\Resources\Correios\RelationManagers;

use App\Actions\Correio\AddMailingBooking;
use App\Actions\Correio\RemoveMailingBooking;
use App\Filament\Resources\Correios\Schemas\CorreioForm;
use App\Models\CtrCorreioEmbarque;
use App\Models\Embarque;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** Embarques do envio (showSuccess do legado): inclui e remove reservas, refazendo o rateio da despesa CORREIO. */
class BookingsRelationManager extends RelationManager
{
    protected static string $relationship = 'bookings';

    protected static ?string $title = 'Embarques';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('booking.cliente'))
            ->paginated(false)
            ->emptyStateHeading('Nenhum embarque no envio.')
            ->columns([
                TextColumn::make('booking.booking')->label('Embarque'),
                TextColumn::make('booking.cliente.nome')->label('Cliente'),
            ])
            ->headerActions([
                Action::make('incluir')
                    ->label('Incluir Embarque')
                    ->icon(Heroicon::OutlinedPlus)
                    ->modalWidth('md')
                    ->schema([
                        Select::make('booking_id')
                            ->label('Embarque')
                            ->required()
                            ->searchable()
                            ->getSearchResultsUsing(fn (string $search) => CorreioForm::searchBookings($search))
                            ->getOptionLabelUsing(fn ($value) => Embarque::find($value)?->booking),
                    ])
                    ->action(function (array $data, AddMailingBooking $add, Action $action) {
                        try {
                            $add($this->getOwnerRecord(), (int) $data['booking_id']);
                        } catch (DomainException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();
                            $action->halt();
                        }

                        Notification::make()->title('Embarque Incluído com Sucesso')->success()->send();
                    }),
            ])
            ->recordActions([
                Action::make('remover')
                    ->label('Remover')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Confirmar exclusão?')
                    ->action(function (CtrCorreioEmbarque $record, RemoveMailingBooking $remove, Action $action) {
                        try {
                            $remove($record);
                        } catch (DomainException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();
                            $action->halt();
                        }

                        Notification::make()->title('Embarque Removido com Sucesso')->success()->send();
                    }),
            ]);
    }
}
