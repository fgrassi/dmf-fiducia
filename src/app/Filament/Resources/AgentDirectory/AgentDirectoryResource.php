<?php

namespace App\Filament\Resources\AgentDirectory;

use App\Actions\AgentDirectory\AddAgentToCountry;
use App\Actions\AgentDirectory\CreateAgent;
use App\Filament\Resources\AgentDirectory\Pages\CountryAgents;
use App\Filament\Resources\AgentDirectory\Pages\ListDirectoryCountries;
use App\Filament\Resources\AgentDirectory\Pages\SearchDirectoryAgents;
use App\Models\Pais;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use UnitEnum;

/** agente/list2 (legado): Diretórios › Agentes, os países com agentes e, em cada um, os agentes na ordem de preferência. */
class AgentDirectoryResource extends Resource
{
    protected static ?string $model = Pais::class;

    protected static ?string $modelLabel = 'País';

    protected static ?string $pluralModelLabel = 'Diretório de Agentes';

    protected static ?string $navigationLabel = 'Agentes';

    protected static ?string $recordTitleAttribute = 'nome';

    protected static ?string $slug = 'diretorios/agentes';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-globe-alt';

    protected static string|UnitEnum|null $navigationGroup = 'Diretórios';

    protected static ?int $navigationSort = 10;

    /** security.yml do módulo (legado): list2 pede a credencial auxiliares. */
    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->hasLegacyCredential('auxiliares');
    }

    public static function isDirector(): bool
    {
        return (bool) auth()->user()?->hasLegacyCredential('director');
    }

    /** Fora o diretor, só os países liberados para consulta, também na página do país aberta pela URL. */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->when(! self::isDirector(), fn (Builder $query) => $query->where('ctr_diretorio', 's'));
    }

    /** agente/loadPaises (legado): só países com agente. */
    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->whereHas('agents', fn (Builder $query) => $query->whereHas('agent')))
            ->defaultSort('nome')
            ->paginated(false)
            ->contentGrid([
                'md' => 3,
                'xl' => 6,
            ])
            ->columns([
                Stack::make([
                    ImageColumn::make('flag')
                        ->state(fn (Pais $record) => self::flagUrl($record))
                        ->imageHeight(80),
                    TextColumn::make('nome')
                        ->weight(FontWeight::Bold)
                        ->searchable(),
                    TextColumn::make('ctr_diretorio')
                        ->badge()
                        ->formatStateUsing(fn (?string $state) => $state === 's' ? 'Liberado' : 'Não liberado')
                        ->color(fn (?string $state) => $state === 's' ? 'success' : 'gray')
                        ->visible(fn () => self::isDirector()),
                ])->space(2),
            ])
            ->recordUrl(fn (Pais $record) => self::getUrl('country', ['record' => $record]));
    }

    /** Bandeira do país em uploads/flags do tracking (legado), pelo UN Code. */
    public static function flagUrl(Pais $country): string
    {
        return Storage::disk('tracking_uploads')->url($country->uncode ? 'flags/'.strtolower($country->uncode).'.png' : 'no_logo.png');
    }

    /** "Novo registro" (legado): agente, país e um contato; sem país fixo, escolhe o país. Só o diretor. */
    public static function addAgentAction(?Pais $country = null): Action
    {
        return Action::make('addAgent')
            ->label('Novo registro')
            ->icon('heroicon-o-plus')
            ->visible(fn () => self::isDirector())
            ->modalWidth('lg')
            ->schema([
                Select::make('pais_id')
                    ->label('País')
                    ->options(fn () => Pais::orderBy('nome')->pluck('nome', 'paises_id'))
                    ->searchable()
                    ->required()
                    ->hidden($country !== null),
                self::agentSelect(),
                TextInput::make('nome')
                    ->label('Nome Contato')
                    ->required()
                    ->maxLength(255),
                TextInput::make('email')
                    ->label('Email Contato')
                    ->email()
                    ->required()
                    ->maxLength(100),
            ])
            ->action(function (array $data, Action $action) use ($country) {
                $added = app(AddAgentToCountry::class)(
                    (int) $data['agente_id'],
                    (int) ($country?->getKey() ?? $data['pais_id']),
                    $data['nome'],
                    $data['email'],
                    (int) auth()->id(),
                );

                if (! $added) {
                    Notification::make()->title('Agente já cadastrado no país!')->danger()->send();
                    $action->halt();
                }

                Notification::make()->title('Agente incluído')->success()->send();
            });
    }

    /** agente/combo (legado): agentes (tipo 1) ainda fora do diretório, ou um novo cadastrado pelo nome. */
    private static function agentSelect(): Select
    {
        return Select::make('agente_id')
            ->label('Agente')
            ->options(fn () => DB::table('pessoa as p')
                ->join('pessoa_tipo_pessoa as ptp', 'ptp.pessoa_id', '=', 'p.pessoa_id')
                ->where('ptp.tipo_pessoa_id', CreateAgent::AGENT_TYPE)
                ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('agente_pais as ap')->whereColumn('ap.agente_id', 'p.pessoa_id'))
                ->orderBy('p.nome')
                ->pluck('p.nome', 'p.pessoa_id'))
            ->searchable()
            ->required()
            ->createOptionForm([
                TextInput::make('nome')
                    ->label('Nome do agente')
                    ->required()
                    ->maxLength(255),
            ])
            ->createOptionUsing(fn (array $data) => app(CreateAgent::class)($data['nome'], (int) auth()->id()));
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDirectoryCountries::route('/'),
            'search' => SearchDirectoryAgents::route('/busca'),
            'country' => CountryAgents::route('/{record}'),
        ];
    }
}
