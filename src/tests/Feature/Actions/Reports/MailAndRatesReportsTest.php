<?php

namespace Tests\Feature\Actions\Reports;

use App\Actions\Reports\LocalChargesReport;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class MailAndRatesReportsTest extends TestCase
{
    use LegacySchema;

    public function test_local_charges_group_by_carrier_and_port_and_skip_expiring_rows(): void
    {
        DB::table('armador')->insert([['armador_id' => 1, 'nome' => 'MAERSK'], ['armador_id' => 2, 'nome' => 'MSC']]);
        DB::table('porto')->insert([['porto_id' => 1, 'nome' => 'Santos'], ['porto_id' => 2, 'nome' => 'Itajaí']]);
        DB::table('cmn_currencies')->insert(['id' => 2, 'name' => 'Dólar', 'symbol' => 'US$']);
        DB::table('fin_expenses_unities')->insert(['id' => 1, 'name' => 'Container', 'acronym' => 'CTR']);
        DB::table('fin_expenses')->insert([['id' => 1, 'name' => 'THC', 'ref_unity' => 1], ['id' => 2, 'name' => 'Lacre', 'ref_unity' => null]]);
        DB::table('tipo_container')->insert(['tipo_container_id' => 1, 'nome' => '40HC']);
        DB::table('cmn_armador_porto')->insert([['id' => 1, 'ref_armador' => 1, 'ref_porto' => 1], ['id' => 2, 'ref_armador' => 1, 'ref_porto' => 2], ['id' => 3, 'ref_armador' => 2, 'ref_porto' => 1]]);
        $matrix = fn (int $pair, int $expense, string $type, ?string $dueTo = null) => DB::table('fin_expenses_matrix')->insert(['ref_armador_porto' => $pair, 'ref_equipamento' => 1, 'ref_expense' => $expense, 'type' => $type, 'expense_value' => 100.5, 'imo_value' => 0, 'due_to' => $dueTo, 'created_by' => 1, 'ref_currency' => 2, 'billing' => 'p', 'due_from' => '2026-01-01']);
        $matrix(1, 1, 'i');
        $matrix(1, 2, 'i');
        $matrix(2, 1, 'e');
        $matrix(3, 1, 'i');
        $matrix(3, 2, 'i', '2026-12-31');

        $all = app(LocalChargesReport::class)(null, null, null);

        $this->assertSame(['MAERSK', 'MSC'], array_column($all, 'carrier'));
        $this->assertSame(['Itajaí', 'Santos'], array_column($all[0]['ports'], 'port'));
        $this->assertSame(['Lacre', 'THC / CTR'], array_column($all[0]['ports'][1]['charges'], 'expense'));
        $this->assertSame(['40HC', 100.5, 'US$'], [$all[0]['ports'][1]['charges'][0]['equipment'], $all[0]['ports'][1]['charges'][0]['value'], $all[0]['ports'][1]['charges'][0]['symbol']]);
        $this->assertCount(1, $all[1]['ports'][0]['charges'], 'a taxa com vencimento fica de fora');
        $this->assertSame(['Santos'], array_column(app(LocalChargesReport::class)('i', 1, 1)[0]['ports'], 'port'));
        $this->assertSame(['Itajaí'], array_column(app(LocalChargesReport::class)('e', null, null)[0]['ports'], 'port'));
    }
}
