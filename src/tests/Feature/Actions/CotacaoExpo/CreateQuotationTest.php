<?php

namespace Tests\Feature\Actions\CotacaoExpo;

use App\Actions\CotacaoExpo\CreateQuotation;
use App\Actions\CotacaoExpo\QuotationAttributes;
use App\Models\CotacaoExpo;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ExportQuotationFixture;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class CreateQuotationTest extends TestCase
{
    use ExportQuotationFixture, LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedQuotationRegisters();
    }

    public function test_saves_the_quotation_with_its_equipment_and_the_origin_matrix_like_the_legacy(): void
    {
        $dry = DB::table('tipo_container')->insertGetId(['nome' => "20' DRY", 'tipo_embarque' => 'm']);
        $this->originMatrix($this->expense(), ['compra_minimo' => 30, 'venda_minimo' => 45]);

        $quotation = $this->create(['equipamentos' => [$this->equipment, $dry], 'effective_date' => '', 'free_time_destino' => '', 'destino_final_id' => '', 'peso' => null, 'observacao' => null]);

        $saved = (array) DB::table('cotacao_expo')->where('cotacao_expo_id', $quotation->getKey())->first();
        $this->assertSame(
            ['effective_date' => null, 'free_time_destino' => null, 'destino_final_id' => null, 'peso' => 0.0, 'volume' => 0.0, 'observacao' => '', 'place_of_receipt' => '', 'mostra_armador' => '0', 'status' => 0, 'created_by' => 7, 'created_at' => '2026-11-18 12:00:00'],
            collect(['effective_date', 'free_time_destino', 'destino_final_id', 'peso', 'volume', 'observacao', 'place_of_receipt', 'mostra_armador', 'status', 'created_by', 'created_at'])
                ->mapWithKeys(fn (string $column) => [$column => $saved[$column]])
                ->all(),
        );
        $this->assertSame(
            [[$dry, 1], [$this->equipment, 1]],
            DB::table('cotacao_expo_container')->orderBy('cotacao_expo_container_id')->get()->map(fn ($row) => [$row->tipo_container_id, $row->quantidade])->all(),
        );
        // a matriz sem equipamento é um item só para os dois
        $this->assertSame(
            [['valor_compra' => 100.0, 'moeda_compra_id' => self::USD, 'moeda_venda_id' => self::USD, 'valor_venda' => null, 'compra_minimo' => 30.0, 'venda_minimo' => 45.0, 'tipo_container_id' => null, 'tipo_cobranca' => 'p', 'local' => '1']],
            $this->items($quotation, ['valor_compra', 'moeda_compra_id', 'moeda_venda_id', 'valor_venda', 'compra_minimo', 'venda_minimo', 'tipo_container_id', 'tipo_cobranca', 'local']),
        );
    }

    public function test_only_the_current_origin_expenses_of_the_carrier_at_the_origin_port_come_in(): void
    {
        $this->originMatrix($this->expense('A'), ['billing' => 'c']);
        $this->originMatrix($this->expense('B'), ['billing' => 'a', 'due_to' => '2026-11-19']);
        $this->originMatrix($this->expense('C'), ['billing' => 'p', 'due_to' => '2026-11-18']);
        $this->originMatrix($this->expense('D'), ['billing' => 'p', 'type' => 'i']);
        $this->originMatrix($this->expense('E'), ['billing' => 'p', 'ref_equipamento' => $this->equipment + 99]);
        $this->originMatrix($this->expense('F'), ['billing' => 'p', 'ref_armador_porto' => DB::table('cmn_armador_porto')->insertGetId(['ref_armador' => $this->carrier, 'ref_porto' => $this->destination])]);

        $quotation = $this->create();

        $this->assertSame([['tipo_cobranca' => 'c'], ['tipo_cobranca' => 'a']], $this->items($quotation, ['tipo_cobranca']));
    }

    public function test_the_same_expense_value_and_currency_in_two_matrix_lines_is_one_item_and_the_last_line_wins(): void
    {
        $expense = $this->expense();
        $this->originMatrix($expense, ['billing' => 'c']);
        $this->originMatrix($expense, ['billing' => 'a']);

        $quotation = $this->create();

        $this->assertSame([['tipo_cobranca' => 'a']], $this->items($quotation, ['tipo_cobranca']));
    }

    public function test_a_matrix_of_the_equipment_brings_its_own_item_and_a_repeated_value_is_not_duplicated(): void
    {
        $expense = $this->expense();
        $this->originMatrix($expense, ['ref_equipamento' => $this->equipment]);
        $this->originMatrix($expense, ['ref_equipamento' => $this->equipment]);
        $this->originMatrix($expense, ['expense_value' => 250, 'ref_equipamento' => null]);

        $quotation = $this->create();

        $this->assertSame(
            [['valor_compra' => 100.0, 'tipo_container_id' => $this->equipment], ['valor_compra' => 250.0, 'tipo_container_id' => null]],
            $this->items($quotation, ['valor_compra', 'tipo_container_id']),
        );
    }

    public function test_the_equipment_of_a_different_kind_than_the_maritime_is_ignored(): void
    {
        $air = DB::table('tipo_container')->insertGetId(['nome' => 'ULD', 'tipo_embarque' => 'a']);

        $quotation = $this->create(['equipamentos' => [$this->equipment, $air]]);

        $this->assertSame([$this->equipment], DB::table('cotacao_expo_container')->where('cotacao_expo_id', $quotation->getKey())->pluck('tipo_container_id')->all());
    }

    #[DataProvider('requiredFields')]
    public function test_refuses_a_missing_required_field(string $field, string $message): void
    {
        $this->assertRefused([$field => ''], $message);
    }

    /** @return array<string, array{string, string}> */
    public static function requiredFields(): array
    {
        return [
            'cliente' => ['pessoa_id', 'É necessário selecionar um Cliente!'],
            'vendedor' => ['vendedor_id', 'É necessário selecionar um Vendedor!'],
            'armador' => ['armador_id', 'É necessário selecionar um Armador!'],
            'origem' => ['porto_origem_id', 'É necessário selecionar o Porto de Origem!'],
            'destino' => ['porto_destino_id', 'É necessário selecionar o Porto de Destino!'],
            'transit time' => ['transit_time', 'É necessário selecionar o Transit Time!'],
            'transbordo' => ['transbordo', 'É necessário selecionar o Transbordo! Se não houver, informe "DIRETO"'],
            'frequência' => ['frequencia', 'É necessário informar a Frequência dos Navios!'],
            'validade' => ['validade', 'É necessário informar uma Data de Validade!'],
            'produto' => ['produto_id', 'É necessário informar um Produto!'],
        ];
    }

    public function test_refuses_a_blacklisted_client(): void
    {
        DB::table('pessoa')->where('pessoa_id', $this->client)->update(['ctr_blacklist' => 1]);

        $this->assertRefused([], 'O cliente selecionado está na blacklist do sistema!');
    }

    public function test_refuses_no_equipment_and_lcl_mixed_with_another(): void
    {
        $this->assertRefused(['equipamentos' => []], 'É OBRIGATÓRIO selecionar pelo menos um tipo de equipamento!');
        $this->assertRefused(['equipamentos' => [QuotationAttributes::LCL_EQUIPMENT, $this->equipment]], 'Não é possível adicionar equipamentos LCL e FCL na mesma cotação');
        $this->assertDatabaseCount('cotacao_expo', 0);
    }

    public function test_the_msc_note_follows_the_carrier_on_the_remarks(): void
    {
        $remarks = QuotationAttributes::DEFAULT_REMARKS;
        $withNote = QuotationAttributes::remarksFor($remarks, QuotationAttributes::MSC_CARRIER);

        $this->assertSame($remarks.QuotationAttributes::MSC_NOTE, $withNote);
        $this->assertSame($withNote, QuotationAttributes::remarksFor($withNote, QuotationAttributes::MSC_CARRIER));
        $this->assertSame($remarks, QuotationAttributes::remarksFor($withNote, 5));
        $this->assertSame($remarks, QuotationAttributes::remarksFor($remarks, 5));
    }

    /** @param  array<string, mixed>  $overrides */
    private function assertRefused(array $overrides, string $message): void
    {
        try {
            $this->create($overrides);
            $this->fail('A cotação deveria ser recusada.');
        } catch (DomainException $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }

    /** @param  array<string, mixed>  $overrides */
    private function create(array $overrides = []): CotacaoExpo
    {
        $user = new User;
        $user->forceFill(['usuario_id' => 7, 'nome' => 'Ana Souza']);

        return app(CreateQuotation::class)($overrides + [
            'pessoa_id' => $this->client,
            'vendedor_id' => $this->seller,
            'armador_id' => $this->carrier,
            'porto_origem_id' => $this->origin,
            'porto_destino_id' => $this->destination,
            'produto_id' => $this->product,
            'transit_time' => 30,
            'transbordo' => 'DIRETO',
            'frequencia' => 'Semanal',
            'validade' => '2026-12-31',
            'equipamentos' => [$this->equipment],
        ], $user);
    }

    /**
     * @param  list<string>  $columns
     * @return list<array<string, mixed>>
     */
    private function items(CotacaoExpo $quotation, array $columns): array
    {
        return DB::table('cotacao_expo_item')
            ->where('cotacao_expo_id', $quotation->getKey())
            ->orderBy('cotacao_expo_item_id')
            ->get($columns)
            ->map(fn (object $row) => (array) $row)
            ->all();
    }
}
