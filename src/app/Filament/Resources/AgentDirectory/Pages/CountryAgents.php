<?php

namespace App\Filament\Resources\AgentDirectory\Pages;

use App\Filament\Resources\AgentDirectory\AgentDirectoryResource;
use App\Filament\Resources\AgentDirectory\Tables\DirectoryAgentsTable;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\ManageRelatedRecords;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\DB;

/**
 * agente/showAgentePais (legado): os agentes do país na ordem de preferência, com a observação do país e a instrução
 * especial mais recente. O diretor libera o país para consulta e inclui, edita, restringe e remove agentes.
 */
class CountryAgents extends ManageRelatedRecords
{
    protected static string $resource = AgentDirectoryResource::class;

    protected static string $relationship = 'agents';

    protected static ?string $modelLabel = 'agente';

    public function getTitle(): string|Htmlable
    {
        return $this->getOwnerRecord()->nome;
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->columns(3)
                    ->schema([
                        ImageEntry::make('flag')
                            ->hiddenLabel()
                            ->state(fn () => AgentDirectoryResource::flagUrl($this->getOwnerRecord()))
                            ->imageHeight(80),
                        TextEntry::make('observacao')
                            ->label('Observações')
                            ->state(fn () => $this->getOwnerRecord()->observacao)
                            ->placeholder('Sem observações')
                            ->formatStateUsing(fn (?string $state) => nl2br(e($state)))
                            ->html(),
                        TextEntry::make('instrucao_especial')
                            ->label('Instrução Especial')
                            ->state(fn () => DB::table('instrucao_especial')
                                ->where('paises_id', $this->getOwnerRecord()->getKey())
                                ->orderByDesc('instrucao_especial_id')
                                ->value('instrucao'))
                            ->formatStateUsing(fn (?string $state) => nl2br(e($state)))
                            ->html(),
                    ]),
                ...parent::content($schema)->getComponents(),
            ]);
    }

    public function table(Table $table): Table
    {
        return DirectoryAgentsTable::configure($table, $this->getOwnerRecord())
            ->recordTitleAttribute('agente_pais_id');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('release')
                ->label(fn () => $this->getOwnerRecord()->ctr_diretorio === 's' ? 'Bloquear consulta' : 'Liberar para consulta')
                ->icon('heroicon-o-eye')
                ->color('gray')
                ->visible(fn () => AgentDirectoryResource::isDirector())
                ->action(fn () => $this->getOwnerRecord()->update(['ctr_diretorio' => $this->getOwnerRecord()->ctr_diretorio === 's' ? 'n' : 's'])),
            Action::make('countryNote')
                ->label('Observações do país')
                ->icon('heroicon-o-pencil-square')
                ->color('gray')
                ->visible(fn () => AgentDirectoryResource::isDirector())
                ->fillForm(fn () => ['observacao' => $this->getOwnerRecord()->observacao])
                ->schema([
                    Textarea::make('observacao')
                        ->label('Observações')
                        ->rows(6),
                ])
                ->action(fn (array $data) => $this->getOwnerRecord()->update(['observacao' => $data['observacao']])),
            AgentDirectoryResource::addAgentAction($this->getOwnerRecord()),
        ];
    }
}
