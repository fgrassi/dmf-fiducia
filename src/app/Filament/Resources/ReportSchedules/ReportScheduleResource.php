<?php

namespace App\Filament\Resources\ReportSchedules;

use App\Filament\Resources\ReportSchedules\Pages\ManageReportSchedules;
use App\Models\EnviaReserva;
use App\Models\Pessoa;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Select;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

/**
 * relEnvioRelatorio (legado), "Envio de Relatórios": os clientes que recebem o relatório de reservas, com o dia da semana e a hora
 * do envio. A página do cliente (show) do legado, com as agendas dele, é a busca pelo nome nesta lista.
 */
class ReportScheduleResource extends Resource
{
    protected static ?string $model = EnviaReserva::class;

    protected static ?string $modelLabel = 'envio de relatório';

    protected static ?string $pluralModelLabel = 'Envio de Relatórios';

    protected static ?string $navigationLabel = 'Envio de Relatórios';

    protected static ?string $slug = 'relatorios/envio-relatorios';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPaperAirplane;

    protected static string|UnitEnum|null $navigationGroup = 'Relatórios';

    protected static ?int $navigationSort = 80;

    /** security.yml do módulo (legado): credencial relatorio. */
    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->hasLegacyCredential('relatorio');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(3)
            ->components([
                Select::make('cliente_id')
                    ->label('Cliente')
                    ->required()
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search) => Pessoa::query()->where('nome', 'like', "%{$search}%")->orderBy('nome')->limit(30)->pluck('nome', 'pessoa_id'))
                    ->getOptionLabelUsing(fn ($value) => Pessoa::query()->whereKey($value)->value('nome'))
                    ->columnSpanFull(),
                Select::make('tipo_cliente')
                    ->label('Tipo')
                    ->required()
                    ->default('importador')
                    ->options(EnviaReserva::CLIENT_TYPES),
                Select::make('diadasemana')
                    ->label('Dia da Semana')
                    ->required()
                    ->default(1)
                    ->options(array_map(mb_strtoupper(...), EnviaReserva::WEEKDAYS)),
                Select::make('hora_envio')
                    ->label('Hora do Envio')
                    ->required()
                    ->default(0)
                    ->options(collect(range(0, 23))->mapWithKeys(fn (int $hour) => [$hour => sprintf('%02d', $hour)])),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('cliente'))
            ->defaultSort(fn ($query) => $query->orderBy(Pessoa::query()->select('nome')->whereColumn('pessoa.pessoa_id', 'enviareserva.cliente_id')))
            ->defaultPaginationPageOption(30)
            ->emptyStateHeading('Nenhum registro encontrado')
            ->columns([
                TextColumn::make('cliente.nome')
                    ->label('Cliente')
                    ->wrap()
                    ->searchable(),
                TextColumn::make('tipo_cliente')
                    ->label('Tipo')
                    ->formatStateUsing(fn (?string $state) => EnviaReserva::CLIENT_TYPES[$state] ?? ucwords((string) $state)),
                TextColumn::make('horario_envio')
                    ->label('Envio')
                    ->formatStateUsing(fn (?string $state, EnviaReserva $record) => substr((string) $state, 11, 2).'h, '.(EnviaReserva::WEEKDAYS[(int) $record->diadasemana] ?? '')),
            ])
            ->filters([
                SelectFilter::make('diadasemana')
                    ->label('Dia da Semana')
                    ->options(EnviaReserva::WEEKDAYS),
            ])
            ->recordActions([
                DeleteAction::make()
                    ->modalDescription('Confirmar exclusão?'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageReportSchedules::route('/'),
        ];
    }
}
