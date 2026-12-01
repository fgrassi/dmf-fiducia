<?php

namespace App\Actions\CotacaoImpo;

use App\Models\CotacaoImpo;
use App\Models\CotacaoImpoContainer;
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
    public function __construct(private ImportMatrixValues $import, private QuotationAttributes $attributes) {}

    /**
     * @param  array<string, mixed>  $data  colunas de cotacao_impo e `equipamentos` (ids de tipo_container)
     *
     * @throws DomainException
     */
    public function __invoke(array $data, User $user): CotacaoImpo
    {
        $client = $this->attributes->requireFields($data);
        $this->attributes->checkClient($client, $data);
        $this->attributes->checkCarrier($client, (int) $data['armador_id']);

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
                ...$this->attributes->columns($data),
            ]);

            foreach ($equipments as $equipment) {
                CotacaoImpoContainer::create(['cotacao_impo_id' => $quotation->getKey(), 'tipo_container_id' => $equipment, 'quantidade' => 1]);
                ($this->import)($quotation, $equipment);
            }

            return $quotation;
        });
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
