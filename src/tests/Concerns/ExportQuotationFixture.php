<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;

/** Cadastros mínimos para a cotação de exportação: rota, partes, equipamento e o armador no porto de origem. Hoje é 18/11/2026. */
trait ExportQuotationFixture
{
    private const BRL = 1;

    private const USD = 2;

    private int $client;

    private int $seller;

    private int $carrier;

    private int $origin;

    private int $destination;

    private int $product;

    private int $equipment;

    private int $carrierPort;

    private function seedQuotationRegisters(): void
    {
        $this->travelTo('2026-11-18 12:00:00');

        $this->client = DB::table('pessoa')->insertGetId(['nome' => 'Exportadora']);
        $this->seller = DB::table('vendedor')->insertGetId(['nome' => 'Bia']);
        $this->carrier = DB::table('armador')->insertGetId(['nome' => 'MSC']);
        $this->origin = DB::table('porto')->insertGetId(['nome' => 'Santos', 'uncode' => 'BRSSZ', 'tipo' => 'p', 'ref_pais' => 3]);
        $this->destination = DB::table('porto')->insertGetId(['nome' => 'Shanghai', 'uncode' => 'CNSHA', 'tipo' => 'p', 'ref_pais' => 10]);
        $this->product = DB::table('produtos')->insertGetId(['nome' => 'Café']);
        $this->equipment = DB::table('tipo_container')->insertGetId(['nome' => "40' HC", 'tipo_embarque' => 'm']);
        $this->carrierPort = DB::table('cmn_armador_porto')->insertGetId(['ref_armador' => $this->carrier, 'ref_porto' => $this->origin]);
    }

    private function expense(string $name = 'THC'): int
    {
        return DB::table('fin_expenses')->insertGetId(['name' => $name, 'ref_currency' => self::BRL, 'ref_unity' => 2, 'operation_type' => 'e']);
    }

    /** @param  array<string, mixed>  $attributes */
    private function originMatrix(int $expense, array $attributes = []): int
    {
        return DB::table('fin_expenses_matrix')->insertGetId($attributes + [
            'ref_armador_porto' => $this->carrierPort, 'ref_expense' => $expense, 'type' => 'e', 'expense_value' => 100, 'imo_value' => 0,
            'ref_currency' => self::USD, 'billing' => 'p', 'due_from' => '2026-01-01', 'created_by' => 1,
        ]);
    }
}
