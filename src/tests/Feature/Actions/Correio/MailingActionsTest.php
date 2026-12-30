<?php

namespace Tests\Feature\Actions\Correio;

use App\Actions\Correio\CreateMailing;
use App\Actions\Correio\DeleteMailing;
use App\Actions\Correio\MailingExpense;
use App\Models\ControleCorreio;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class MailingActionsTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('fin_expenses')->insert(['id' => MailingExpense::EXPENSE_ID, 'name' => 'CORREIO', 'ref_currency' => 1]);
    }

    public function test_deleting_removes_links_and_only_its_own_expense_of_each_booking(): void
    {
        $other = $this->create(['valor' => 20, 'bookings' => [10]]);
        $mailing = $this->create(['valor' => 100, 'bookings' => [10, 11]]);

        app(DeleteMailing::class)($mailing);

        $this->assertNull(ControleCorreio::find($mailing->getKey()));
        $this->assertSame(0, DB::table('ctr_correio_embarque')->where('controle_correio_id', $mailing->getKey())->count());
        $this->assertSame([10], DB::table('fin_expenses_values')->pluck('ref_embarque')->all());
        $this->assertSame(1, $other->bookings()->count());
    }

    /** @param  array<string, mixed>  $attributes */
    private function create(array $attributes = []): ControleCorreio
    {
        return app(CreateMailing::class)($attributes + ['data_envio' => '2026-12-01', 'destinatario' => 'ACME', 'estados_id' => 4, 'num_sedex' => 'SS1', 'valor' => 10, 'formulario' => 'n']);
    }
}
