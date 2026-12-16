<?php

namespace App\Filament\Support;

use App\Filament\Pages\ArrivalConfirmations;
use App\Filament\Pages\DepartureConfirmations;
use App\Filament\Pages\ExportTrackingControl;
use App\Filament\Pages\ImportTrackingControl;
use App\Filament\Pages\TransitTimeByCarrier;
use App\Filament\Pages\TransitTimeByPort;
use App\Filament\Resources\AccountingCovers\Pages\ListAccountingCovers;
use App\Filament\Resources\Demurrages\Pages\ListDemurrages;
use App\Filament\Resources\Detentions\Pages\ListDetentions;
use App\Filament\Resources\ExportFollowUps\Pages\ManageExportFollowUps;
use App\Filament\Resources\ImportFollowUps\Pages\ManageImportFollowUps;
use App\Filament\Resources\ManualAccountingCovers\Pages\ListManualAccountingCovers;

/**
 * Telas que são abas umas das outras. No menu há um item só, o da primeira de cada grupo (com o nome do conjunto e marcado também nas outras);
 * as demais não se registram no menu. Cada uma continua com a sua tabela, URL e permissão, e as de um grupo pedem a mesma credencial.
 */
class ScreenTabs
{
    /** @var list<array<string, class-string>> rótulo da aba => página */
    public const GROUPS = [
        ['Capas normais' => ListAccountingCovers::class, 'Capas manuais' => ListManualAccountingCovers::class],
        ['Demurrage' => ListDemurrages::class, 'Detention' => ListDetentions::class],
        ['Importação' => ImportTrackingControl::class, 'Exportação' => ExportTrackingControl::class],
        ['Embarque' => DepartureConfirmations::class, 'Chegada' => ArrivalConfirmations::class],
        ['Importação' => ManageImportFollowUps::class, 'Exportação' => ManageExportFollowUps::class],
        ['Por armador' => TransitTimeByCarrier::class, 'Por destino' => TransitTimeByPort::class],
    ];
}
