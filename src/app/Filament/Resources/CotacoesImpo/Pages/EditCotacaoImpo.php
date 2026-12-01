<?php

namespace App\Filament\Resources\CotacoesImpo\Pages;

use App\Actions\CotacaoImpo\UpdateQuotation;
use App\Filament\Resources\CotacoesImpo\CotacaoImpoResource;
use App\Models\CotacaoImpoContainer;
use DomainException;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditCotacaoImpo extends EditRecord
{
    protected static string $resource = CotacaoImpoResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['equipamentos_linhas'] = $this->getRecord()->equipamentos()
            ->map(fn (CotacaoImpoContainer $row) => [
                'salvo' => true,
                'tipo_container_id' => (int) $row->tipo_container_id,
                'quantidade' => (int) $row->quantidade,
                'flag_imo' => (bool) $row->flag_imo,
            ])
            ->all();

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $data['equipamentos'] = array_values($data['equipamentos_linhas'] ?? []);

        try {
            return app(UpdateQuotation::class)($record, $data, auth()->user());
        } catch (DomainException $e) {
            Notification::make()
                ->title($e->getMessage())
                ->danger()
                ->send();

            $this->halt(shouldRollbackDatabaseTransaction: true);
        }
    }

    protected function getRedirectUrl(): string
    {
        return CotacaoImpoResource::getUrl('view', ['record' => $this->getRecord()]);
    }
}
