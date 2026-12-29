<?php

namespace App\Filament\Pages\Relatorios;

use App\Actions\Reports\PreAdviseExceptions;
use App\Filament\Resources\Embarques\EmbarqueResource;
use App\Models\Embarque;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use UnitEnum;

/**
 * reports/embarqueSemPreAviso (legado), "Exceções Pré-Alerta (EXPO)": exportações marítimas com saída há 5 dias ou mais e sem
 * pré-aviso, com a baixa da pendência por justificativa. O menu do legado usa a credencial da lista de instruções especiais (followup).
 */
class PreAdviseExceptionsPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $title = 'Relação de Embarques sem Pré-Alerta';

    protected static ?string $navigationLabel = 'Exceções Pré-Alerta (EXPO)';

    protected static ?string $slug = 'relatorios/excecoes-pre-alerta-expo';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBellSlash;

    protected static string|UnitEnum|null $navigationGroup = 'Relatórios';

    protected static ?int $navigationSort = 44;

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user && $user->hasLegacyCredential('followup') && PreAdviseExceptions::canUse($user);
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                EmbeddedTable::make(),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => app(PreAdviseExceptions::class)->pending()->with(['exportador', 'portoOrigem', 'portoDestino', 'navio']))
            ->defaultSort('saida_efetiva')
            ->paginated([25, 50, 100])
            ->emptyStateHeading('Nenhum embarque sem pré-alerta')
            ->recordUrl(fn (Embarque $record) => EmbarqueResource::getUrl('view', ['record' => $record->getKey()]))
            ->recordActions([
                Action::make('baixar')
                    ->label('Remover')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->modalHeading('Remover pendência de Pré-Alerta')
                    ->modalSubmitActionLabel('Salvar')
                    ->schema([
                        Textarea::make('justificativa')
                            ->label('Justificativa')
                            ->required(),
                    ])
                    ->action(function (Embarque $record, array $data) {
                        try {
                            app(PreAdviseExceptions::class)->dismiss($record->getKey(), $data['justificativa'], auth()->user());
                        } catch (DomainException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title('Pendência removida')->success()->send();
                    }),
            ])
            ->columns([
                TextColumn::make('booking')
                    ->label('Embarque')
                    ->sortable(),
                TextColumn::make('house_bl')
                    ->label('HBL')
                    ->sortable(),
                TextColumn::make('exportador.nome')
                    ->label('Exportador')
                    ->wrap(),
                TextColumn::make('portoOrigem.nome')
                    ->label('Origem'),
                TextColumn::make('portoDestino.nome')
                    ->label('Destino'),
                TextColumn::make('navio.nome')
                    ->label('Navio'),
                TextColumn::make('saida_efetiva')
                    ->label('Saída Efetiva')
                    ->date('d/m/Y')
                    ->sortable(),
            ]);
    }
}
