<?php

namespace App\Filament\Pages\Reserva;

use App\Actions\Booking\Favorites;
use App\Enums\OperationType;
use App\Filament\Resources\Embarques\EmbarqueResource;
use App\Models\Embarque;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use UnitEnum;

/** common/favoritos (legado): as reservas favoritas do usuário, com a saída e a chegada efetivas no lugar das previstas. */
class FavoriteBookings extends Page implements HasTable
{
    use InteractsWithTable;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $title = 'Embarques Favoritos';

    protected static ?string $navigationLabel = 'Favoritos';

    protected static ?string $slug = 'booking/favoritos';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedStar;

    protected static string|UnitEnum|null $navigationGroup = 'Reserva';

    protected static ?int $navigationSort = 12;

    public static function canAccess(): bool
    {
        return EmbarqueResource::canAccess();
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        $date = fn (string $name, string $label, string $actual, string $planned) => TextColumn::make($name)
            ->label($label)
            ->state(fn (Embarque $record) => $record->{$actual} ?: $record->{$planned})
            ->date('d/m/Y')
            // Como no legado, a data efetiva aparece destacada.
            ->color(fn (Embarque $record) => $record->{$actual} ? 'success' : null)
            ->tooltip(fn (Embarque $record) => $record->{$actual} ? 'Data efetiva' : 'Data prevista');

        return $table
            ->query(fn () => app(Favorites::class)->listing(auth()->user())->openableInLegacy()->with(['cliente', 'agente']))
            ->defaultSort('embarque_id', 'desc')
            ->paginated([25, 50, 100])
            ->emptyStateHeading('Nenhum embarque favoritado')
            ->emptyStateDescription('Use a estrela na tela da reserva.')
            ->recordUrl(fn (Embarque $record) => EmbarqueResource::getUrl('view', ['record' => $record->getKey()]))
            ->columns([
                TextColumn::make('booking')
                    ->label('Embarque')
                    ->searchable(),
                TextColumn::make('impor_expor')
                    ->label('Impo/Expo')
                    ->formatStateUsing(fn (?string $state) => OperationType::labelFor($state)),
                TextColumn::make('tipo_embarque')
                    ->label('Modal')
                    ->formatStateUsing(fn (?string $state) => Embarque::TYPES[$state] ?? null),
                TextColumn::make('cliente.nome')
                    ->label('Cliente')
                    ->wrap(),
                TextColumn::make('agente.nome')
                    ->label('Agente')
                    ->wrap(),
                $date('etd', 'ETD', 'saida_efetiva', 'saida_prevista'),
                $date('eta', 'ETA', 'chegada_efetiva', 'chegada_prevista'),
            ])
            ->recordActions([
                Action::make('remover')
                    ->label('Remover')
                    ->icon(Heroicon::OutlinedStar)
                    ->color('gray')
                    ->requiresConfirmation()
                    ->modalHeading('Remover dos favoritos?')
                    ->action(function (Embarque $record) {
                        app(Favorites::class)->remove($record, auth()->user());

                        Notification::make()->title('Removido dos favoritos')->success()->send();
                    }),
            ]);
    }
}
