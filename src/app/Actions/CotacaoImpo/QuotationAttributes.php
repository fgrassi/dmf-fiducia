<?php

namespace App\Actions\CotacaoImpo;

use App\Actions\Booking\Creation\BookingParties;
use App\Models\Pessoa;
use DomainException;

/**
 * O cabeçalho da cotação na criação e na edição: as validações que só existiam no navegador e os valores como o legado grava
 * (em branco, texto vazio e zero; só o coloader, o agente e a validade inicial ficam nulos).
 */
class QuotationAttributes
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

    public function __construct(private BookingParties $parties) {}

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws DomainException
     */
    public function requireFields(array $data): Pessoa
    {
        foreach (self::REQUIRED as $field => $message) {
            throw_if(blank($data[$field] ?? null), DomainException::class, $message);
        }

        $client = Pessoa::find($data['pessoa_id']);

        throw_if(! $client, DomainException::class, self::REQUIRED['pessoa_id']);

        return $client;
    }

    /**
     * Cliente fora da blacklist e com o contato do agente, quando o cadastro exige.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws DomainException
     */
    public function checkClient(Pessoa $client, array $data): void
    {
        throw_if($this->parties->isBlacklisted($client->getKey()), DomainException::class, 'O cliente selecionado está na blacklist do sistema!');
        throw_if((int) $client->ctt_agente === 1 && blank(trim((string) ($data['ctt_agente'] ?? ''))), DomainException::class, 'É necessário informar o contato do Agente!');
    }

    /** @throws DomainException */
    public function checkCarrier(Pessoa $client, int $carrierId): void
    {
        $allowed = $client->allowedCarrierIds();

        throw_if($allowed->isNotEmpty() && ! $allowed->contains($carrierId), DomainException::class, 'O armador selecionado não está permitido para o cliente.');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function columns(array $data): array
    {
        return [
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
        ];
    }
}
