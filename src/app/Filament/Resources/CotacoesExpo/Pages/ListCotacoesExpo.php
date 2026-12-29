<?php

namespace App\Filament\Resources\CotacoesExpo\Pages;

use App\Filament\Pages\Reserva\ExportQuotationPerformance;
use App\Filament\Resources\CotacoesExpo\CotacaoExpoResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListCotacoesExpo extends ListRecords
{
    protected static string $resource = CotacaoExpoResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('performance')
                ->label('Performance')
                ->icon('heroicon-o-chart-pie')
                ->color('gray')
                ->visible(fn () => ExportQuotationPerformance::canAccess())
                ->url(ExportQuotationPerformance::getUrl())
                ->openUrlInNewTab(),
            CreateAction::make()
                ->label('Nova cotação'),
        ];
    }
}
