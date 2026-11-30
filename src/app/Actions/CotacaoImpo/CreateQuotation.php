<?php

namespace App\Actions\CotacaoImpo;

use App\Actions\Booking\Creation\BookingParties;
use App\Models\CotacaoImpo;
use App\Models\CotacaoImpoContainer;
use App\Models\Pessoa;
use App\Models\TipoContainer;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * cotacaoImpo/save (legado): grava a cotação com a referência, os equipamentos (um de cada) e os valores das matrizes. As
 * validações que só existiam no navegador rodam aqui. Em branco, o legado grava texto vazio e zero, e só deixa nulos o coloader,
 * o agente e a validade inicial.
 *
 * Diferenças do legado, por correção: armador fora da lista do cliente é recusado (o legado gravava a cotação sem armador) e o
 * "Mostrar somatório IOF" escolhido é gravado (o formulário do legado não enviava o campo, e toda cotação nascia com SIM).
 */
class CreateQuotation
{
    private const REQUIRED = [
        'pessoa_id' => 'É necessário selecionar um Cliente!',
        'vendedor_id' => 'É necessário selecionar um Vendedor!',
        'armador_id' => 'É necessário selecionar um Armador!',
        'porto_origem_id' => 'É necessário selecionar um Porto de Origem!',
        'porto_destino_id' => 'É necessário selecionar um Porto de Destino!',
        'transit_time' => 'É necessário informar o Transit Time!',
        'transbordo' => 'É necessário informar o Transbordo! Se não houver, informe "DIRETO"',
        'frequencia' => 'É necessário informar a Frequência dos Navios!',
        'validade_max' => 'É necessário informar a Data de Validade Máxima!',
        'incoterm_id' => 'É necessário selecionar um Incoterm!',
    ];

    public function __construct(private ImportMatrixValues $import, private BookingParties $parties) {}

    /**
     * @param  array<string, mixed>  $data  colunas de cotacao_impo e `equipamentos` (ids de tipo_container)
     *
     * @throws DomainException
     */
    public function __invoke(array $data, User $user): CotacaoImpo
    {
        $this->validate($data);

        // A ordem em que o legado importa: a das opções da lista, por nome.
        $equipments = TipoContainer::query()
            ->whereKey($data['equipamentos'] ?? [])
            ->where('tipo_embarque', 'm')
            ->orderBy('nome')
            ->pluck('tipo_container_id');

        throw_if($equipments->isEmpty(), DomainException::class, 'Nenhum equipamento selecionado!');

        return DB::transaction(function () use ($data, $user, $equipments) {
            $quotation = CotacaoImpo::create([
                'referencia' => $this->nextReference($user),
                'created_at' => now(),
                'created_by' => $user->getKey(),
                'vendedor_id' => $data['vendedor_id'],
                'pessoa_id' => $data['pessoa_id'],
                'armador_id' => $data['armador_id'],
                'coloader_id' => ($data['coloader_id'] ?? null) ?: null,
                'agente_id' => ($data['agente_id'] ?? null) ?: null,
                'porto_origem_id' => $data['porto_origem_id'],
                'porto_destino_id' => $data['porto_destino_id'],
                'incoterm_id' => $data['incoterm_id'],
                'transit_time' => (int) $data['transit_time'],
                'free_time' => (int) ($data['free_time'] ?? 0),
                'transbordo' => $data['transbordo'],
                'frequencia' => $data['frequencia'],
                'validade' => ($data['validade'] ?? null) ?: null,
                'validade_max' => $data['validade_max'],
                'mostra_armador' => (bool) ($data['mostra_armador'] ?? false),
                'mostra_somatorio' => $data['mostra_somatorio'] ?? 'n',
                'mostra_somatorio_iof' => $data['mostra_somatorio_iof'] ?? 's',
                'qtd_bl' => (int) ($data['qtd_bl'] ?? 0) ?: 1,
                'peso' => (float) ($data['peso'] ?? 0),
                'volume' => (float) ($data['volume'] ?? 0),
                'fatura' => (string) ($data['fatura'] ?? ''),
                'observacao' => (string) ($data['observacao'] ?? ''),
                'ctt_agente' => (string) ($data['ctt_agente'] ?? ''),
            ]);

            foreach ($equipments as $equipment) {
                CotacaoImpoContainer::create(['cotacao_impo_id' => $quotation->getKey(), 'tipo_container_id' => $equipment, 'quantidade' => 1]);
                ($this->import)($quotation, $equipment);
            }

            return $quotation;
        });
    }

    /** @param  array<string, mixed>  $data */
    private function validate(array $data): void
    {
        foreach (self::REQUIRED as $field => $message) {
            throw_if(blank($data[$field] ?? null), DomainException::class, $message);
        }

        $client = Pessoa::find($data['pessoa_id']);

        throw_if(! $client, DomainException::class, self::REQUIRED['pessoa_id']);
        throw_if($this->parties->isBlacklisted($client->getKey()), DomainException::class, 'O cliente selecionado está na blacklist do sistema!');
        throw_if((int) $client->ctt_agente === 1 && blank(trim((string) ($data['ctt_agente'] ?? ''))), DomainException::class, 'É necessário informar o contato do Agente!');

        $allowed = $client->allowedCarrierIds();

        throw_if($allowed->isNotEmpty() && ! $allowed->contains((int) $data['armador_id']), DomainException::class, 'O armador selecionado não está permitido para o cliente.');
    }

    /** getSequencia: iniciais do nome de quem cria (menos as palavras minúsculas, como "da"), a sequência das cotações e o ano. */
    private function nextReference(User $user): string
    {
        $sequence = (int) DB::table('cotacao_booking')->lockForUpdate()->max('sequencia') + 1;
        DB::table('cotacao_booking')->insert(['sequencia' => $sequence]);

        $initials = collect(explode(' ', (string) $user->nome))
            ->reject(fn (string $word) => ctype_lower(substr($word, 0, 1)))
            ->map(fn (string $word) => mb_substr($word, 0, 1))
            ->implode('');

        return $initials.$sequence.'-'.now()->format('y');
    }
}
