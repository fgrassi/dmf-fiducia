<?php

namespace App\Filament\Resources\ExpenseAccounts;

use App\Filament\Clusters\ExpenseSettings;
use App\Filament\Resources\ExpenseAccounts\Pages\ManageExpenseAccounts;
use App\Models\PlanoContaDespesa;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * despesa/planoContaDespesa (legado): plano de contas das despesas. O código só tem dígitos e é único, o nome vai em maiúsculas;
 * a conta com categorias associadas não é excluída.
 */
class ExpenseAccountResource extends Resource
{
    protected static ?string $model = PlanoContaDespesa::class;

    protected static ?string $modelLabel = 'Conta';

    protected static ?string $pluralModelLabel = 'Plano de contas';

    protected static ?string $navigationLabel = 'Plano de contas';

    protected static ?string $slug = 'plano-de-contas';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-list-bullet';

    protected static ?string $cluster = ExpenseSettings::class;

    protected static ?int $navigationSort = 4;

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->canManageCompanyExpenses();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('codigo')
                    ->label('Código')
                    ->required()
                    ->maxLength(20)
                    ->dehydrateStateUsing(fn (?string $state) => preg_replace('/\D/', '', (string) $state))
                    ->rules([fn () => function (string $attribute, mixed $value, \Closure $fail) {
                        if (preg_replace('/\D/', '', (string) $value) === '') {
                            $fail('Informe o código.');
                        }
                    }])
                    ->unique(ignoreRecord: true, modifyRuleUsing: null)
                    ->validationMessages(['unique' => 'Já existe uma conta com este código.']),
                TextInput::make('classificacao')
                    ->label('Classificação')
                    ->maxLength(40)
                    ->dehydrateStateUsing(fn (?string $state) => filled(trim((string) $state)) ? trim($state) : null),
                TextInput::make('nome')
                    ->label('Nome')
                    ->required()
                    ->maxLength(255)
                    ->dehydrateStateUsing(fn (?string $state) => mb_strtoupper(trim((string) $state), 'UTF-8')),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            // PlanoContaDespesaTable::listar: pelo primeiro número da classificação, depois pelo nome
            ->defaultSort(fn (Builder $query) => $query->orderByRaw('CAST(classificacao AS UNSIGNED)')->orderBy('nome'))
            ->columns([
                TextColumn::make('codigo')
                    ->label('Código')
                    ->searchable(),
                TextColumn::make('classificacao')
                    ->label('Classificação')
                    ->searchable(),
                TextColumn::make('nome')
                    ->label('Nome')
                    ->searchable(),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make()
                    ->hidden(fn (PlanoContaDespesa $record) => $record->isReferenced()),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageExpenseAccounts::route('/'),
        ];
    }
}
