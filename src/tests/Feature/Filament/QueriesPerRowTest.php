<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\Reserva\PriorityBookings;
use App\Filament\Resources\Couriers\Pages\ListCouriers;
use App\Filament\Resources\ExpenseCategories\Pages\ManageExpenseCategories;
use App\Models\Armador;
use App\Models\Assessoria;
use App\Models\Despachante;
use App\Models\FraseCategoria;
use App\Models\Porto;
use App\Models\Trading;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

/** Listagens não podem consultar o banco cada vez mais conforme ganham linhas. */
class QueriesPerRowTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana', 'senha' => 'x', 'status' => 1, 'credentials' => 'admin'])));
    }

    /** @return array<string, array{class-string, string, array<string, mixed>}> modelo, uma tabela que o referencia, a linha que referencia o registro 1 */
    public static function references(): array
    {
        return [
            'porto' => [Porto::class, 'embarque', ['porto_descarga' => 1]],
            'armador pela reserva' => [Armador::class, 'embarque', ['armador_id' => 1]],
            'armador pelo controle de invoice' => [Armador::class, 'controle_invoice_master', ['armador_id' => 1, 'embarque_id' => 9, 'mbl_number' => 'M1', 'created_by' => 1]],
            'assessoria' => [Assessoria::class, 'pessoa_assessoria', ['assessoria_id' => 1, 'pessoa_id' => 9]],
            'trading' => [Trading::class, 'embarque', ['trading_id' => 1]],
            'categoria de frase' => [FraseCategoria::class, 'usuario_frase_categoria', ['ref_categoria_frase' => 1, 'ref_usuario' => 9]],
            'despachante como o da DMF' => [Despachante::class, 'embarque', ['despachante_dmf_id' => 1]],
        ];
    }

    /**
     * @param  class-string  $model
     * @param  array<string, mixed>  $row
     */
    #[DataProvider('references')]
    public function test_the_in_use_check_takes_a_single_query(string $model, string $table, array $row): void
    {
        $record = (new $model)->forceFill([(new $model)->getKeyName() => 1]);

        DB::enableQueryLog();
        $this->assertFalse($record->isReferenced());
        $this->assertCount(1, DB::getQueryLog());
        DB::disableQueryLog();

        DB::table($table)->insert($row);
        $this->assertTrue($record->isReferenced());
    }

    public function test_priority_bookings_read_the_containers_of_all_rows_at_once(): void
    {
        $this->assertSameQueriesForMoreRows(PriorityBookings::class, function (int $i): void {
            $booking = DB::table('embarque')->insertGetId(['booking' => "B{$i}", 'flag_prioritario' => 1, 'impor_expor' => 'i', 'finalizado' => 'n', 'tipo_embarque' => 'm']);
            $bl = DB::table('bl')->insertGetId(['embarque_id' => $booking, 'status' => 0]);
            DB::table('container')->insert([['bl_id' => $bl, 'numero' => "MSKU{$i}"], ['bl_id' => $bl, 'numero' => null]]);
        })->assertSee('MSKU1');
    }

    public function test_couriers_read_the_courier_types_once(): void
    {
        $type = DB::table('tipo_courier')->insertGetId(['nome' => 'DHL']);

        $this->assertSameQueriesForMoreRows(ListCouriers::class, fn (int $i) => DB::table('controle_courier')->insert([
            'numero' => "N{$i}", 'data_recebimento' => '2026-11-01', 'tipo_courier_id' => $type, 'conta_utilizada' => 'd',
        ]))->assertSee('DHL');
    }

    public function test_expense_categories_read_the_chart_of_accounts_once_and_check_each_row_with_one_query(): void
    {
        DB::table('plano_conta_despesa')->insert(['id' => 1, 'codigo' => '1', 'nome' => 'Fretes', 'classificacao' => '1']);
        $counts = [];

        foreach ([2, 6] as $rows) {
            while (DB::table('categoria_despesa')->count() < $rows) {
                DB::table('categoria_despesa')->insert(['nome' => 'C'.uniqid()]);
            }

            DB::flushQueryLog();
            DB::enableQueryLog();
            Livewire::test(ManageExpenseCategories::class)->assertSee('Fretes');
            $counts[] = count(DB::getQueryLog());
            DB::disableQueryLog();
        }

        // 4 linhas a mais, 4 consultas a mais: só a do botão "Excluir"
        $this->assertSame(4, $counts[1] - $counts[0]);
    }

    /** @param  class-string  $page */
    private function assertSameQueriesForMoreRows(string $page, Closure $row): mixed
    {
        $counts = [];
        $inserted = 0;

        foreach ([2, 6] as $rows) {
            while ($inserted < $rows) {
                $row(++$inserted);
            }

            DB::flushQueryLog();
            DB::enableQueryLog();
            $component = Livewire::test($page)->assertOk();
            $counts[] = count(DB::getQueryLog());
            DB::disableQueryLog();
        }

        $this->assertSame($counts[0], $counts[1]);

        return $component;
    }
}
