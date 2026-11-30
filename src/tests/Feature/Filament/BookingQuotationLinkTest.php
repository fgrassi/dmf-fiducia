<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Embarques\Pages\ViewEmbarque;
use App\Models\Embarque;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class BookingQuotationLinkTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana', 'senha' => 'x', 'status' => 1, 'credentials' => 'booking'])));
        DB::table('porto')->insert([
            ['porto_id' => 1, 'nome' => 'SHANGHAI', 'uncode' => 'CNSHA', 'tipo' => 'p'],
            ['porto_id' => 2, 'nome' => 'SANTOS', 'uncode' => 'BRSSZ', 'tipo' => 'p'],
            ['porto_id' => 3, 'nome' => 'ITAJAI', 'uncode' => 'BRITJ', 'tipo' => 'p'],
        ]);
    }

    public function test_asks_the_justification_when_the_port_differs_and_links_the_quotation(): void
    {
        $booking = $this->booking('i');
        $quotation = $this->quotation('cotacao_impo', ['referencia' => 'REF-9', 'porto_destino_id' => 3]);

        Livewire::test(ViewEmbarque::class, ['record' => $booking->getKey()])
            ->assertActionHidden('desvincularCotacao')
            ->mountAction('vincularCotacao')
            ->setActionData(['cotacao_id' => $quotation])
            ->callMountedAction()
            ->assertHasActionErrors(['justificativa' => 'required'])
            ->setActionData(['justificativa' => 'Mudou'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertEquals([$quotation, 3], [$booking->fresh()->cotacao_impo_id, $booking->fresh()->porto_destino_id]);
    }

    public function test_the_export_links_and_unlinks_its_quotation(): void
    {
        $booking = $this->booking('e');
        $quotation = $this->quotation('cotacao_expo', ['created_at' => '2026-11-01', 'validade' => '2026-12-01']);

        Livewire::test(ViewEmbarque::class, ['record' => $booking->getKey()])
            ->callAction('vincularCotacao', ['cotacao_id' => $quotation])
            ->assertHasNoActionErrors();

        Livewire::test(ViewEmbarque::class, ['record' => $booking->getKey()])
            ->callAction('desvincularCotacao')
            ->assertHasNoActionErrors();

        $this->assertNull($booking->fresh()->cotacao_expo_id);
        $this->assertSame(2, DB::table('rastreamento')->where('ref_embarque', $booking->getKey())->count());
    }

    private function booking(string $operation): Embarque
    {
        return Embarque::find(DB::table('embarque')->insertGetId(['booking' => 'BKG', 'impor_expor' => $operation, 'tipo_embarque' => 'm', 'cliente_id' => 1, 'porto_origem_id' => 1, 'porto_destino_id' => 2]));
    }

    /** As colunas obrigatórias que o teste não usa recebem zero. */
    private function quotation(string $table, array $columns): int
    {
        $required = collect(DB::select("pragma table_info({$table})"))
            ->filter(fn (object $column) => $column->notnull && $column->dflt_value === null && ! $column->pk)
            ->mapWithKeys(fn (object $column) => [$column->name => 0]);

        return DB::table($table)->insertGetId([...$required->all(), 'porto_origem_id' => 1, 'porto_destino_id' => 2, ...$columns]);
    }
}
