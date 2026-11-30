<?php

namespace App\Filament\Pages;

use App\Filament\Resources\Embarques\EmbarqueResource;
use App\Models\Embarque;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;
use UnitEnum;

/** common/listPrioritarios (legado), "Embarques Prioritários - IMPO": as importações prioritárias ainda abertas. */
class PriorityBookings extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $title = 'Embarques Prioritários - Importação';

    protected static ?string $navigationLabel = 'Prioritários';

    protected static ?string $slug = 'booking/prioritarios';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFlag;

    protected static string|UnitEnum|null $navigationGroup = 'Reserva';

    protected static ?string $navigationParentItem = 'Booking';

    protected static ?int $navigationSort = 13;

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
        return $table
            ->query(fn () => Embarque::query()
                ->openableInLegacy()
                ->where('flag_prioritario', 1)
                ->where('impor_expor', 'i')
                ->where('finalizado', 'n')
                ->with(['cliente', 'armador', 'portoDestino', 'navio', 'navioDestino']))
            ->defaultSort('chegada_prevista')
            ->paginated([25, 50, 100])
            ->emptyStateHeading('Nenhum embarque prioritário em aberto')
            ->recordUrl(fn (Embarque $record) => EmbarqueResource::getUrl('view', ['record' => $record->getKey()]))
            ->columns([
                TextColumn::make('booking')
                    ->label('Booking')
                    ->searchable(),
                TextColumn::make('cliente.nome')
                    ->label('Cliente')
                    ->wrap(),
                TextColumn::make('armador.nome')
                    ->label('Armador'),
                TextColumn::make('chegada_prevista')
                    ->label('Previsão de chegada')
                    ->date('d/m/Y')
                    ->sortable(),
                TextColumn::make('portoDestino.nome')
                    ->label('Destino'),
                TextColumn::make('master_bl')
                    ->label('MBL')
                    ->searchable(),
                TextColumn::make('containers')
                    ->label('Container')
                    ->state(fn (Embarque $record) => DB::table('bl')
                        ->join('container', 'container.bl_id', '=', 'bl.bl_id')
                        ->where('bl.embarque_id', $record->getKey())
                        ->whereNotNull('container.numero')
                        ->orderBy('container.container_id')
                        ->pluck('container.numero')
                        ->all())
                    ->listWithLineBreaks(),
                TextColumn::make('navios')
                    ->label('Navios')
                    ->state(fn (Embarque $record) => implode(' / ', array_filter([$record->navio?->nome, $record->navioDestino?->nome]))),
                TextColumn::make('free_time')
                    ->label('Free time'),
            ]);
    }
}
