<?php

namespace Tests\Feature\Actions\PaymentOrders;

use App\Actions\PaymentOrders\GeneratePaymentInstruction;
use App\Actions\PaymentOrders\PaymentInstructionPdf;
use App\Actions\PaymentOrders\SetOrderBank;
use App\Models\FinPaymentOrder;
use App\Models\InstrucaoPagamento;
use DomainException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class PaymentInstructionTest extends TestCase
{
    use LegacySchema;

    public function test_rejects_a_bank_of_another_carrier_or_a_deactivated_one(): void
    {
        $order = $this->order();
        $foreign = DB::table('fin_armador_banks')->insertGetId(['ref_armador' => 99, 'ref_bank' => 1, 'created_by' => 1]);
        $deactivated = DB::table('fin_armador_banks')->insertGetId(['id' => 126, 'ref_armador' => 7, 'ref_bank' => 1, 'created_by' => 1]);

        foreach ([$foreign, $deactivated] as $bank) {
            try {
                app(SetOrderBank::class)($order, $bank);
                $this->fail('A conta deveria ser recusada.');
            } catch (DomainException $e) {
                $this->assertSame('A conta não pertence ao armador da ordem ou está desativada.', $e->getMessage());
            }
        }
    }

    public function test_keeps_long_bank_notes_on_a_single_page(): void
    {
        [$order, $instruction] = $this->instruction();
        DB::table('fin_armador_banks')->insert([
            'id' => 5, 'ref_armador' => 7, 'ref_bank' => 1, 'created_by' => 1,
            'obs' => "CNPJ: 29.978.327/0001-14\r\nZIM do Brasil Ltda.\r\ncomprovantes para: collectionbr@zim.com",
        ]);
        $order->forceFill(['fin_armador_bank_id' => 5])->save();

        $this->assertSame(1, app(PaymentInstructionPdf::class)->render($instruction->fresh())->getNumPages());
    }

    /** @return array{0: FinPaymentOrder, 1: InstrucaoPagamento} */
    private function instruction(): array
    {
        DB::table('armador')->insert(['armador_id' => 7, 'nome' => 'MAERSK', 'cnpj' => '111']);
        DB::table('pessoa')->insert(['pessoa_id' => 1, 'nome' => 'EXPORTADORA', 'cnpj' => '123']);
        DB::table('navio')->insert(['navio_id' => 3, 'nome' => 'NAVIO D']);
        DB::table('embarque')->insert([
            'embarque_id' => 10, 'booking' => 'BKG10', 'impor_expor' => 'i', 'cliente_id' => 1, 'master_bl' => 'MBL-1', 'house_bl' => 'HBL-1', 'free_time' => 10,
            'navio_id_destino' => 3, 'saida_prevista' => '2026-11-01', 'chegada_prevista' => '2026-11-30',
        ]);
        $order = $this->order(['valor_iof' => 10, 'mbl' => 'MBL-1']);
        [$thc] = $this->expenses();
        $this->item($order, $thc, 550);

        return [$order, app(GeneratePaymentInstruction::class)($order)];
    }

    /** @param  array<string, mixed>  $attributes */
    private function order(array $attributes = []): FinPaymentOrder
    {
        return FinPaymentOrder::find(DB::table('fin_payment_orders')->insertGetId([
            ...['ref_armador' => 7, 'created_at' => '2026-10-01', 'status' => 0, 'ref_type' => 1, 'ref_embarque' => 10],
            ...$attributes,
        ]));
    }

    /** @return array{0: int, 1: int} ids de fin_expenses_values (THC e frete) */
    private function expenses(): array
    {
        DB::table('cmn_currencies')->insertOrIgnore(['id' => 2, 'name' => 'Dólar', 'symbol' => 'USD']);
        DB::table('fin_expenses_unities')->insertOrIgnore(['id' => 1, 'name' => 'BL', 'acronym' => 'BL']);
        DB::table('fin_expenses')->insertOrIgnore([['id' => 10, 'name' => 'THC', 'ref_unity' => 1], ['id' => 11, 'name' => 'Frete', 'ref_unity' => 1]]);

        return [
            DB::table('fin_expenses_values')->insertGetId(['ref_embarque' => 10, 'ref_expense' => 10, 'ref_currency_br' => 2]),
            DB::table('fin_expenses_values')->insertGetId(['ref_embarque' => 10, 'ref_expense' => 11, 'ref_currency_br' => 2]),
        ];
    }

    private function item(FinPaymentOrder $order, int $expense, float $value): int
    {
        return DB::table('fin_payment_order_items')->insertGetId([
            'ref_payment_order' => $order->getKey(), 'ref_expense' => $expense, 'unitary_value' => 100, 'ref_currency' => 2,
            'current_rate_value' => 5.5, 'item_value' => $value, 'created_at' => '2026-10-01', 'ref_bl' => 1,
        ]);
    }
}
