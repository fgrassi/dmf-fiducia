<?php

namespace App\Filament\Resources\Agents\Pages;

use App\Actions\AgentDirectory\AddAgentContact;
use App\Actions\AgentDirectory\DeleteAgentContact;
use App\Filament\Resources\Agents\AgentResource;
use App\Models\AgenteContato;
use App\Models\Pessoa;
use App\Models\Porto;
use Closure;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRelatedRecords;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * agente/listContatos, addContact, removeContact e as edições na linha (legado): os contatos autorizados do agente. E-mail
 * fora do domínio do agente pede justificativa e fica aguardando aprovação.
 */
class ManageAgentContacts extends ManageRelatedRecords
{
    protected static string $resource = AgentResource::class;

    protected static string $relationship = 'agentContacts';

    protected static ?string $title = 'Contatos';

    protected static ?string $navigationLabel = 'Contatos';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-users';

    protected static ?string $modelLabel = 'contato';

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->label('Nome')
                    ->required()
                    ->maxLength(255),
                TextInput::make('cargo')
                    ->label('Cargo')
                    ->maxLength(255),
                TextInput::make('email')
                    ->label('Email')
                    ->email()
                    ->required()
                    ->live(onBlur: true)
                    ->maxLength(100)
                    ->rules([
                        fn (string $operation, ?AgenteContato $record) => function (string $attribute, mixed $value, Closure $fail) use ($operation, $record) {
                            if ($operation === 'edit' && $value !== $record?->email && ! auth()->user()?->hasLegacyCredential('director') && $this->differsFromAgentDomain((string) $value)) {
                                $fail("O e-mail deve ser do domínio do agente ({$this->getOwnerRecord()->domain}). Só o diretor pode alterá-lo para outro domínio.");
                            }
                        },
                    ]),
                Textarea::make('justificativa')
                    ->label('Justificativa')
                    ->helperText(fn () => "O domínio informado é diferente do cadastrado para essa empresa ({$this->getOwnerRecord()->domain}). Por favor insira uma justificativa.")
                    ->required()
                    ->visible(fn (Get $get, string $operation) => $operation === 'create' && $this->differsFromAgentDomain((string) $get('email')))
                    ->columnSpanFull(),
                TextInput::make('telefone')
                    ->label('Telefone')
                    ->maxLength(255),
                TextInput::make('celular')
                    ->label('Celular')
                    ->maxLength(255),
                TextInput::make('skype')
                    ->label('Skype')
                    ->maxLength(255),
                Select::make('porto_id')
                    ->label('Porto')
                    ->options(fn () => $this->agentPorts())
                    ->searchable(),
                Select::make('tipo')
                    ->label('Tipo Contato')
                    ->options(AgenteContato::TYPES),
                Select::make('operacao')
                    ->label('Operação')
                    ->options(AgenteContato::OPERATIONS),
                Select::make('modal')
                    ->label('Modal')
                    ->options(AgenteContato::MODALS)
                    ->default('m'),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->where('autorizado', '1')
                ->with('port')
                ->orderBy(Porto::select('nome')->whereColumn('porto.porto_id', 'agente_contato.porto_id'))
                ->orderBy('name'))
            ->paginated(false)
            ->emptyStateHeading('Nenhum registro encontrado')
            ->columns([
                TextColumn::make('name')
                    ->label('Nome')
                    ->searchable(),
                TextColumn::make('cargo')
                    ->label('Cargo'),
                TextColumn::make('email')
                    ->label('Email')
                    ->searchable()
                    ->url(fn (AgenteContato $record) => $record->email ? "mailto:{$record->email}" : null),
                TextColumn::make('telefone')
                    ->label('Telefone'),
                TextColumn::make('celular')
                    ->label('Celular'),
                TextColumn::make('skype')
                    ->label('Skype'),
                TextColumn::make('port.nome')
                    ->label('Porto'),
                TextColumn::make('tipo')
                    ->label('Tipo Contato')
                    ->formatStateUsing(fn (?string $state) => AgenteContato::TYPES[$state] ?? null),
                TextColumn::make('operacao')
                    ->label('Operação')
                    ->formatStateUsing(fn (?string $state) => AgenteContato::OPERATIONS[$state] ?? null),
                TextColumn::make('modal')
                    ->label('Modal')
                    ->formatStateUsing(fn (?string $state) => AgenteContato::MODALS[$state] ?? null),
            ])
            ->headerActions([
                CreateAction::make()
                    ->label('Adicionar contato')
                    ->using(fn (array $data) => app(AddAgentContact::class)($this->getOwnerRecord(), $data, auth()->user()))
                    ->after(function (AgenteContato $record) {
                        if ($record->autorizado === '0') {
                            Notification::make()
                                ->title('O contato foi adicionado, mas está pendente de aprovação!')
                                ->info()
                                ->send();
                        }
                    }),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make()
                    ->modalDescription('Confirmar exclusão?')
                    ->using(fn (AgenteContato $record) => app(DeleteAgentContact::class)($record))
                    ->failureNotificationTitle('Não foi possível excluir o contato. Pelo menos um contato deste tipo deve estar cadastrado!'),
            ]);
    }

    /** porto/ajax4 (legado): os portos dos países do agente, com o UN Code. @return array<int, string> */
    private function agentPorts(): array
    {
        return Porto::query()
            ->whereIn('ref_pais', $this->getOwnerRecord()->agentCountries()->select('pais_id'))
            ->orderBy('nome')
            ->get(['porto_id', 'nome', 'uncode'])
            ->mapWithKeys(fn (Porto $port) => [$port->porto_id => "{$port->nome}({$port->uncode})"])
            ->all();
    }

    private function differsFromAgentDomain(string $email): bool
    {
        /** @var Pessoa $agent */
        $agent = $this->getOwnerRecord();

        return filled($agent->domain) && filled($email) && str($email)->after('@')->toString() !== $agent->domain;
    }
}
