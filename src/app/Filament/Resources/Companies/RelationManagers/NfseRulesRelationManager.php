<?php

namespace App\Filament\Resources\Companies\RelationManagers;

use App\Actions\NfseRules\SaveNfseRule;
use App\Filament\Resources\NfseRules\NfseRuleResource;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Field;
use Filament\Schemas\Schema;
use Filament\Tables\Table;

class NfseRulesRelationManager extends ClientFinanceRelationManager
{
    protected static string $relationship = 'nfseRules';

    protected static ?string $title = 'NFS-e';

    protected static string $financeResource = NfseRuleResource::class;

    public function form(Schema $schema): Schema
    {
        $schema = parent::form($schema);

        // na ficha a regra é sempre do cliente; a de grupo continua na tela geral
        foreach ($schema->getComponents(withHidden: true) as $field) {
            if ($field instanceof Field && in_array($field->getName(), ['scope', 'grupo_empresa_id'], true)) {
                $field->hidden();
            }
        }

        return $schema;
    }

    public function table(Table $table): Table
    {
        return parent::table($table)
            ->description('Regras só deste cliente. A regra de um grupo de empresas, que vale quando o cliente não tem a própria, fica na tela geral de NFS-e.');
    }

    protected function createAction(): CreateAction
    {
        return CreateAction::make()
            ->label('Adicionar regra')
            ->using(fn (array $data) => app(SaveNfseRule::class)($data, auth()->id()));
    }
}
