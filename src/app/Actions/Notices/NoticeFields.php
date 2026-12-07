<?php

namespace App\Actions\Notices;

use App\Enums\Notice;
use App\Models\Embarque;
use App\Models\FinDemurrage;
use App\Models\NoticeSetting;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;

/**
 * Campos que a tela Avisos deixa escolher, na ordem que quiser, para montar a tabela {{lista}} dos avisos de reservas e de containers:
 * cada coluna é um campo do catálogo mais um título opcional; sem escolha salva vale o padrão do aviso (o do legado).
 */
class NoticeFields
{
    /** Relações que o catálogo lê da reserva; as rotinas carregam todas de uma vez. */
    public const BOOKING_RELATIONS = ['cliente', 'importador', 'agente', 'armador', 'navio', 'navioDestino', 'portoOrigem', 'portoDestino', 'goods.equipment'];

    /**
     * Colunas padrão: campo e título (nulo vale o título do catálogo). Vazio nos avisos sem tabela editável.
     *
     * @return list<array{0: string, 1: ?string}>
     */
    public static function defaults(Notice $notice): array
    {
        return match ($notice) {
            Notice::LclPending => [['reserva', null], ['cliente', null], ['eta', null]],
            Notice::FreeHandPending => [['reserva', 'N° Reserva'], ['cliente', 'Nome Cliente'], ['eta', null]],
            Notice::PendingArrival => [['reserva', null], ['cliente', null], ['eta', null], ['equipamento', null], ['armador', null], ['master_bl', 'BL Master'], ['navio_final', null], ['porto_destino', 'Destino']],
            Notice::DeparturesHsudMaersk, Notice::DeparturesHapag => [['reserva', 'Booking'], ['cliente', null], ['armador', null], ['etd', null], ['porto_destino', 'Destino'], ['confirmacao', null]],
            Notice::DirectBlWithoutMbl => [['reserva', null], ['cliente', null], ['saida_efetiva', null]],
            Notice::DraftReadiness => [['reserva', null], ['cliente', null], ['armador', null], ['deadline_draft', 'Deadline Draft Armador'], ['etd', null], ['eta', null]],
            Notice::DemurrageOverdue, Notice::DemurrageSellers, Notice::FreehandOverdue, Notice::FreehandSellers => [['container', null], ['reserva', null], ['cliente', null], ['chegada_efetiva', null], ['free_time', null], ['dias_demurrage', 'Demurrage']],
            Notice::FreeTimeHalfUsed => [['reserva', null], ['cliente', null], ['data_inicial', null], ['free_time_container', 'Free Time'], ['data_limite', null], ['dias_free_time', null]],
            default => [],
        };
    }

    /**
     * Campos disponíveis no aviso: chave => [rótulo, valor da linha (a reserva ou o container do aviso)].
     *
     * @return array<string, array{0: string, 1: Closure(Embarque|FinDemurrage): scalar|HtmlString|null}>
     */
    public static function catalog(Notice $notice): array
    {
        if (self::defaults($notice) === []) {
            return [];
        }

        $booking = fn (string $label, Closure $value): array => [$label, fn (Embarque|FinDemurrage $row) => $value($row instanceof FinDemurrage ? $row->embarque : $row)];
        $fields = [
            'reserva' => $booking('Reserva', fn (Embarque $b) => $b->booking),
            'cliente' => $booking('Cliente', fn (Embarque $b) => $b->cliente?->nome),
            'invoice' => $booking('Invoice', fn (Embarque $b) => $b->invoice),
            'house_bl' => $booking('House BL', fn (Embarque $b) => $b->house_bl),
            'master_bl' => $booking('Master BL', fn (Embarque $b) => $b->master_bl),
            'importador' => $booking('Importador', fn (Embarque $b) => $b->importador?->nome),
            'agente' => $booking('Agente', fn (Embarque $b) => $b->agente?->nome),
            'armador' => $booking('Armador', fn (Embarque $b) => $b->armador?->nome),
            'navio' => $booking('Navio', fn (Embarque $b) => $b->navio?->nome),
            'navio_final' => $booking('Navio Final', fn (Embarque $b) => ($b->navioDestino ?? $b->navio)?->nome),
            'porto_origem' => $booking('Porto de origem', fn (Embarque $b) => $b->portoOrigem?->nome),
            'porto_destino' => $booking('Porto de destino', fn (Embarque $b) => $b->portoDestino?->nome),
            'etd' => $booking('ETD', fn (Embarque $b) => self::date($b->saida_prevista)),
            'eta' => $booking('ETA', fn (Embarque $b) => self::date($b->chegada_prevista)),
            'saida_efetiva' => $booking('Saída Efetiva', fn (Embarque $b) => self::date($b->saida_efetiva)),
            'chegada_efetiva' => $booking('Chegada Efetiva', fn (Embarque $b) => self::date($b->chegada_efetiva)),
            'deadline_draft' => $booking('Deadline Draft Armador', fn (Embarque $b) => filled($b->deadline_draft_armador) && ! str_starts_with($b->deadline_draft_armador, '0000') ? date('d/m/Y H:i', strtotime($b->deadline_draft_armador)) : ''),
            'confirmacao' => $booking('Confirmação', fn (Embarque $b) => [0 => 'NÃO', 1 => 'SIM'][$b->controle_confirmacao] ?? ''),
            'free_time' => $booking('Free Time', fn (Embarque $b) => (int) $b->free_time),
            'equipamento' => $booking('Equipamento', fn (Embarque $b) => new HtmlString('<ul>'.$b->goods->map(fn ($good) => '<li>'.e($good->quantidade.'x'.$good->equipment?->nome).'</li>')->implode('').'</ul>')),
        ];

        if (self::isContainerNotice($notice)) {
            $start = fn (FinDemurrage $c): Carbon => $c->data_retirada->copy()->subDay();

            $fields['free_time'][0] = 'Free Time da reserva';
            $fields += [
                'container' => ['Container', fn (FinDemurrage $c) => $c->container],
                'data_inicial' => ['Data Inicial (retirada)', fn (FinDemurrage $c) => $c->data_retirada?->format('d/m/Y')],
                'free_time_container' => ['Free Time do container', fn (FinDemurrage $c) => $c->free_time],
                'data_limite' => ['Data Limite', fn (FinDemurrage $c) => $c->data_retirada && $c->free_time !== null ? $start($c)->addDays((int) $c->free_time)->format('d/m/Y') : ''],
                'dias_free_time' => ['N° dias de free time usados', fn (FinDemurrage $c) => $c->data_retirada ? self::days($start($c), today()) : ''],
                'dias_demurrage' => ['Dias de demurrage', fn (FinDemurrage $c) => max(self::days(Carbon::parse($c->embarque->chegada_efetiva), today()) - (int) $c->embarque->free_time, 0)],
            ];
        }

        return $fields;
    }

    /** Os avisos cujas linhas são containers (FinDemurrage), não reservas. */
    public static function isContainerNotice(Notice $notice): bool
    {
        return in_array($notice, [Notice::DemurrageOverdue, Notice::DemurrageSellers, Notice::FreehandOverdue, Notice::FreehandSellers, Notice::FreeTimeHalfUsed], true);
    }

    /**
     * As colunas do aviso: as salvas na tela ou, sem elas, as padrão; o título em branco vale o do catálogo.
     *
     * @return list<array{field: string, title: string}>
     */
    public static function columns(Notice $notice): array
    {
        $catalog = self::catalog($notice);
        $resolve = fn (array $columns): array => collect($columns)
            ->filter(fn (array $column) => isset($catalog[$column['field']]))
            ->map(fn (array $column) => ['field' => $column['field'], 'title' => filled($column['label'] ?? null) ? $column['label'] : $catalog[$column['field']][0]])
            ->values()
            ->all();

        return $resolve(NoticeSetting::for($notice->value)?->columns ?? [])
            ?: $resolve(array_map(fn (array $default) => ['field' => $default[0], 'label' => $default[1]], self::defaults($notice)));
    }

    private static function date(?string $date): string
    {
        return filled($date) && ! str_starts_with($date, '0000') ? date('d/m/Y', strtotime($date)) : '';
    }

    private static function days(Carbon $from, Carbon $to): int
    {
        return (int) abs($from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay(), false));
    }
}
