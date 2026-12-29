<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\Configuracoes\TakerCheck;
use App\Filament\Pages\Financeiro\Consultas\DailyRates;
use App\Filament\Pages\Relatorios\ArrivalConfirmations;
use App\Filament\Pages\Relatorios\DepartureConfirmations;
use App\Filament\Pages\Relatorios\TransitTimeByCarrier;
use App\Filament\Pages\Relatorios\TransitTimeByPort;
use App\Filament\Pages\Reserva\ExportTrackingControl;
use App\Filament\Pages\Reserva\FavoriteBookings;
use App\Filament\Pages\Reserva\ImportTrackingControl;
use App\Filament\Pages\Reserva\PriorityBookings;
use App\Filament\Resources\AccountingCovers\AccountingCoverResource;
use App\Filament\Resources\CarrierPaymentRates\CarrierPaymentRateResource;
use App\Filament\Resources\CarrierRates\CarrierRateResource;
use App\Filament\Resources\CurrencyRates\CurrencyRateResource;
use App\Filament\Resources\Demurrages\DemurrageResource;
use App\Filament\Resources\Detentions\DetentionResource;
use App\Filament\Resources\Embarques\EmbarqueResource;
use App\Filament\Resources\Embarques\Pages\ListSeguros;
use App\Filament\Resources\ExportFollowUps\ExportFollowUpResource;
use App\Filament\Resources\ImportFollowUps\ImportFollowUpResource;
use App\Filament\Resources\ManualAccountingCovers\ManualAccountingCoverResource;
use App\Filament\Resources\OtherPaymentOrders\OtherPaymentOrderResource;
use App\Filament\Resources\PaymentOrders\PaymentOrderResource;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class ScreenTabsTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana', 'senha' => 'x', 'status' => 1, 'credentials' => 'admin'])));
    }

    /** @return array<string, array{string, array<string, class-string>}> item do menu, [aba => tela] */
    public static function screens(): array
    {
        return [
            'capas' => ['Capas de Contabilidade', ['Capas normais' => AccountingCoverResource::class, 'Capas manuais' => ManualAccountingCoverResource::class]],
            'demurrage e detention' => ['Demurrage e Detention', ['Demurrage' => DemurrageResource::class, 'Detention' => DetentionResource::class]],
            'tracking' => ['Controle de Tracking', ['Importação' => ImportTrackingControl::class, 'Exportação' => ExportTrackingControl::class]],
            'confirmações' => ['Confirmações de Embarque e Chegada', ['Embarque' => DepartureConfirmations::class, 'Chegada' => ArrivalConfirmations::class]],
            'follow up' => ['Follow Up', ['Importação' => ImportFollowUpResource::class, 'Exportação' => ExportFollowUpResource::class]],
            'transit time' => ['Transit Time', ['Por armador' => TransitTimeByCarrier::class, 'Por destino' => TransitTimeByPort::class]],
            'câmbio' => ['Câmbio', ['Cotações' => CurrencyRateResource::class, 'Taxa Armador' => CarrierRateResource::class, 'Taxa Pgto Armador' => CarrierPaymentRateResource::class, 'Consulta diária' => DailyRates::class]],
            'ordens de pagamento' => ['Ordens de Pagamento', ['Armadores' => PaymentOrderResource::class, 'Outros' => OtherPaymentOrderResource::class]],
            'bookings' => ['Lista de Bookings', ['Bookings' => EmbarqueResource::class, 'Seguros' => ListSeguros::class, 'Prioritários' => PriorityBookings::class, 'Favoritos' => FavoriteBookings::class]],
        ];
    }

    /** @param  array<string, class-string>  $tabs */
    #[DataProvider('screens')]
    public function test_each_screen_shows_tabs_and_keeps_the_single_menu_item_active(string $menuItem, array $tabs): void
    {
        foreach ($tabs as $screen) {
            $response = $this->get($screen::getUrl())
                ->assertOk()
                ->assertSee(array_keys($tabs));

            foreach ($tabs as $other) {
                $response->assertSee('href="'.$other::getUrl().'"', false);
            }

            $active = $this->menuItems()
                ->filter(fn (NavigationItem $item) => $item->isActive() && ! $item->getChildItems())
                ->map(fn (NavigationItem $item) => $item->getLabel())
                ->values();

            $this->assertSame([$menuItem], $active->all(), $screen);
        }
    }

    public function test_auxiliary_tables_and_settings_are_together_in_the_menu(): void
    {
        $this->get(TakerCheck::getUrl())->assertOk();

        $auxiliary = $this->menuItems()->firstWhere(fn (NavigationItem $item) => $item->getLabel() === 'Tabelas auxiliares');

        $this->assertSame(
            ['Cargos', 'Due To', 'Moedas', 'Tipos de Cobrança', 'Tipos de Container', 'Unidades de Despesa'],
            collect($auxiliary->getChildItems())->map(fn (NavigationItem $item) => $item->getLabel())->values()->all(),
        );
        $this->assertNotContains('Config IT', collect(Filament::getNavigation())->map->getLabel()->all());
    }

    /** @return Collection<int, NavigationItem> todos os itens do menu, filhos inclusive */
    private function menuItems(): Collection
    {
        $flatten = function (iterable $items) use (&$flatten): Collection {
            return collect($items)->flatMap(fn (NavigationItem $item) => [$item, ...$flatten($item->getChildItems())]);
        };

        return collect(Filament::getNavigation())->flatMap(fn ($group) => $flatten($group->getItems()));
    }
}
