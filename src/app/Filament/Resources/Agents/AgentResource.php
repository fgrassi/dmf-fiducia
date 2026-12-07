<?php

namespace App\Filament\Resources\Agents;

use App\Filament\Resources\Agents\Pages\AgentHistory;
use App\Filament\Resources\Agents\Pages\EditAgent;
use App\Filament\Resources\Agents\Pages\ListAgents;
use App\Filament\Resources\Agents\Pages\ManageAgentContacts;
use App\Filament\Resources\Agents\Pages\ManageAgentExpenses;
use App\Filament\Resources\Agents\Pages\ManageAgentOffices;
use App\Filament\Resources\Agents\Pages\ViewAgent;
use App\Filament\Resources\Agents\Schemas\AgentForm;
use App\Filament\Resources\Agents\Schemas\AgentInfolist;
use App\Models\Pessoa;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Pages\Enums\SubNavigationPosition;
use Filament\Resources\Pages\Page;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;
use UnitEnum;

/**
 * agente (legado): o cadastro do agente, aberto pelo Diretório de Agentes, com as abas Dados, Editar, Contatos, Matriz de
 * Despesas, Escritórios e Histórico. A lista de agentes (agente/list) é só do diretor, como no legado.
 */
class AgentResource extends Resource
{
    public const AGENT_TYPE = 1;

    protected static ?string $model = Pessoa::class;

    protected static ?string $modelLabel = 'Agente';

    protected static ?string $pluralModelLabel = 'Agentes';

    protected static ?string $navigationLabel = 'Agentes';

    protected static ?string $recordTitleAttribute = 'nome';

    protected static ?string $slug = 'cadastros/agentes';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-globe-americas';

    protected static string|UnitEnum|null $navigationGroup = 'Cadastros';

    protected static ?int $navigationSort = 21;

    protected static ?SubNavigationPosition $subNavigationPosition = SubNavigationPosition::Top;

    /** As telas do agente: quem chega pelo diretório (auxiliares) ou o diretor. */
    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->hasLegacyCredential(['auxiliares', 'director']);
    }

    /** security.yml do módulo (legado): agente/list pede a credencial director. */
    public static function isDirector(): bool
    {
        return (bool) auth()->user()?->hasLegacyCredential('director');
    }

    public static function shouldRegisterNavigation(): bool
    {
        return self::isDirector();
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->whereExists(fn ($query) => $query->selectRaw('1')
                ->from('pessoa_tipo_pessoa as ptp')
                ->whereColumn('ptp.pessoa_id', 'pessoa.pessoa_id')
                ->where('ptp.tipo_pessoa_id', self::AGENT_TYPE));
    }

    public static function form(Schema $schema): Schema
    {
        return AgentForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return AgentInfolist::configure($schema);
    }

    /** agente/list (legado): logotipo, nome e CNPJ, por nome. */
    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('nome')
            ->columns([
                ImageColumn::make('foto')
                    ->label('')
                    ->state(fn (Pessoa $record) => Storage::disk('tracking_uploads')->url($record->foto ? 'pessoas/'.$record->foto : 'no_logo.png'))
                    ->imageHeight(40),
                TextColumn::make('nome')
                    ->label('Nome')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('cnpj')
                    ->label('CNPJ - NIF'),
                TextColumn::make('pessoa_id')
                    ->label('Id')
                    ->sortable(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getRecordSubNavigation(Page $page): array
    {
        return $page->generateNavigationItems([
            ViewAgent::class,
            EditAgent::class,
            ManageAgentContacts::class,
            ManageAgentExpenses::class,
            ManageAgentOffices::class,
            AgentHistory::class,
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAgents::route('/'),
            'view' => ViewAgent::route('/{record}'),
            'edit' => EditAgent::route('/{record}/editar'),
            'contacts' => ManageAgentContacts::route('/{record}/contatos'),
            'expenses' => ManageAgentExpenses::route('/{record}/matriz-despesas'),
            'offices' => ManageAgentOffices::route('/{record}/escritorios'),
            'history' => AgentHistory::route('/{record}/historico'),
        ];
    }
}
