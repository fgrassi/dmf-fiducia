<?php

namespace Tests\Concerns;

use App\Models\CotacaoImpo;
use App\Models\CotacaoImpoItem;
use Illuminate\Support\Facades\DB;

/** Cadastros mínimos para a cotação de importação: rota, partes, equipamento e as quatro matrizes. Hoje é 18/11/2026. */
trait ImportQuotationFixture
{
    private const BRL = 1;

    private const USD = 2;

    private int $client;

    private int $agent;

    private int $carrier;

    private int $origin;

    private int $destination;

    private int $equipment;

    private int $carrierPort;

    private int $brokerPort;

    private function seedQuotationRegisters(): void
    {
        $this->travelTo('2026-11-18 12:00:00');

        $this->client = DB::table('pessoa')->insertGetId(['nome' => 'Importadora']);
        $this->agent = DB::table('pessoa')->insertGetId(['nome' => 'Agente China']);
        $this->carrier = DB::table('armador')->insertGetId(['nome' => 'MSC']);
        $this->origin = DB::table('porto')->insertGetId(['nome' => 'Shanghai', 'uncode' => 'CNSHA', 'tipo' => 'p', 'ref_pais' => 10]);
        $this->destination = DB::table('porto')->insertGetId(['nome' => 'Santos', 'uncode' => 'BRSSZ', 'tipo' => 'p', 'ref_pais' => 3]);
        $this->equipment = DB::table('tipo_container')->insertGetId(['nome' => "40' HC", 'tipo_embarque' => 'm']);
        $this->carrierPort = DB::table('cmn_armador_porto')->insertGetId(['ref_armador' => $this->carrier, 'ref_porto' => $this->destination]);
        $this->brokerPort = DB::table('despachante_porto')->insertGetId(['id_despachante' => 1, 'id_porto' => $this->destination]);
    }

    private function expense(string $name = 'THC', string $operation = 'i'): int
    {
        return DB::table('fin_expenses')->insertGetId(['name' => $name, 'ref_currency' => self::BRL, 'ref_unity' => 2, 'operation_type' => $operation]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function carrierMatrix(int $expense, array $attributes = []): int
    {
        return DB::table('fin_expenses_matrix')->insertGetId($attributes + [
            'ref_armador_porto' => $this->carrierPort, 'ref_expense' => $expense, 'type' => 'i', 'expense_value' => 100, 'imo_value' => 0,
            'ref_currency' => self::USD, 'billing' => 'c', 'due_from' => '2026-01-01', 'created_by' => 1,
        ]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function personMatrix(int $person, int $expense, array $attributes = []): void
    {
        DB::table('matriz_despesa_pessoa')->insert($attributes + [
            'pessoa_id' => $person, 'ref_expense' => $expense, 'expense_value' => 200, 'ref_currency' => self::USD, 'billing' => 'c',
            'impor_expor' => 'i', 'due_from' => '2026-01-01', 'created_at' => '2026-01-01', 'created_by' => 1,
        ]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function brokerMatrix(int $expense, array $attributes = []): void
    {
        DB::table('matriz_despesa_despachante')->insert($attributes + [
            'ref_despachante_porto' => $this->brokerPort, 'ref_expense' => $expense, 'type' => 'i', 'expense_value' => 300,
            'ref_currency' => self::BRL, 'billing' => 'c', 'due_from' => '2026-01-01', 'created_at' => '2026-01-01', 'created_by' => 1,
        ]);
    }

    private function quotation(): CotacaoImpo
    {
        return CotacaoImpo::find(DB::table('cotacao_impo')->insertGetId([
            'pessoa_id' => $this->client, 'agente_id' => $this->agent, 'armador_id' => $this->carrier, 'porto_origem_id' => $this->origin,
            'porto_destino_id' => $this->destination, 'transit_time' => 30, 'free_time' => 14, 'incoterm_id' => 1, 'validade_max' => '2026-12-31',
        ]));
    }

    /** @return list<array<string, mixed>> os itens por despesa e cobrança */
    private function items(CotacaoImpo $quotation, string ...$columns): array
    {
        return CotacaoImpoItem::query()
            ->where('cotacao_impo_id', $quotation->getKey())
            ->orderBy('despesa_id')
            ->orderBy('tipo_cobranca')
            ->get()
            ->map(fn (CotacaoImpoItem $item) => collect($columns)->mapWithKeys(fn (string $column) => [$column => $item->getAttributes()[$column] ?? null])->all())
            ->all();
    }
}
