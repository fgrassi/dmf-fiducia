<?php

namespace Tests\Feature\Actions\Cobranca\Generation;

use App\Actions\Cobranca\Generation\BookingChecks;
use App\Models\Embarque;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class BookingChecksTest extends TestCase
{
    use LegacySchema;

    public function test_rejects_booking_without_expenses_and_notifies_finance(): void
    {
        $b = $this->booking(['booking' => 'BKG9']);

        $this->assertFalse(app(BookingChecks::class)->expensesConsistent($b));
        $this->assertSame(['DMF Logistics: Booking sem despesas cadastradas: BKG9'], $this->sentSubjects()->all());
    }

    public function test_rejects_maritime_booking_without_bls(): void
    {
        $b = $this->booking(['booking' => 'BKG9', 'tipo_embarque' => 'm']);
        $this->expense($b, ['billing' => 'p']);

        $this->assertFalse(app(BookingChecks::class)->expensesConsistent($b));
        $this->assertSame(['DMF Logistics: Booking sem BLs cadastrados:BKG9'], $this->sentSubjects()->all());
    }

    public function test_rejects_maritime_import_missing_mandatory_expense_rule(): void
    {
        $b = $this->booking(['booking' => 'BKG9', 'tipo_embarque' => 'm', 'impor_expor' => 'i', 'revisao_despesas' => 's']);
        $this->expense($b, ['billing' => 'c']);
        DB::table('bl')->insert(['bl_id' => 5, 'embarque_id' => $b->embarque_id, 'bl' => 'HBL']);
        DB::table('container')->insert(['bl_id' => 5]);
        DB::table('regra_despesa_cobranca')->insert(['regra_despesa_cobranca_id' => 1, 'tipo_embarque' => 'm', 'impor_expor' => 'i', 'nome' => 'Frete', 'obrigatoria' => 1]);

        $this->assertFalse(app(BookingChecks::class)->expensesConsistent($b));
        $this->assertSame(['DMF Logistics: Despesas obrigatória não cadastrada: BKG9'], $this->sentSubjects()->all());
    }

    private function booking(array $attributes = []): Embarque
    {
        $id = DB::table('embarque')->insertGetId([...['booking' => 'BKG1', 'tipo_embarque' => 'a', 'impor_expor' => 'e'], ...$attributes]);

        return Embarque::find($id);
    }

    private function expense(Embarque $b, array $attributes): int
    {
        DB::table('fin_expenses')->insertOrIgnore(['id' => 500, 'name' => 'TAXA', 'ref_unity' => 5]);

        return DB::table('fin_expenses_values')->insertGetId([
            'ref_embarque' => $b->embarque_id,
            'ref_expense' => 500,
            'selling_rate' => 100,
            'ref_currency_sr' => 1,
            'billing' => 'p',
            ...$attributes,
        ]);
    }
}
