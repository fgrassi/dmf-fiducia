<?php

namespace App\Actions\CotacaoExpo;

use App\Actions\Booking\Creation\BookingParties;
use DomainException;

/**
 * O cabeçalho da cotação de exportação, na criação e na edição: as validações que só existiam no navegador e os valores como o legado grava.
 * Em branco, só a data efetiva, o free time e o destino final ficam nulos.
 */
class QuotationAttributes
{
    /** Observação que a tela de criação já traz preenchida. */
    public const DEFAULT_REMARKS = "SUJEITO AS TAXAS E PROCEDIMENTOS LOCAIS NO DESTINO.\n\nPARA ESTA NEGOCIAÇÃO NÃO TEMOS FREE TIME ESPECIAL NEGOCIADO.\n\nAS TAXAS DE ORIGEM PODERÃO SOFRER ALTERAÇÃO ATÉ A DATA EFETIVA DO EMBARQUE.\n\nPARA DESTINOS COM IN LAND, FICAR ATENTO A LIMITAÇÃO DE PESO IMPOSTA PELO PAÍS DE DESTINO. GENTILEZA CONSULTAR SOBRE A LIMITAÇÃO ANTES DA EFETIVAÇÃO DA RESERVA.";

    /** MSC: o texto sobre o transit time acompanha a escolha do armador. */
    public const MSC_CARRIER = 13;

    public const MSC_NOTE = "\n\nSALIENTAMOS QUE O TRANSIT TIME TOTAL É APROXIMADO E NÃO CONTEMPLA 'WAITING TIME' NO(s) PORTOS(s) DE TRANSBORDO.";

    /** Tipo de container da carga fracionada (LCL) que não se mistura com os outros. */
    public const LCL_EQUIPMENT = 20;

    private const REQUIRED = [
        'pessoa_id' => 'É necessário selecionar um Cliente!',
        'vendedor_id' => 'É necessário selecionar um Vendedor!',
        'armador_id' => 'É necessário selecionar um Armador!',
        'porto_origem_id' => 'É necessário selecionar o Porto de Origem!',
        'porto_destino_id' => 'É necessário selecionar o Porto de Destino!',
        'transit_time' => 'É necessário selecionar o Transit Time!',
        'transbordo' => 'É necessário selecionar o Transbordo! Se não houver, informe "DIRETO"',
        'frequencia' => 'É necessário informar a Frequência dos Navios!',
        'validade' => 'É necessário informar uma Data de Validade!',
        'produto_id' => 'É necessário informar um Produto!',
    ];

    public function __construct(private BookingParties $parties) {}

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws DomainException
     */
    public function requireFields(array $data): void
    {
        foreach (self::REQUIRED as $field => $message) {
            throw_if(blank($data[$field] ?? null), DomainException::class, $message);
        }
    }

    /**
     * Na edição o legado só confere a blacklist na troca de cliente (verificaRestricaoTotal).
     *
     * @throws DomainException
     */
    public function checkClient(int|string $clientId): void
    {
        throw_if($this->parties->isBlacklisted($clientId), DomainException::class, 'O cliente selecionado está na blacklist do sistema!');
    }

    /**
     * validaTipos: pelo menos um equipamento, e a carga fracionada (LCL) não se mistura com outro.
     *
     * @param  list<int|string>  $equipments
     *
     * @throws DomainException
     */
    public function checkEquipments(array $equipments): void
    {
        throw_if($equipments === [], DomainException::class, 'É OBRIGATÓRIO selecionar pelo menos um tipo de equipamento!');
        throw_if(count($equipments) > 1 && in_array(self::LCL_EQUIPMENT, array_map('intval', $equipments), true), DomainException::class, 'Não é possível adicionar equipamentos LCL e FCL na mesma cotação');
    }

    /** verificaObservacaoArmador: com a MSC o texto entra no fim das observações; com outro armador ele sai. */
    public static function remarksFor(string $remarks, int $carrierId): string
    {
        $hasNote = str_contains($remarks, self::MSC_NOTE);

        return match (true) {
            $carrierId === self::MSC_CARRIER && ! $hasNote => $remarks.self::MSC_NOTE,
            $carrierId !== self::MSC_CARRIER && $hasNote => str_replace(self::MSC_NOTE, '', $remarks),
            default => $remarks,
        };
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
            'porto_origem_id' => $data['porto_origem_id'],
            'porto_destino_id' => $data['porto_destino_id'],
            'transit_time' => (int) $data['transit_time'],
            'transbordo' => $data['transbordo'],
            'frequencia' => $data['frequencia'],
            'validade' => $data['validade'],
            'effective_date' => ($data['effective_date'] ?? null) ?: null,
            'mostra_armador' => (bool) ($data['mostra_armador'] ?? false),
            'produto_id' => $data['produto_id'],
            'observacao' => (string) ($data['observacao'] ?? ''),
            'free_time_destino' => (int) ($data['free_time_destino'] ?? 0) ?: null,
            'volume' => (float) ($data['volume'] ?? 0),
            'peso' => (float) ($data['peso'] ?? 0),
            'place_of_receipt' => (string) ($data['place_of_receipt'] ?? ''),
            'destino_final_id' => (int) ($data['destino_final_id'] ?? 0) ?: null,
        ];
    }
}
