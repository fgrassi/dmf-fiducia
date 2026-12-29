<?php

namespace App\Filament\Support;

use App\Filament\Pages\Financeiro\Consultas\DailyRates;
use App\Filament\Pages\Relatorios\ArrivalConfirmations;
use App\Filament\Pages\Relatorios\DepartureConfirmations;
use App\Filament\Pages\Relatorios\TransitTimeByCarrier;
use App\Filament\Pages\Relatorios\TransitTimeByPort;
use App\Filament\Pages\Reserva\ExportTrackingControl;
use App\Filament\Pages\Reserva\FavoriteBookings;
use App\Filament\Pages\Reserva\ImportTrackingControl;
use App\Filament\Pages\Reserva\PriorityBookings;
use App\Filament\Resources\AccountingCovers\Pages\ListAccountingCovers;
use App\Filament\Resources\CarrierPaymentRates\Pages\ManageCarrierPaymentRates;
use App\Filament\Resources\CarrierRates\Pages\ManageCarrierRates;
use App\Filament\Resources\CurrencyRates\Pages\ManageCurrencyRates;
use App\Filament\Resources\Demurrages\Pages\ListDemurrages;
use App\Filament\Resources\Detentions\Pages\ListDetentions;
use App\Filament\Resources\Embarques\Pages\ListEmbarques;
use App\Filament\Resources\Embarques\Pages\ListSeguros;
use App\Filament\Resources\ExportFollowUps\Pages\ManageExportFollowUps;
use App\Filament\Resources\ImportFollowUps\Pages\ManageImportFollowUps;
use App\Filament\Resources\ManualAccountingCovers\Pages\ListManualAccountingCovers;
use App\Filament\Resources\OtherPaymentOrders\Pages\ListOtherPaymentOrders;
use App\Filament\Resources\PaymentOrders\Pages\ListPaymentOrders;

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
        ['Cotações' => ManageCurrencyRates::class, 'Taxa Armador' => ManageCarrierRates::class, 'Taxa Pgto Armador' => ManageCarrierPaymentRates::class, 'Consulta diária' => DailyRates::class],
        ['Armadores' => ListPaymentOrders::class, 'Outros' => ListOtherPaymentOrders::class],
        ['Bookings' => ListEmbarques::class, 'Seguros' => ListSeguros::class, 'Prioritários' => PriorityBookings::class, 'Favoritos' => FavoriteBookings::class],
    ];
}
