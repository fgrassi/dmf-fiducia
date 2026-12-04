<?php

namespace App\Filament\Resources\CotacoesXls\Pages;

use App\Actions\CotacaoXls\DuplicateTariff;
use App\Actions\CotacaoXls\ExportTariff;
use App\Actions\CotacaoXls\TariffEquipment;
use App\Filament\Resources\CotacoesXls\CotacaoXlsResource;
use App\Filament\Resources\CotacoesXls\RelationManagers\FeesRelationManager;
use App\Models\Armador;
use App\Models\TipoContainer;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Resources\RelationManagers\RelationGroup;

/**
 * A página é recarregada depois das ações que mudam os equipamentos, porque eles são as colunas das duas abas, e depois de incluir um
 * armador, porque cada armador tem a sua tabela de taxas de destino.
 */
class ViewCotacaoXls extends ViewRecord
{
    protected static string $resource = CotacaoXlsResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('excel')
                ->label('Gerar Excel')
                ->icon('heroicon-o-table-cells')
                ->color('gray')
                ->modalWidth('md')
                ->modalSubmitActionLabel('Gerar')
                ->schema([
                    Toggle::make('armador')
                        ->label('Mostrar o armador e as observações')
                        ->default(true),
                ])
                ->action(fn (array $data) => app(ExportTariff::class)($this->getRecord(), (bool) $data['armador'])),
            Action::make('incluirEquipamento')
                ->label('Incluir equipamento')
                ->icon('heroicon-o-plus')
                ->color('gray')
                ->modalWidth('md')
                ->schema([
                    Select::make('tipo_container_id')
                        ->label('Equipamento')
                        ->required()
                        ->searchable()
                        ->options(fn () => TipoContainer::query()->whereKeyNot($this->getRecord()->equipmentIds())->orderBy('nome')->pluck('nome', 'tipo_container_id')),
                ])
                ->action(fn (array $data) => $this->changeEquipment(fn () => app(TariffEquipment::class)->add($this->getRecord(), (int) $data['tipo_container_id']))),
            Action::make('removerEquipamento')
                ->label('Remover equipamento')
                ->icon('heroicon-o-minus')
                ->color('danger')
                ->modalWidth('md')
                ->modalDescription('Esta ação não pode ser desfeita!')
                ->schema([
                    Select::make('tipo_container_id')
                        ->label('Equipamento')
                        ->required()
                        ->options(fn () => TipoContainer::query()->whereKey($this->getRecord()->equipmentIds())->orderBy('nome')->pluck('nome', 'tipo_container_id')),
                ])
                ->action(fn (array $data) => $this->changeEquipment(fn () => app(TariffEquipment::class)->remove($this->getRecord(), (int) $data['tipo_container_id']))),
            Action::make('duplicar')
                ->label('Duplicar')
                ->icon('heroicon-o-document-duplicate')
                ->color('gray')
                ->modalHeading('Tem certeza que deseja Duplicar?')
                ->modalWidth('md')
                ->schema([
                    CotacaoXlsResource::client()
                        ->label('Outro cliente')
                        ->helperText('Em branco, a cópia é para o mesmo cliente. Para um cliente com armadores vinculados, só vão os armadores dele.'),
                ])
                ->action(fn (array $data) => $this->duplicate(($data['cliente_id'] ?? null) ? (int) $data['cliente_id'] : null)),
        ];
    }

    /** As taxas de destino numa tabela por armador, uma embaixo da outra na mesma aba. */
    protected function getAllRelationManagers(): array
    {
        $tariff = $this->getRecord();
        $carrierIds = $tariff->carrierIds()->merge($tariff->despesas()->pluck('armador_id'));

        return [
            ...parent::getAllRelationManagers(),
            RelationGroup::make('Taxas de destino', Armador::query()
                ->whereKey($carrierIds->unique()->all())
                ->orderBy('nome')
                ->pluck('armador_id')
                ->map(fn (int $carrierId) => FeesRelationManager::make(['armadorId' => $carrierId]))
                ->all()),
        ];
    }

    private function changeEquipment(callable $change): void
    {
        $change();

        $this->redirect(CotacaoXlsResource::getUrl('view', ['record' => $this->getRecord()]));
    }

    private function duplicate(?int $clientId): void
    {
        $copy = app(DuplicateTariff::class)($this->getRecord(), auth()->user(), $clientId);

        Notification::make()
            ->title('Registro duplicado com sucesso!')
            ->success()
            ->send();

        $this->redirect(CotacaoXlsResource::getUrl('view', ['record' => $copy]));
    }
}
