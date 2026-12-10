<?php

namespace App\Actions\Portal;

use App\Actions\Carriers\PortalReferenceMap;
use App\Models\Armador;
use App\Models\Embarque;
use Illuminate\Support\Facades\DB;

/**
 * IntegracaoPortalService (legado): quais campos da reserva vão na consulta ao Portal Integrador (de-para do armador), se a reserva
 * pode ser integrada e as consultas montadas. HMM (HDMU) exige booking e container juntos; os demais, um parâmetro só.
 */
class PortalReferences
{
    public const HMM = 'HDMU';

    /** isEmbarqueEnabled: armador habilitado, com SCAC, e a reserva tem todos os campos do de-para. */
    public function enabled(Embarque $booking): bool
    {
        $carrier = $booking->armador;

        return $carrier
            && (int) $carrier->integracao_portal === 1
            && trim((string) $carrier->scac) !== ''
            && $this->validate($booking) === [];
    }

    /** @return array<string, string> parâmetro do portal => origem na reserva (impo ou expo, conforme a reserva) */
    public function map(Embarque $booking): array
    {
        $column = strtolower(trim((string) $booking->impor_expor)) === 'e' ? 'integracao_portal_refs_expo' : 'integracao_portal_refs_impo';

        return PortalReferenceMap::decode($booking->armador?->{$column});
    }

    /** @return list<string> mensagens de validação; vazio quando a reserva pode ser consultada */
    public function validate(Embarque $booking): array
    {
        $carrier = $booking->armador;

        if (! $carrier || (int) $carrier->integracao_portal !== 1) {
            return ['Armador não habilitado para integração com o portal.'];
        }

        $errors = trim((string) $carrier->scac) === '' ? ['SCAC do armador não informado.'] : [];
        $map = $this->map($booking);
        $errors = [...$errors, ...$this->validateCarrierMap($carrier, $map)];

        if ($errors) {
            return $errors;
        }

        $values = $this->values($booking, $map);

        foreach ($map as $parameter => $source) {
            $value = $values[$parameter] ?? null;
            $missing = $parameter === PortalReferenceMap::CONTAINER ? ! is_array($value) || $value === [] : ($value === null || $value === '');

            if ($missing) {
                $errors[] = 'Campo obrigatório ausente na reserva: '.(PortalReferenceMap::sources()[$source] ?? $source).'.';
            }
        }

        return $errors;
    }

    /** @return array<string, string|list<string>> valor de cada parâmetro (container é a lista dos números do BL) */
    public function values(Embarque $booking, array $map): array
    {
        return collect($map)->map(fn (string $source) => match ($source) {
            PortalReferenceMap::SOURCE_BOOKING => trim((string) $booking->booking),
            'bl.mbl' => $this->mbl($booking),
            'bl.hbl' => $this->hbl($booking),
            PortalReferenceMap::SOURCE_CONTAINER => $this->containers($booking),
            default => '',
        })->all();
    }

    /**
     * buildReferenceQueries: uma consulta por container quando há container no de-para (com o booking junto, se também mapeado);
     * senão uma consulta pelo booking ou, na falta dele, pelo BL.
     *
     * @return list<array<string, string>>
     */
    public function queries(Embarque $booking): array
    {
        $map = $this->map($booking);
        $values = $this->values($booking, $map);
        $reference = (string) ($values[PortalReferenceMap::BOOKING] ?? '');
        $containers = (array) ($values[PortalReferenceMap::CONTAINER] ?? []);
        $usesBooking = isset($map[PortalReferenceMap::BOOKING]);

        if (isset($map[PortalReferenceMap::CONTAINER])) {
            $queries = array_map(fn (string $container) => ($usesBooking ? [PortalReferenceMap::BOOKING => $reference] : []) + [PortalReferenceMap::CONTAINER => $container], $containers);

            return $queries === [] && $usesBooking && $reference !== '' ? [[PortalReferenceMap::BOOKING => $reference]] : $queries;
        }

        if ($usesBooking && $reference !== '') {
            return [[PortalReferenceMap::BOOKING => $reference]];
        }

        $document = (string) ($values[PortalReferenceMap::BL] ?? '');

        return isset($map[PortalReferenceMap::BL]) && $document !== '' ? [[PortalReferenceMap::BL => $document]] : [];
    }

    /** @param  array<string, string>  $map */
    private function validateCarrierMap(Armador $carrier, array $map): array
    {
        $keys = array_keys($map);

        if (strtoupper(trim((string) $carrier->scac)) === self::HMM) {
            return isset($map[PortalReferenceMap::BOOKING], $map[PortalReferenceMap::CONTAINER]) ? [] : ['Armador HMM exige mapear Booking armador e Container no cadastro do armador.'];
        }

        $bookingAndContainer = count($keys) === 2 && isset($map[PortalReferenceMap::BOOKING], $map[PortalReferenceMap::CONTAINER]);

        return count($keys) > 1 && ! $bookingAndContainer ? ['Este armador aceita apenas um parâmetro por consulta (exceto HMM: booking + container).'] : [];
    }

    private function mbl(Embarque $booking): string
    {
        return trim((string) $booking->master_bl) ?: $this->firstBlValue($booking, 'mbl_number');
    }

    private function hbl(Embarque $booking): string
    {
        return trim((string) $booking->house_bl) ?: $this->firstBlValue($booking, 'bl');
    }

    private function firstBlValue(Embarque $booking, string $column): string
    {
        return $booking->bls()->orderBy('bl_id')->pluck($column)->map(fn ($v) => trim((string) $v))->first(fn ($v) => $v !== '') ?? '';
    }

    /** @return list<string> */
    private function containers(Embarque $booking): array
    {
        return DB::table('container as c')
            ->join('bl as b', 'b.bl_id', '=', 'c.bl_id')
            ->where('b.embarque_id', $booking->getKey())
            ->pluck('c.numero')
            ->map(fn ($number) => strtoupper(trim((string) $number)))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }
}
