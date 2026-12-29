<?php

namespace Tests\Feature\Filament;

use App\Filament\Livewire\ExportPerformanceChart;
use App\Filament\Livewire\ReportSectionTable;
use App\Filament\Pages\Reserva\ExportQuotationPerformance;
use App\Filament\Resources\CotacoesExpo\Pages\ListCotacoesExpo;
use App\Models\CotacaoExpo;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class ExportQuotationPerformanceTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-18 12:00:00');
    }

    public function test_shows_the_closers_of_the_current_month_by_default(): void
    {
        $this->actingAs($this->user('manager'));
        $closer = $this->user('export,fechamento', 'Bia');
        DB::table('pessoa_usuario')->insert(['usuario_id' => $closer->getKey(), 'pessoa_id' => 2]);
        DB::table('cotacao_expo')->insert([
            'pessoa_id' => 1, 'porto_origem_id' => 1, 'porto_destino_id' => 2, 'transit_time' => 30, 'armador_id' => 1, 'validade' => '2026-12-31',
            'created_by' => $closer->getKey(), 'created_at' => '2026-11-02 10:00:00', 'status' => CotacaoExpo::CREATED,
        ]);

        Livewire::test(ExportQuotationPerformance::class)
            ->assertFormSet(['de' => '2026-11-01', 'ate' => '2026-11-18'])
            ->assertSee('Nenhum embarque confirmado encontrado para o período selecionado.')
            ->assertDontSee('Nenhuma cotação encontrada para o período selecionado.')
            ->assertSeeLivewire(ExportPerformanceChart::class)
            ->fillForm(['de' => '2026-10-01', 'ate' => '2026-10-31'])
            ->assertSee('Nenhuma cotação encontrada para o período selecionado.');

        Livewire::test(ReportSectionTable::class, ['page' => ExportQuotationPerformance::class, 'section' => 'quotations', 'filters' => ['de' => '2026-11-01', 'ate' => '2026-11-18', 'responsavel' => null]])
            ->assertSee(['Bia', 'Total', '100%']);
    }

    public function test_only_manager_director_or_admin_open_it_from_the_list(): void
    {
        $this->actingAs($this->user('export'));
        Livewire::test(ListCotacoesExpo::class)->assertActionHidden('performance');
        $this->get(ExportQuotationPerformance::getUrl())->assertForbidden();

        $this->actingAs($this->user('export,director'));
        Livewire::test(ListCotacoesExpo::class)->assertActionVisible('performance');
        $this->get(ExportQuotationPerformance::getUrl())->assertOk();
    }

    private function user(string $credentials, string $name = 'Ana'): User
    {
        return User::find(DB::table('usuario')->insertGetId(['nome' => $name, 'login' => uniqid(), 'senha' => 'x', 'status' => 1, 'credentials' => $credentials]));
    }
}
