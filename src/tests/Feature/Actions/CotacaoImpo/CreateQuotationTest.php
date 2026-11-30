<?php

namespace Tests\Feature\Actions\CotacaoImpo;

use App\Actions\CotacaoImpo\CreateQuotation;
use App\Models\CotacaoImpo;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ImportQuotationFixture;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class CreateQuotationTest extends TestCase
{
    use ImportQuotationFixture, LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedQuotationRegisters();
    }

    public function test_saves_the_quotation_with_its_equipment_and_the_matrix_values_like_the_legacy(): void
    {
        $dry = DB::table('tipo_container')->insertGetId(['nome' => "20' DRY", 'tipo_embarque' => 'm']);
        $this->carrierMatrix($this->expense());

        $quotation = $this->create(['equipamentos' => [$this->equipment, $dry], 'coloader_id' => '', 'agente_id' => null, 'validade' => null, 'free_time' => null, 'qtd_bl' => null, 'peso' => null]);

        $saved = (array) DB::table('cotacao_impo')->where('cotacao_impo_id', $quotation->getKey())->first();
        $this->assertSame(
            [
                'coloader_id' => null, 'agente_id' => null, 'validade' => null, 'free_time' => 0, 'qtd_bl' => 1, 'peso' => 0.0, 'volume' => 0.0,
                'fatura' => '', 'observacao' => '', 'ctt_agente' => '', 'mostra_armador' => '0', 'mostra_somatorio' => 'n',
                'mostra_somatorio_iof' => 's', 'exibir_cliente' => 0, 'qtd_container' => null, 'created_by' => 7,
            ],
            collect(['coloader_id', 'agente_id', 'validade', 'free_time', 'qtd_bl', 'peso', 'volume', 'fatura', 'observacao', 'ctt_agente', 'mostra_armador', 'mostra_somatorio', 'mostra_somatorio_iof', 'exibir_cliente', 'qtd_container', 'created_by'])
                ->mapWithKeys(fn (string $column) => [$column => $saved[$column]])
                ->all(),
        );
        $this->assertSame(
            [[$dry, 1], [$this->equipment, 1]],
            DB::table('cotacao_impo_container')->orderBy('cotacao_impo_container_id')->get()->map(fn ($row) => [$row->tipo_container_id, $row->quantidade])->all(),
        );
        $this->assertSame([['tipo_container_id' => $dry], ['tipo_container_id' => $this->equipment]], $this->items($quotation, 'tipo_container_id'));
    }

    public function test_the_reference_has_the_authors_initials_the_next_sequence_and_the_year(): void
    {
        DB::table('cotacao_booking')->insert(['sequencia' => 62055]);

        $this->assertSame('ÉS62056-26', $this->create()->referencia);
        $this->assertSame('ÉS62057-26', $this->create()->referencia);
    }

    public function test_saves_the_chosen_iof_total_option(): void
    {
        $this->assertSame('n', $this->create(['mostra_somatorio_iof' => 'n'])->mostra_somatorio_iof);
    }

    #[DataProvider('missing')]
    public function test_refuses_a_missing_required_field(string $field, string $message): void
    {
        $this->assertRefused([$field => ''], $message);
    }

    public static function missing(): array
    {
        return [
            ['pessoa_id', 'É necessário selecionar um Cliente!'],
            ['armador_id', 'É necessário selecionar um Armador!'],
            ['transbordo', 'É necessário informar o Transbordo! Se não houver, informe "DIRETO"'],
            ['validade_max', 'É necessário informar a Data de Validade Máxima!'],
        ];
    }

    public function test_refuses_a_blacklisted_client(): void
    {
        DB::table('pessoa')->where('pessoa_id', $this->client)->update(['ctr_blacklist' => 1]);

        $this->assertRefused([], 'O cliente selecionado está na blacklist do sistema!');
    }

    public function test_refuses_a_carrier_outside_the_clients_list(): void
    {
        DB::table('pessoa_armador')->insert(['pessoa_id' => $this->client, 'armador_id' => $this->carrier + 50]);

        $this->assertRefused([], 'O armador selecionado não está permitido para o cliente.');
    }

    public function test_a_client_that_requires_the_agent_contact_cannot_be_quoted_without_it(): void
    {
        DB::table('pessoa')->where('pessoa_id', $this->client)->update(['ctt_agente' => 1]);

        $this->assertRefused(['ctt_agente' => '   '], 'É necessário informar o contato do Agente!');
        $this->assertSame('Li, li@agente.cn', $this->create(['ctt_agente' => 'Li, li@agente.cn'])->ctt_agente);
    }

    public function test_refuses_a_quotation_without_maritime_equipment(): void
    {
        $air = DB::table('tipo_container')->insertGetId(['nome' => 'AIR', 'tipo_embarque' => 'a']);

        $this->assertRefused(['equipamentos' => [$air]], 'Nenhum equipamento selecionado!');
    }

    /** @param  array<string, mixed>  $data */
    private function assertRefused(array $data, string $message): void
    {
        try {
            $this->create($data);
            $this->fail('A cotação foi gravada.');
        } catch (DomainException $e) {
            $this->assertSame($message, $e->getMessage());
        }

        $this->assertDatabaseCount('cotacao_impo', 0);
        $this->assertDatabaseCount('cotacao_booking', 0);
    }

    /** @param  array<string, mixed>  $data */
    private function create(array $data = []): CotacaoImpo
    {
        $user = User::find(7) ?? User::find(DB::table('usuario')->insertGetId(['usuario_id' => 7, 'nome' => 'Érica  da Silva', 'login' => 'erica', 'senha' => 'x', 'status' => 1, 'credentials' => 'import']));

        return app(CreateQuotation::class)($data + [
            'pessoa_id' => $this->client, 'vendedor_id' => 1, 'armador_id' => $this->carrier, 'porto_origem_id' => $this->origin,
            'porto_destino_id' => $this->destination, 'incoterm_id' => 1, 'transit_time' => 35, 'transbordo' => 'DIRETO', 'frequencia' => 'SEMANAL',
            'validade_max' => '2026-12-31', 'equipamentos' => [$this->equipment],
        ], $user);
    }
}
