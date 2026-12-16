<?php

namespace App\Filament\Resources\Companies\RelationManagers;

use Filament\Actions\CreateAction;
use Filament\Forms\Components\Field;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Aba Financeiro da ficha da empresa: cada cadastro reaproveita o formulário e a tabela da sua tela geral, restritos à empresa aberta
 * (o campo do cliente vem preenchido e travado, e as colunas do nome dele somem).
 */
abstract class ClientFinanceRelationManager extends RelationManager
{
    private const CLIENT_FIELDS = ['ref_client', 'ref_pessoa', 'pessoa_id'];

    private const CLIENT_COLUMNS = ['client.nome', 'client.cnpj', 'pessoa.nome'];

    /** @var class-string<resource> */
    protected static string $financeResource;

    /** A página é de visualização só na moldura: os cadastros são editáveis. */
    public function isReadOnly(): bool
    {
        return false;
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return static::$financeResource::canAccess();
    }

    public function form(Schema $schema): Schema
    {
        $schema = static::$financeResource::form($schema);

        foreach ($schema->getComponents(withHidden: true) as $field) {
            if ($field instanceof Field && in_array($field->getName(), self::CLIENT_FIELDS, true)) {
                $field
                    ->default($this->getOwnerRecord()->getKey())
                    ->disabled()
                    ->dehydrated()
                    // o valor gravado é sempre o da ficha, mesmo que o do navegador tenha sido alterado
                    ->dehydrateStateUsing(fn () => $this->getOwnerRecord()->getKey());
            }
        }

        return $schema;
    }

    public function table(Table $table): Table
    {
        $table = static::$financeResource::table($table)
            ->modelLabel(static::$financeResource::getModelLabel())
            // as telas gerais ordenam pelo nome do cliente, que aqui é sempre o mesmo
            ->defaultSort(null)
            ->headerActions([$this->createAction()]);

        foreach (self::CLIENT_COLUMNS as $column) {
            $table->getColumn($column)?->hidden();
        }

        return $table;
    }

    protected function createAction(): CreateAction
    {
        return CreateAction::make();
    }
}
