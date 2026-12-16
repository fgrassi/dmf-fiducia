<?php

namespace App\Filament\Resources\Charges\RelationManagers;

use App\Models\FinChargesArquivoNota;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/**
 * Aba "Arquivos de NF" da cobrança (cobranca/loadArquivos do legado), só para consulta: o último envio no dump é de
 * 05/2022, então envio, edição e exclusão não foram portados. A aba só aparece na cobrança que tem arquivo.
 */
class NfFilesRelationManager extends RelationManager
{
    protected static string $relationship = 'nfFiles';

    protected static ?string $title = 'Arquivos de NF';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord->nfFiles()->exists();
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['createdBy', 'updatedBy']))
            ->defaultSort('created_at')
            ->paginated(false)
            ->columns([
                TextColumn::make('numero_nota_fiscal')
                    ->label('Número NF')
                    ->placeholder('Não Definido'),
                TextColumn::make('nf_nao_tributada')
                    ->label('Número NF não tributada')
                    ->placeholder('Não Definido'),
                TextColumn::make('obs_nf')
                    ->label('Observações')
                    ->wrap()
                    ->placeholder('Não Definido'),
                TextColumn::make('arquivo')
                    ->label('Arquivo')
                    ->url(fn (FinChargesArquivoNota $record) => Storage::disk('tracking_uploads')->url('nfcobranca/'.rawurlencode($record->arquivo)), true),
                TextColumn::make('createdBy.nome')
                    ->label('Criado por'),
                TextColumn::make('created_at')
                    ->label('Criado em')
                    ->dateTime('d/m/Y H:i:s'),
                TextColumn::make('updatedBy.nome')
                    ->label('Atualizado por'),
                TextColumn::make('updated_at')
                    ->label('Atualizado em')
                    ->dateTime('d/m/Y H:i:s'),
            ]);
    }
}
