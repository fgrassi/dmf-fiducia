<?php

namespace App\Actions\CotacaoImpoAereo;

use App\Actions\Booking\Creation\BookingParties;
use App\Actions\CotacaoImpo\CreateQuotation;
use App\Models\CotacaoImpoAereo;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * cotacaoImpoAereo/save (legado): grava a cotação nova (com a referência REF, a mesma sequência das outras cotações) ou a
 * alterada. As validações que só existiam no navegador rodam aqui, na ordem do legado. Rota e Ref. Cliente em branco ficam texto
 * vazio e peso e volume, zero, como o legado gravava.
 *
 * Diferença do legado, por correção: o agente apagado na edição sai da cotação (o legado só gravava o agente informado e mantinha
 * o antigo).
 */
class SaveQuotation
{
    private const REQUIRED = [
        'pessoa_id' => 'É necessário selecionar um Cliente!',
        'vendedor_id' => 'É necessário selecionar um Vendedor!',
        'cia_aerea_id' => 'É necessário selecionar a Cia Aérea!',
        'porto_origem_id' => 'É necessário selecionar a Origem!',
        'porto_destino_id' => 'É necessário selecionar o Destino!',
        'transit_time' => 'É necessário selecionar o Transit Time!',
        'frequencia' => 'É necessário selecionar a Frequência dos Vôos!',
        'validade' => 'É necessário informar uma Data de Validade!',
        'incoterm_id' => 'É necessário informar o Incoterm!',
    ];

    public function __construct(private BookingParties $parties, private CreateQuotation $references) {}

    /**
     * @param  array<string, mixed>  $data  colunas de cotacao_impo_aereo
     *
     * @throws DomainException
     */
    public function __invoke(array $data, User $user, ?CotacaoImpoAereo $quotation = null): CotacaoImpoAereo
    {
        throw_if($this->parties->isBlacklisted($data['pessoa_id'] ?? 0), DomainException::class, 'O cliente selecionado está na blacklist do sistema!');

        foreach (self::REQUIRED as $field => $message) {
            throw_if(blank($data[$field] ?? null), DomainException::class, $message);
        }

        return DB::transaction(function () use ($data, $user, $quotation) {
            $quotation ??= new CotacaoImpoAereo([
                'created_at' => now(),
                'created_by' => $user->getKey(),
                'referencia' => $this->reference($user),
            ]);

            $quotation->fill([
                ...array_intersect_key($data, array_flip(['vendedor_id', 'pessoa_id', 'cia_aerea_id', 'porto_origem_id', 'porto_destino_id', 'transit_time', 'frequencia', 'validade', 'incoterm_id'])),
                'agente_id' => ($data['agente_id'] ?? null) ?: null,
                'rota' => (string) ($data['rota'] ?? ''),
                'fatura' => (string) ($data['fatura'] ?? ''),
                'observacao' => (string) ($data['observacao'] ?? ''),
                'peso' => (float) ($data['peso'] ?? 0),
                'volume' => (float) ($data['volume'] ?? 0),
                'mostra_somatorio_iof' => ($data['mostra_somatorio_iof'] ?? 's') === 'n' ? 'n' : 's',
            ])->save();

            return $quotation;
        });
    }

    /** getSequencia: REF, as iniciais de quem cria, a sequência das cotações e o ano. */
    public function reference(User $user): string
    {
        return 'REF'.$this->references->nextReference($user);
    }
}
