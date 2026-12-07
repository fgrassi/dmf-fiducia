<?php

namespace App\Filament\Resources\AgentDirectory\Pages;

use App\Filament\Resources\AgentDirectory\AgentDirectoryResource;
use App\Filament\Resources\AgentDirectory\Tables\DirectoryAgentsTable;
use App\Models\AgentePais;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** agente/listAgentes (legado): busca de agentes em todos os países, pelo nome ou pelo e-mail de um contato autorizado. */
class SearchDirectoryAgents extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string $resource = AgentDirectoryResource::class;

    protected static ?string $title = 'Buscar agente';

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                EmbeddedTable::make(),
            ]);
    }

    public function table(Table $table): Table
    {
        return DirectoryAgentsTable::configure($table)
            ->query(AgentePais::query())
            ->filters([
                Filter::make('email')
                    ->schema([
                        TextInput::make('email')
                            ->label('E-mail do contato'),
                    ])
                    ->query(fn (Builder $query, array $data) => $query->when($data['email'] ?? null, fn (Builder $query, string $email) => $query
                        ->whereExists(fn ($query) => $query->selectRaw('1')
                            ->from('agente_contato as ac')
                            ->whereColumn('ac.ref_pessoa', 'agente_pais.agente_id')
                            ->where('ac.email', 'like', "%{$email}%")
                            ->where('ac.autorizado', '1'))))
                    ->indicateUsing(fn (array $data) => filled($data['email'] ?? null) ? 'E-mail: '.$data['email'] : null),
            ]);
    }
}
