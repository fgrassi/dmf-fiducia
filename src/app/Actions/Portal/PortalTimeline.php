<?php

namespace App\Actions\Portal;

use App\Models\Embarque;
use App\Models\IntegracaoPortalEvento;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * IntegracaoPortalService::buildTimeline (legado): a linha do tempo dos eventos do portal, por container (o que é do navio entra em todos),
 * agrupada por local. Eventos de documentação (SHIPMENT e códigos de emissão do BL) não entram, como no site do armador.
 *
 * @phpstan-type Row array{id: int, lido: bool, descricao: string, datetime: ?string, title: string, location: ?string, facility: ?string, equipment: ?string, equipment_type: ?string, vessel: ?string, event_code: string, classifier: string, is_estimated: bool, icon: string, sort_ts: int, created_at: ?string, created_ts: int}
 */
class PortalTimeline
{
    private const HIDDEN_CODES = ['RECE', 'DRFT', 'PENA', 'PENU', 'REJE', 'APPR', 'ISSU', 'SURR', 'SUBM', 'VOID', 'CONF', 'REQS', 'CMPL', 'HOLD', 'RELS'];

    private const TITLES = [
        'GTIN' => 'Gate in', 'GTOT' => 'Gate out', 'LOAD' => 'Loaded', 'DISC' => 'Discharged', 'DEPA' => 'Vessel departure', 'ARRI' => 'Vessel arrival',
        'STUF' => 'Stuffed', 'STRP' => 'Stripped', 'PICK' => 'Pick-up', 'DROP' => 'Drop-off', 'INSP' => 'Inspection', 'RECE' => 'Document received',
        'DRFT' => 'Draft', 'APPR' => 'Approved', 'ISSU' => 'Issued', 'CONF' => 'Confirmed',
    ];

    /** Heroicons (o legado usava Material Icons). */
    private const ICONS = [
        'GTIN' => 'heroicon-o-arrow-right-end-on-rectangle', 'GTOT' => 'heroicon-o-arrow-left-start-on-rectangle', 'LOAD' => 'heroicon-o-arrow-up-tray', 'DISC' => 'heroicon-o-arrow-down-tray',
        'DEPA' => 'heroicon-o-globe-alt', 'ARRI' => 'heroicon-o-globe-alt', 'STUF' => 'heroicon-o-inbox-arrow-down', 'STRP' => 'heroicon-o-inbox',
        'PICK' => 'heroicon-o-truck', 'DROP' => 'heroicon-o-truck', 'INSP' => 'heroicon-o-magnifying-glass',
    ];

    private const ISO_LABELS = [
        '22G1' => "20' Dry", '22GP' => "20' Dry", '42G1' => "40' Dry", '42GP' => "40' Dry", '45G1' => "40' Dry High", '45GP' => "40' Dry High",
        '4310' => "40' Dry High", '22R1' => "20' Reefer", '45R1' => "40' Reefer High", '45RT' => "40' Reefer High", '42RT' => "40' Reefer",
    ];

    private const TYPE_ALIASES = [
        "40' HC" => "40' Dry High", "40' STD" => "40' Dry", "20' STD" => "20' Dry",
        "40' HC REEFER" => "40' Reefer High", "40' STD REEFER" => "40' Reefer", "20' REEFER" => "20' Reefer",
    ];

    private const PORTS = ['BRSSZ' => 'Santos', 'BRITJ' => 'Itajaí', 'ECGYE' => 'Guayaquil', 'PAMIT' => 'Manzanillo', 'PABLB' => 'Balboa', 'CNSHA' => 'Shanghai', 'KRPUS' => 'Busan'];

    /** normalizeDateTime: no fuso da aplicação, no formato do banco. */
    public static function normalize(mixed $value): ?string
    {
        if (! $value) {
            return null;
        }

        try {
            return Carbon::parse($value)->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return null;
        }
    }

    /** isInspectorVisibleEvent: o evento entra na linha do tempo (e na contagem de não lidos). */
    public function isVisible(IntegracaoPortalEvento $event): bool
    {
        return $this->parse($event) !== null;
    }

    /**
     * @param  Collection<int, IntegracaoPortalEvento>  $events
     * @return list<array{equipment: ?string, label: string, equipment_type: ?string, last_updated: ?string, latest_event: ?array, latest_actual_event: ?array, estimated_arrival_event: ?array, since_at: ?string, location_groups: list<array>}>
     */
    public function build(Collection $events, ?Embarque $booking = null): array
    {
        $typeMap = $booking ? $this->equipmentTypeMap($booking) : [];
        $rows = $events->map(fn ($event) => $this->parse($event))->filter()->sort(fn ($a, $b) => [$a['sort_ts'], $a['id']] <=> [$b['sort_ts'], $b['id']])->values();
        $transport = $rows->filter(fn ($row) => ! $row['equipment'])->values();
        $containers = [];

        foreach ($rows->filter(fn ($row) => $row['equipment'])->groupBy('equipment') as $equipment => $own) {
            $containers[] = $this->container((string) $equipment, $own->all(), $transport->all(), $typeMap);
        }

        if ($containers === [] && $transport->isNotEmpty()) {
            $containers[] = $this->container(null, [], $transport->all(), $typeMap);
        }

        usort($containers, fn ($a, $b) => strcmp((string) $a['label'], (string) $b['label']));

        return $containers;
    }

    /**
     * @param  list<array>  $own
     * @param  list<array>  $transport
     * @param  array<string, string>  $typeMap
     */
    private function container(?string $equipment, array $own, array $transport, array $typeMap): array
    {
        $rows = collect([...$own, ...$transport])->sort(fn ($a, $b) => [$a['sort_ts'], $a['id']] <=> [$b['sort_ts'], $b['id']])->values();
        $updated = $rows->sortBy('created_ts')->last(fn ($row) => $row['created_ts'] > 0);
        $latest = $rows->last();
        $since = $rows->filter(fn ($row) => ! $row['is_estimated'] && $row['sort_ts'] > 0)->sortBy('sort_ts')->last();
        $types = collect($own)->pluck('equipment_type')->filter()->unique()->values()->all();

        return [
            'equipment' => $equipment,
            'label' => $equipment ?? 'Navio / transporte',
            'equipment_type' => $this->equipmentType($equipment, $types, $typeMap),
            'last_updated' => $updated['created_at'] ?? null,
            'latest_event' => $latest,
            ...$this->summary($rows->all()),
            'since_at' => $since['datetime'] ?? $latest['datetime'] ?? null,
            'location_groups' => $this->locationGroups($rows->all()),
        ];
    }

    /**
     * summarizeContainerTimeline: o último evento realizado e a chegada estimada (ARRI/DISC; na falta, o último estimado).
     *
     * @return array{latest_actual_event: ?array, estimated_arrival_event: ?array}
     */
    private function summary(array $rows): array
    {
        $rows = collect($rows);
        $estimated = $rows->filter(fn ($row) => $row['is_estimated']);

        return [
            'latest_actual_event' => $rows->filter(fn ($row) => ! $row['is_estimated'])->sortBy('sort_ts')->last(),
            'estimated_arrival_event' => $estimated->filter(fn ($row) => in_array($row['event_code'], ['ARRI', 'DISC'], true))->sortBy('sort_ts')->last() ?? $estimated->sortBy('sort_ts')->last(),
        ];
    }

    /** buildLocationGroups: por cidade/porto, na ordem do primeiro evento de cada um. */
    private function locationGroups(array $rows): array
    {
        $groups = collect($rows)->groupBy(fn ($row) => $row['location'] !== null && trim($row['location']) !== '' ? strtoupper(trim($row['location'])) : '__unknown__')
            ->map(function (Collection $events) {
                $location = trim((string) $events->first()['location']);
                $facilities = $events->pluck('facility')->filter()->unique()->values();

                return [
                    'location' => $location !== '' ? $location : null,
                    'facility' => $facilities->count() === 1 ? $facilities->first() : ($events->first()['facility'] ?: null),
                    'label' => $location !== '' ? $location : 'Local não informado',
                    'events' => $events->all(),
                ];
            });

        return $groups->sort(fn ($a, $b) => [$a['events'][0]['sort_ts'], $a['label']] <=> [$b['events'][0]['sort_ts'], $b['label']])->values()->all();
    }

    /** @return ?Row null quando o evento não entra na linha do tempo */
    private function parse(IntegracaoPortalEvento $event): ?array
    {
        $payload = json_decode((string) $event->payload, true);
        $payload = is_array($payload) ? $payload : (json_decode(stripslashes((string) $event->payload), true) ?: []);
        $description = (string) $event->descricao;

        $code = strtoupper((string) ($payload['eventCode'] ?? $payload['transportEventTypeCode'] ?? $payload['equipmentEventTypeCode'] ?? $payload['shipmentEventTypeCode'] ?? ''));
        $code = $code !== '' ? $code : $this->codeFromDescription($description);
        $classifier = strtoupper((string) ($payload['eventClassifierCode'] ?? ''));
        $classifier = $classifier !== '' ? $classifier : $this->classifierFromDescription($description);
        $equipment = trim((string) ($payload['equipmentReference'] ?? ''));
        $equipment = $equipment !== '' ? $equipment : (preg_match('/container\s+([A-Z]{4}\d{7})/i', $description, $m) ? strtoupper($m[1]) : '');
        $place = $this->location($payload);
        $place['location'] ??= $this->locationFromDescription($description);
        $vessel = ! empty($payload['transportCall']['vessel']['vesselName']) ? (string) $payload['transportCall']['vessel']['vesselName'] : (preg_match('/navio\s+([^\.]+)/iu', $description, $m) ? trim($m[1]) : '');
        $title = $this->title($payload, $code, $description, (string) $event->event_type);
        $raw = ! empty($payload['eventDateTime']) ? $payload['eventDateTime'] : $event->event_datetime;
        $datetime = self::normalize($raw);
        $sortTs = $datetime ? (int) strtotime($datetime) : 0;
        $createdAt = self::normalize(! empty($payload['eventCreatedDateTime']) ? $payload['eventCreatedDateTime'] : $raw);
        $type = strtoupper((string) ($payload['eventType'] ?? $event->event_type));

        if ($type === 'SHIPMENT' || in_array($code, self::HIDDEN_CODES, true)) {
            return null;
        }

        return [
            'id' => (int) $event->getKey(),
            'lido' => (bool) $event->lido,
            'descricao' => $description !== '' ? $description : $title,
            'datetime' => $datetime,
            'title' => $title,
            'location' => $place['location'],
            'facility' => $place['facility'],
            'equipment' => $equipment !== '' ? $equipment : null,
            'equipment_type' => $this->typeFromPayload($payload),
            'vessel' => $vessel !== '' ? $vessel : null,
            'event_code' => $code,
            'classifier' => $classifier,
            'is_estimated' => in_array($classifier, ['EST', 'PLN'], true) || preg_match('/\((Planejado|Estimado|Planned|Estimated)\)/iu', $description) || $sortTs > time(),
            'icon' => self::ICONS[$code] ?? 'heroicon-o-ellipsis-horizontal-circle',
            'sort_ts' => $sortTs,
            'created_at' => $createdAt,
            'created_ts' => $createdAt ? (int) strtotime($createdAt) : $sortTs,
        ];
    }

    /** timelineTitle: títulos curtos (Gate in, Vessel departure...), com Empty/Laden quando o evento diz. */
    private function title(array $payload, string $code, string $description, string $fallbackType): string
    {
        $title = match (true) {
            isset(self::TITLES[$code]) => self::TITLES[$code],
            ! empty($payload['translation']['title']) => (string) $payload['translation']['title'],
            ! empty($payload['providerDescription']) => (string) $payload['providerDescription'],
            $description !== '' => rtrim(trim((preg_split('/\s+[—–-]\s+/u', $description, 2) ?: [$description])[0]), '.'),
            $code !== '' => $code,
            $fallbackType !== '' => $fallbackType,
            default => (string) ($payload['eventType'] ?? 'Evento'),
        };
        $empty = strtoupper((string) ($payload['emptyIndicatorCode'] ?? ''));
        $empty = $empty !== '' ? $empty : (preg_match('/\b(vazio|empty)\b/iu', $description) ? 'EMPTY' : (preg_match('/\b(cheio|laden)\b/iu', $description) ? 'LADEN' : ''));

        if ($empty === 'EMPTY' && ! preg_match('/empty|vazio/i', $title)) {
            return $title.' Empty';
        }

        return $empty === 'LADEN' && ! preg_match('/laden|cheio/i', $title) ? $title.' Laden' : $title;
    }

    private function codeFromDescription(string $description): string
    {
        foreach ([
            'GTIN' => '/entrada do container no terminal|gate\s*in/iu', 'GTOT' => '/sa[ií]da do container do terminal|gate\s*out/iu',
            'LOAD' => '/container carregado|loaded/iu', 'DISC' => '/container descarregado|discharged/iu',
            'DEPA' => '/\bpartida\b|vessel departure|depart/iu', 'ARRI' => '/\bchegada\b|vessel arrival|arriv/iu',
        ] as $code => $pattern) {
            if (preg_match($pattern, $description)) {
                return $code;
            }
        }

        return '';
    }

    private function classifierFromDescription(string $description): string
    {
        return match (true) {
            (bool) preg_match('/\((Planejado|Estimado|Planned|Estimated)\)/iu', $description) => 'PLN',
            (bool) preg_match('/\((Realizado|Actual)\)/iu', $description) => 'ACT',
            default => '',
        };
    }

    private function locationFromDescription(string $description): ?string
    {
        return preg_match('/\bem\s+([A-ZÁÉÍÓÚÂÊÔÃÕÇ][A-Za-zÁÉÍÓÚÂÊÔÃÕÇáéíóúâêôãõç\s\-]+?)(?:\s*\(|\s*[—–-]|\.|$)/u', $description, $m) ? trim($m[1]) : null;
    }

    /**
     * timelineLocation: nome e instalação do local; nome de terminal vira a cidade do porto (a instalação guarda o terminal).
     *
     * @return array{location: ?string, facility: ?string}
     */
    private function location(array $payload): array
    {
        $call = $payload['transportCall'] ?? [];
        $loc = is_array($payload['eventLocation'] ?? null) && $payload['eventLocation'] ? $payload['eventLocation'] : (is_array($call['location'] ?? null) ? $call['location'] : []);
        $unCode = (string) ($loc['UNLocationCode'] ?? $loc['unLocationCode'] ?? $call['UNLocationCode'] ?? $call['unLocationCode'] ?? '');
        $name = (string) (! empty($loc['locationName']) ? $loc['locationName'] : ($unCode !== '' ? $unCode : ''));
        $facility = (string) collect([$loc['facilityName'] ?? null, $loc['address']['name'] ?? null, $loc['facilityCode'] ?? null, $call['facilityName'] ?? null, $call['location']['address']['name'] ?? null, $call['facilityCode'] ?? null])->first(fn ($v) => ! empty($v));

        if (preg_match('/terminal|depot|dp world|embarport|port terminal|terminais/i', $name)) {
            $facility = $facility !== '' ? $facility : $name;
            $name = $this->city($name, $unCode) ?: $name;
        }

        return ['location' => $name !== '' ? $name : null, 'facility' => $facility !== '' ? $facility : null];
    }

    private function city(string $name, string $unCode): string
    {
        if (isset(self::PORTS[strtoupper(trim($unCode))])) {
            return self::PORTS[strtoupper(trim($unCode))];
        }

        return preg_match('/\b(Santos|Guayaquil|Manzanillo|Balboa|Itaja[ií]|Busan|Shanghai|Guaruja|Posorja)\b/iu', $name, $m) ? mb_convert_case($m[1], MB_CASE_TITLE) : '';
    }

    private function typeFromPayload(array $payload): ?string
    {
        $iso = (string) ($payload['ISOEquipmentCode'] ?? $payload['equipment']['ISOEquipmentCode'] ?? $payload['equipment']['equipmentSizeType']['ISOEquipmentCode'] ?? '');

        return $iso === '' ? null : (self::ISO_LABELS[strtoupper(trim($iso))] ?? strtoupper($iso));
    }

    /** resolveContainerEquipmentType: o tipo dos eventos (se único), o do BL, o único da reserva, ou o primeiro dos eventos. */
    private function equipmentType(?string $equipment, array $fromEvents, array $map): ?string
    {
        return match (true) {
            count($fromEvents) === 1 => $fromEvents[0],
            $equipment && isset($map[strtoupper(trim($equipment))]) => $map[strtoupper(trim($equipment))],
            isset($map['__default__']) => $map['__default__'],
            default => $fromEvents[0] ?? null,
        };
    }

    /**
     * buildEquipmentTypeMap: número do container => tipo (do BL); `__default__` é o tipo único das mercadorias da reserva (sem LCL).
     *
     * @return array<string, string>
     */
    private function equipmentTypeMap(Embarque $booking): array
    {
        $map = [];

        $containers = DB::table('container as c')
            ->join('bl as b', 'b.bl_id', '=', 'c.bl_id')
            ->leftJoin('tipo_container as t', 't.tipo_container_id', '=', 'c.tipo_container_id')
            ->where('b.embarque_id', $booking->getKey())
            ->get(['c.numero', 't.nome', 't.iso_code']);

        foreach ($containers as $container) {
            $number = strtoupper(trim((string) $container->numero));
            $label = $this->typeLabel($container->nome, $container->iso_code);

            if ($number !== '' && $label !== null) {
                $map[$number] = $label;
            }
        }

        $labels = DB::table('mercadoria as m')
            ->join('tipo_container as t', 't.tipo_container_id', '=', 'm.tipo_container_id')
            ->where('m.embarque_id', $booking->getKey())
            ->where('m.tipo_container_id', '<>', 20)
            ->get(['t.nome', 't.iso_code'])
            ->map(fn ($type) => $this->typeLabel($type->nome, $type->iso_code))
            ->filter()
            ->unique();

        return $labels->count() === 1 ? $map + ['__default__' => $labels->first()] : $map;
    }

    private function typeLabel(?string $name, ?string $iso): ?string
    {
        $name = trim((string) $name);

        return $name !== '' ? (self::TYPE_ALIASES[$name] ?? $name) : (self::ISO_LABELS[strtoupper(trim((string) $iso))] ?? null);
    }
}
