<?php

namespace App\Actions\CotacaoExpo;

use App\Actions\Booking\Creation\BookingParties;
use App\Models\ConsultaCnpj;
use App\Models\Pessoa;
use Illuminate\Support\Facades\DB;

/** Os avisos que a tela de criação da cotação de exportação abre enquanto os campos são escolhidos. Nenhum impede de salvar. */
class QuotationWarnings
{
    /** verificaConsultaCnpj: fora da reserva, consulta expirada ou inexistente não é avisada. */
    private const CNPJ = [ConsultaCnpj::RESTRICTED => 'Restrição', ConsultaCnpj::REVIEW => 'Necessita revisão'];

    public function __construct(private BookingParties $parties) {}

    /** Blacklist, restrições parciais, consulta de CNPJ e a observação do cadastro (mostraInfo). @return list<string> */
    public function client(int $clientId): array
    {
        $client = Pessoa::find($clientId);

        if (! $client) {
            return [];
        }

        $warnings = $this->parties->warnings($clientId, false, false);

        if ($status = self::CNPJ[$client->cnpjStatus()] ?? null) {
            $warnings[] = "Consulta de CNPJ: {$status}";
        }

        if (filled($client->obs)) {
            $warnings[] = $this->plain($client->obs);
        }

        return $warnings;
    }

    /** instrucaoEspecialPorto: a instrução especial mais nova do país do porto de destino. */
    public function specialInstruction(int $portId): ?string
    {
        $country = DB::table('porto as p')
            ->join('paises as c', 'c.paises_id', '=', 'p.ref_pais')
            ->where('p.porto_id', $portId)
            ->first(['c.paises_id', 'c.nome']);

        $instruction = $country
            ? trim((string) DB::table('instrucao_especial')->where('paises_id', $country->paises_id)->orderByDesc('instrucao_especial_id')->value('instrucao'))
            : '';

        return $instruction === '' ? null : "Instrução Especial - {$country->nome}\n{$instruction}";
    }

    /** Os textos de cadastro vêm de editor rico: as quebras viram linhas e as tags saem. */
    private function plain(string $html): string
    {
        $text = str_ireplace(['</p>', '<br>', '<br/>', '<br />'], "\n", $html);

        return trim(html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8'));
    }
}
