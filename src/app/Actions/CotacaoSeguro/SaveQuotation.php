<?php

namespace App\Actions\CotacaoSeguro;

use App\Actions\Booking\Creation\BookingParties;
use App\Actions\CotacaoImpo\CreateQuotation;
use App\Models\CotacaoSeguro;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * cotacaoSeguro/save (legado): grava a cotação nova (com a referência SEG, a mesma sequência das outras cotações) ou a
 * alterada. As validações que só existiam no navegador rodam aqui. Cobertura em branco fica nula; o custo do seguro só muda
 * quando a calculadora deu um valor, como no legado.
 */
class SaveQuotation
{
    private const REQUIRED = [
        'pessoa_id' => 'É necessário selecionar um Cliente!',
        'vendedor_id' => 'É necessário selecionar um Vendedor!',
        'porto_origem_id' => 'É necessário selecionar a Origem!',
        'porto_destino_id' => 'É necessário selecionar o Destino!',
        'moeda_id' => 'É necessário informar a Moeda!',
        'valor_fob' => 'É necessário informar o Valor FOB!',
        'valor_frete' => 'É necessário informar o Valor do Frete!',
        'despesas' => 'É necessário informar o valor das Despesas!',
    ];

    public function __construct(private BookingParties $parties, private CreateQuotation $references) {}

    /**
     * @param  array<string, mixed>  $data  colunas de cotacao_seguro
     *
     * @throws DomainException
     */
    public function __invoke(array $data, User $user, ?CotacaoSeguro $quotation = null): CotacaoSeguro
    {
        throw_if($this->parties->isBlacklisted($data['pessoa_id'] ?? 0), DomainException::class, 'O cliente selecionado está na blacklist do sistema!');

        foreach (self::REQUIRED as $field => $message) {
            throw_if(blank($data[$field] ?? null), DomainException::class, $message);
        }

        return DB::transaction(function () use ($data, $user, $quotation) {
            $quotation ??= new CotacaoSeguro([
                'created_at' => now(),
                'created_by' => $user->getKey(),
                'referencia' => $this->reference($user),
            ]);

            $quotation->fill([
                ...array_intersect_key($data, array_flip(['vendedor_id', 'pessoa_id', 'porto_origem_id', 'porto_destino_id', 'garantia', 'mercadoria', 'tipo_transporte', 'observacao', 'moeda_id', 'valor_fob', 'valor_frete', 'despesas'])),
                'cobertura' => (float) ($data['cobertura'] ?? 0) ?: null,
                'cobertura_despesa' => (float) ($data['cobertura_despesa'] ?? 0) ?: null,
                'franquia' => blank($data['franquia'] ?? null) ? null : $data['franquia'],
            ]);

            if ((float) ($data['custo_seguro'] ?? 0)) {
                $quotation->custo_seguro = $data['custo_seguro'];
            }

            $quotation->save();

            return $quotation;
        });
    }

    /** getSequencia: SEG, as iniciais de quem cria, a sequência das cotações e o ano. */
    public function reference(User $user): string
    {
        return 'SEG'.$this->references->nextReference($user);
    }
}
