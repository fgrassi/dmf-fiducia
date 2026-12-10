<?php

namespace App\Actions\Portal;

use App\Models\Embarque;
use App\Models\IntegracaoPortalEvento;
use Illuminate\Support\Collection;

/**
 * IntegracaoPortalService / IntegracaoPortalEventoTable (legado): grava os eventos recebidos (um por chave de deduplicação, atualizando
 * o que já existe), marca como lidos e conta os não lidos que aparecem na linha do tempo.
 */
class PortalEvents
{
    public function __construct(private PortalTimeline $timeline) {}

    /**
     * upsertEvents: grava os eventos da reserva.
     *
     * @param  list<mixed>  $events
     * @return int quantos eram novos
     */
    public function upsert(int $bookingId, array $events): int
    {
        $created = 0;

        foreach ($events as $event) {
            if (is_array($event) && $this->upsertOne($bookingId, $event)) {
                $created++;
            }
        }

        return $created;
    }

    /** @return Collection<int, IntegracaoPortalEvento> findByEmbarqueOrdered: do mais recente ao mais antigo */
    public function forBooking(int $bookingId): Collection
    {
        return IntegracaoPortalEvento::where('embarque_id', $bookingId)->orderByDesc('event_datetime')->orderByDesc('integracao_portal_evento_id')->get();
    }

    /** marcarComoLidos: sem ids, todos os não lidos da reserva. */
    public function markRead(int $bookingId, array $ids = []): int
    {
        $ids = array_filter(array_map('intval', $ids));

        return IntegracaoPortalEvento::where('embarque_id', $bookingId)
            ->where('lido', 0)
            ->when($ids, fn ($query) => $query->whereIn('integracao_portal_evento_id', $ids))
            ->update(['lido' => 1]);
    }

    /**
     * countUnreadInspectorEventsByEmbarqueIds: não lidos que entram na linha do tempo (os de documentação ficam de fora).
     *
     * @param  array<int, int|string>  $bookingIds
     * @return array<int, int> reserva => quantidade (só as que têm)
     */
    public function unreadCounts(array $bookingIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $bookingIds))));

        if ($ids === []) {
            return [];
        }

        return IntegracaoPortalEvento::whereIn('embarque_id', $ids)
            ->where('lido', 0)
            ->get()
            ->filter(fn (IntegracaoPortalEvento $event) => $this->timeline->isVisible($event))
            ->countBy('embarque_id')
            ->all();
    }

    /** marcarConsultaEnviada */
    public function markConsulted(Embarque $booking): void
    {
        if ((int) $booking->integracao_portal_enviado !== 1) {
            Embarque::whereKey($booking->getKey())->update(['integracao_portal_enviado' => 1]);
            $booking->integracao_portal_enviado = 1;
        }
    }

    /** upsertOne: true quando criou. */
    private function upsertOne(int $bookingId, array $event): bool
    {
        $key = self::deduplicationKey($event);
        $values = [
            'event_type' => $event['eventType'] ?? null,
            'event_datetime' => PortalTimeline::normalize($event['eventDateTime'] ?? null),
            'descricao' => self::description($event),
            'payload' => json_encode($event),
        ];
        $row = IntegracaoPortalEvento::where('embarque_id', $bookingId)->where('deduplication_key', $key)->first();

        if ($row) {
            $row->update($values);

            return false;
        }

        IntegracaoPortalEvento::create($values + ['embarque_id' => $bookingId, 'deduplication_key' => $key, 'lido' => 0, 'created_at' => now()]);

        return true;
    }

    /** deduplicationKey: o eventID do portal; sem ele, uma impressão digital dos campos que identificam o evento. */
    public static function deduplicationKey(array $event): string
    {
        if (! empty($event['eventID'])) {
            return hash('sha256', (string) $event['eventID']);
        }

        return hash('sha256', json_encode([
            $event['eventType'] ?? null,
            $event['eventClassifierCode'] ?? null,
            $event['eventCode'] ?? null,
            $event['eventDateTime'] ?? null,
            $event['eventCreatedDateTime'] ?? null,
            $event['equipmentReference'] ?? null,
        ]));
    }

    /** extractDescription: a tradução do portal, ou "tipo — código — equipamento". */
    public static function description(array $event): string
    {
        $translation = $event['translation'] ?? [];

        if (! empty($translation['description'])) {
            return (string) $translation['description'];
        }

        if (! empty($translation['title'])) {
            return ! empty($translation['status']) ? $translation['title'].' ('.$translation['status'].')' : (string) $translation['title'];
        }

        return collect([$event['eventType'] ?? null, $event['eventCode'] ?? null, $event['equipmentReference'] ?? null])->filter()->implode(' — ');
    }

    /** Busca a reserva do callback do portal. */
    public function findBooking(string $reference, string $scac): ?Embarque
    {
        return Embarque::query()
            ->join('armador', 'armador.armador_id', '=', 'embarque.armador_id')
            ->where('embarque.booking', $reference)
            ->whereRaw('UPPER(armador.scac) = ?', [strtoupper($scac)])
            ->select('embarque.*')
            ->orderBy('embarque.embarque_id')
            ->first();
    }
}
