<?php

namespace App\Filament\Resources\Agents\Pages;

use App\Actions\PersonExpenses\SavePersonExpense;
use App\Filament\Resources\Agents\AgentResource;
use App\Filament\Resources\BrokerExpenses\BrokerExpenseResource;
use App\Filament\Resources\PersonExpenses\PersonExpenseResource;
use App\Models\MatrizDespesaPessoa;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ManageRelatedRecords;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * agente/addDespesa, saveExpense e removeExpense (legado): as despesas vigentes da matriz do agente, com o formulário da
 * Matriz Despesa Pessoa.
 *
 * Diferença do legado: o filtro de vigência comparava `due_to` com a data sem aspas (uma conta, não uma data) e mostrava
 * também as vencidas.
 */
class ManageAgentExpenses extends ManageRelatedRecords
{
    protected static string $resource = AgentResource::class;

    protected static string $relationship = 'expenseMatrix';

    protected static ?string $title = 'Matriz de Despesas';

    protected static ?string $navigationLabel = 'Matriz de Despesas';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-currency-dollar';

    protected static ?string $modelLabel = 'despesa';

    public function form(Schema $schema): Schema
    {
        return PersonExpenseResource::form($schema);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->where(fn (Builder $query) => $query->whereNull('due_to')->orWhere('due_to', '>=', today()->toDateString()))
                ->with(['expense', 'equipment', 'port', 'currency']))
            ->paginated(false)
            ->emptyStateHeading('Nenhum registro encontrado')
            ->columns([
                TextColumn::make('expense.name')
                    ->label('Despesa')
                    ->wrap(),
                TextColumn::make('impor_expor')
                    ->label('Tipo')
                    ->formatStateUsing(fn (?string $state) => PersonExpenseResource::TYPES[$state] ?? null),
                TextColumn::make('equipment.nome')
                    ->label('Equipamento'),
                TextColumn::make('port.nome')
                    ->label('Porto'),
                TextColumn::make('currency.symbol')
                    ->label('Moeda'),
                TextColumn::make('expense_value')
                    ->label('Valor')
                    ->numeric(2, ',', '.'),
                TextColumn::make('billing')
                    ->label('Tipo de Cobrança')
                    ->formatStateUsing(fn (?string $state) => BrokerExpenseResource::BILLINGS[$state] ?? null),
                TextColumn::make('due_from')
                    ->label('Validade (de)')
                    ->date('d/m/Y'),
                TextColumn::make('due_to')
                    ->label('Validade (até)')
                    ->date('d/m/Y'),
            ])
            ->headerActions([
                CreateAction::make()
                    ->label('Adicionar despesa')
                    ->using(fn (array $data) => app(SavePersonExpense::class)([...$data, 'pessoa_id' => $this->getOwnerRecord()->getKey()], auth()->user())),
            ])
            ->recordActions([
                EditAction::make()
                    ->using(fn (MatrizDespesaPessoa $record, array $data) => app(SavePersonExpense::class)($data, auth()->user(), $record)),
                DeleteAction::make()
                    ->modalDescription('Confirmar exclusão?'),
            ]);
    }
}
