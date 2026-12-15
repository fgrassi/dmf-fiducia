<?php

namespace App\Actions\Notices;

use App\Enums\Alert;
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
    public const BOOKING_RELATIONS = ['cliente', 'importador', 'agente', 'armador', 'navio', 'navioDestino', 'portoOrigem', 'portoDestino', 'goods.equipment', 'exportador'];

    /**
     * Colunas padrão: campo e título (nulo vale o título do catálogo). Vazio nos avisos sem tabela editável.
     *
     * @return list<array{0: string, 1: ?string}>
     */
    public static function defaults(Notice|Alert $notice): array
    {
        return match ($notice) {
            Notice::LclPending => [['reserva', null], ['cliente', null], ['eta', null]],
            Notice::FreeHandPending => [['reserva', 'N° Reserva'], ['cliente', 'Nome Cliente'], ['eta', null]],
            Notice::ReleasePending => [['reserva', null], ['chegada_texto', null]],
            Notice::UnconfirmedDepartures => [['reserva', null], ['cliente', null], ['etd', null]],
            Notice::OriginDocsPending => [['cliente', null], ['reserva', 'Embarque'], ['agente', null], ['etd', null], ['eta', null]],
            Notice::CarrierConfirmations => [['reserva', null], ['cliente', null], ['armador', null]],
            Notice::StaleExportBookings, Notice::StaleImportBookings => [['reserva', 'N° Reserva'], ['cliente', 'Nome Cliente'], ['armador', null], ['etd', null], ['eta', null], ['porto_origem', 'Origem'], ['porto_destino', 'Destino'], ['ultimo_tracking', null]],
            Notice::PendingArrival => [['reserva', null], ['cliente', null], ['eta', null], ['equipamento', null], ['armador', null], ['master_bl', 'BL Master'], ['navio_final', null], ['porto_destino', 'Destino']],
            Notice::DeparturesHsudMaersk, Notice::DeparturesHapag => [['reserva', 'Booking'], ['cliente', null], ['armador', null], ['etd', null], ['porto_destino', 'Destino'], ['confirmacao', null]],
            Notice::MblApprovalPending => [['reserva', null], ['cliente', null]],
            Notice::CnpjReviews => [['nome', null], ['cnpj', null], ['cadastro', null], ['validade', null], ['status', null], ['obs', null]],
            Notice::BlockedUsers => [['usuario_id', null], ['nome', null], ['login', null], ['email', null], ['ctr_bloqueio', null]],
            Notice::NewAgents => [['nome', null], ['pais', null], ['network', null], ['cadastrado_por', null]],
            Notice::NoInsurance => [['reserva', null], ['cliente', null], ['incoterm', null], ['etd', 'Saída Prevista'], ['eta', 'Chegada Prevista']],
            Notice::MissingPolicy => [['reserva', null], ['cliente', null], ['etd', null]],
            Notice::InsuranceWithoutValues => [['reserva', 'Reserva Seguro'], ['cliente', 'Nome Cliente'], ['reserva_maritima', null], ['etd_maritima', 'ETD']],
            Notice::MercanteMissing => [['pod', null], ['reserva', null], ['eta', null], ['ultimo_tracking', null]],
            Notice::MercanteValidity => [['agente', null], ['validade', null]],
            Notice::DesiredEtaMismatch => [['cliente', null], ['reserva', null], ['invoice', null], ['armador', null], ['etd', null], ['eta', null], ['eta_desejado', null]],
            Notice::BrokerWithoutContact => [['nome', null]],
            Notice::DirectBlWithoutMbl => [['reserva', null], ['cliente', null], ['saida_efetiva', null]],
            Notice::DraftReadiness => [['reserva', null], ['cliente', null], ['armador', null], ['deadline_draft', 'Deadline Draft Armador'], ['etd', null], ['eta', null]],
            Notice::DemurrageOverdue, Notice::DemurrageSellers, Notice::FreehandOverdue, Notice::FreehandSellers => [['container', null], ['reserva', null], ['cliente', null], ['chegada_efetiva', null], ['free_time', null], ['dias_demurrage', 'Demurrage']],
            Notice::FreeTimeHalfUsed => [['reserva', null], ['cliente', null], ['data_inicial', null], ['free_time_container', 'Free Time'], ['data_limite', null], ['dias_free_time', null]],
            Alert::NfseNotIssued => [['charge', null], ['booking', null], ['bl', null], ['client', null], ['error', null]],
            Alert::InvoiceControlPending => [['armador', null], ['reserva', null], ['cliente', null], ['mbl', null], ['created_at', null], ['etd', null], ['eta', null], ['liberado_at', null], ['situacao', null]],
            Alert::ExpensesNotImported => [['despesa', null], ['matriz', null], ['moeda_br', null], ['br', null], ['moeda_sr', null], ['sr', null], ['equipamento', null], ['billing', null]],
            Notice::AmsMissingUs, Notice::AmsMissingMexico => [['reserva', null], ['cliente_cnpj', 'Cliente'], ['etd', null]],
            Notice::AmsPendingAfrica, Notice::AmsPendingUae => [['reserva', null], ['cliente_cnpj', 'Cliente'], ['agente', null], ['etd', null]],
            Notice::CargoReady => [['reserva', null], ['cliente_de', null], ['deadline_carga', null]],
            Notice::TemperatureLetterDeadline => [['reserva', null], ['exportador', null]],
            Notice::CarrierWithoutImoFiles => [['reserva', null], ['armador', null]],
            Notice::HapagPending => [['reserva', null], ['cliente', null]],
            Notice::PendingTakers => [['nome', null], ['cnpj', null], ['pendencias', null]],
            Notice::ExpenseDue => [['fornecedor', null], ['categoria', null], ['descricao', null], ['dia_vencimento', null], ['data_vencimento', null]],
            Notice::DemurrageList => [['cliente', null], ['reserva', 'Booking'], ['invoice', null], ['house_bl', null], ['equipamentos', null]],
            Alert::ChargesGenerated => [['booking', null], ['valor_total', null], ['cliente', null], ['navio', null], ['poo', null], ['pod', null], ['armador', null]],
            Notice::OpenImportCharges => [['reserva', null], ['cliente', null], ['data', 'Data'], ['armador', null]],
            Notice::OpenChargesReport => [['tipo', null], ['cliente', null], ['armador', null], ['reserva', 'Booking'], ['hbl', null], ['data_cobranca', null], ['saida_efetiva', null], ['dif_navio', null], ['dif_cobranca', null]],
            Notice::ReleaseList => [['reserva', 'Booking'], ['bl', null], ['originais', null], ['cliente', null], ['armador', null]],
            Notice::ExchangeDeadline => [['agente', null], ['data_limite', null]],
            Notice::PriorityArrivals => [['reserva', null], ['cliente', 'Cliente'], ['eta', null], ['equipamento', null]],
            Notice::UnreviewedExpenses => [['reserva', null], ['cliente', null], ['eta', null]],
            Notice::BookingsWithoutNote => [['reserva', null], ['cliente', null], ['agente', null], ['eta', null], ['observacao', null]],
            Notice::OpenCommissions => [['responsavel', null], ['reserva', 'Booking'], ['tipo_comissao', null], ['containers', null], ['tipo', 'tipo'], ['moeda', null], ['valor', null]],
            Notice::NotesMonthlyReport => [['reserva', null], ['alteracoes', null]],
            Notice::ReadyToSendToAgent => [['reserva', null], ['saida_prevista', 'Saida Prevista'], ['chegada_prevista', 'Chegada Prevista'], ['importador', null], ['exportador', null], ['agente', null], ['status_dmf', 'Status']],
            Notice::ReadyToSendToCarrier => [['reserva', null], ['saida_prevista', 'Saida Prevista'], ['chegada_prevista', 'Chegada Prevista'], ['importador', null], ['exportador', null], ['agente', null], ['armador', null], ['status_armador', 'Status']],
            Notice::PendingReceipt => [['reserva', null], ['saida_prevista', 'Saida Prevista'], ['chegada_prevista', 'Chegada Prevista'], ['importador', null], ['exportador', null], ['agente', null], ['armador', null], ['data_pgto_armador', 'Data Pagamento Armador']],
            Notice::PendingPayment => [['reserva', null], ['saida_prevista', 'Saida Prevista'], ['chegada_prevista', 'Chegada Prevista'], ['importador', null], ['exportador', null], ['agente', null], ['armador', null]],
            Notice::ConfirmedWithoutInvoice => [['reserva', null], ['saida_efetiva', 'Saida Efetiva'], ['chegada_prevista', 'Chegada Prevista'], ['importador', null], ['exportador', null], ['agente', null], ['armador', null]],
            default => [],
        };
    }

    /**
     * Os avisos cujas linhas são arrays já montados pela rotina, com todos os campos: chave => rótulo.
     *
     * @return array<string, string>
     */
    private static function arrayFields(Notice|Alert $notice): array
    {
        $controlPa = ['reserva' => 'Reserva', 'saida_prevista' => 'Saída Prevista', 'saida_efetiva' => 'Saída Efetiva', 'chegada_prevista' => 'Chegada Prevista', 'importador' => 'Importador', 'exportador' => 'Exportador', 'agente' => 'Agente', 'armador' => 'Armador'];

        return match ($notice) {
            Alert::NfseNotIssued => ['charge' => 'Cobrança', 'booking' => 'Booking', 'bl' => 'BL', 'client' => 'Cliente', 'error' => 'Erro'],
            Alert::InvoiceControlPending => ['armador' => 'Armador', 'reserva' => 'Reserva', 'cliente' => 'Cliente', 'mbl' => 'MBL', 'created_at' => 'Criado em', 'etd' => 'ETD', 'eta' => 'ETA', 'liberado_at' => 'Liberado em', 'situacao' => 'Situação'],
            Alert::ExpensesNotImported => ['despesa' => 'Despesa', 'matriz' => 'Matriz', 'moeda_br' => 'Moeda B/R', 'br' => 'B/R', 'moeda_sr' => 'Moeda S/R', 'sr' => 'S/R', 'equipamento' => 'Equipamento', 'billing' => 'Billing'],
            Notice::HapagPending => ['reserva' => 'Reserva', 'cliente' => 'Cliente'],
            Notice::CnpjReviews => ['nome' => 'NOME', 'cnpj' => 'CNPJ', 'cadastro' => 'DATA CADASTRO', 'validade' => 'VALIDADE CONSULTA', 'status' => 'STATUS', 'obs' => 'OBS'],
            Notice::BlockedUsers => ['usuario_id' => 'usuario_id', 'nome' => 'nome', 'login' => 'login', 'email' => 'email', 'ctr_bloqueio' => 'ctr_bloqueio'],
            Notice::NewAgents => ['nome' => 'Nome', 'pais' => 'País', 'network' => 'Network', 'cadastrado_por' => 'Cadastrado por:'],
            Notice::InsuranceWithoutValues => ['reserva' => 'Reserva Seguro', 'cliente' => 'Nome Cliente', 'reserva_maritima' => 'Reserva Maritimo', 'etd_maritima' => 'ETD'],
            Notice::MercanteMissing => ['pod' => 'POD', 'reserva' => 'Reserva', 'eta' => 'ETA', 'ultimo_tracking' => 'Último Tracking'],
            Notice::MercanteValidity => ['agente' => 'Agente', 'validade' => 'Data de Validade do Mercante'],
            Notice::DesiredEtaMismatch => ['cliente' => 'Cliente', 'reserva' => 'Booking', 'invoice' => 'Referência', 'armador' => 'Armador', 'etd' => 'ETD', 'eta' => 'ETA', 'eta_desejado' => 'ETA Desejado'],
            Notice::BrokerWithoutContact => ['nome' => 'Despachante'],
            Notice::PendingTakers => ['nome' => 'Nome', 'cnpj' => 'CNPJ', 'pendencias' => 'Pendências'],
            Notice::ExpenseDue => ['fornecedor' => 'Fornecedor', 'categoria' => 'Categoria', 'descricao' => 'Descrição', 'dia_vencimento' => 'Dia de Vencimento', 'data_vencimento' => 'Data do Vencimento'],
            Notice::DemurrageList => ['cliente' => 'Cliente', 'reserva' => 'Booking', 'invoice' => 'Invoice', 'house_bl' => 'House BL', 'equipamentos' => 'Detalhes do Equipamento'],
            Alert::ChargesGenerated => ['booking' => 'Booking', 'valor_total' => 'Valor Total', 'cliente' => 'Cliente', 'navio' => 'Navio', 'poo' => 'POO', 'pod' => 'POD', 'armador' => 'Armador'],
            Notice::OpenImportCharges => ['reserva' => 'Reserva', 'cliente' => 'Cliente', 'data' => 'Data da cobrança', 'armador' => 'Armador', 'hbl' => 'HBL'],
            Notice::OpenChargesReport => ['tipo' => 'Tipo', 'cliente' => 'Cliente', 'armador' => 'Armador', 'reserva' => 'Reserva', 'hbl' => 'HBL', 'data_cobranca' => 'Data da Cobrança', 'saida_efetiva' => 'Saída/Chegada Efetiva', 'dif_navio' => 'Diferença Navio', 'dif_cobranca' => 'Diferença Cobrança'],
            Notice::ReleaseList => ['reserva' => 'Reserva', 'bl' => 'BL', 'originais' => 'Originais', 'cliente' => 'Cliente', 'armador' => 'Armador'],
            Notice::ExchangeDeadline => ['agente' => 'Agente', 'data_limite' => 'Data Limite'],
            Notice::PriorityArrivals => ['reserva' => 'Reserva', 'cliente' => 'Cliente (CNPJ)', 'eta' => 'ETA', 'equipamento' => 'Equipamento'],
            Notice::UnreviewedExpenses => ['reserva' => 'Reserva', 'cliente' => 'Cliente', 'eta' => 'ETA'],
            Notice::BookingsWithoutNote => ['reserva' => 'Reserva', 'cliente' => 'Cliente', 'agente' => 'Agente', 'eta' => 'ETA', 'observacao' => 'Observação'],
            Notice::OpenCommissions => ['responsavel' => 'Comissionado', 'reserva' => 'Reserva', 'tipo_comissao' => 'Tipo de Comissão', 'containers' => 'Nº de Containers', 'tipo' => 'Receber ou pagar', 'moeda' => 'Moeda', 'valor' => 'Valor Unitário'],
            Notice::NotesMonthlyReport => ['reserva' => 'Reserva', 'alteracoes' => 'Data da Alteração'],
            Notice::ReadyToSendToAgent, Notice::ReadyToSendToCarrier, Notice::PendingReceipt, Notice::PendingPayment, Notice::ConfirmedWithoutInvoice => [...$controlPa, 'status_dmf' => 'Status FI DMF', 'status_armador' => 'Status FI armador', 'data_pgto_armador' => 'Data Pagamento Armador'],
            default => [],
        };
    }

    /**
     * Campos de valor que o legado alinha à direita.
     *
     * @return list<string>
     */
    public static function rightAligned(Notice|Alert $notice): array
    {
        return match ($notice) {
            Notice::OpenCommissions => ['valor'],
            Notice::MercanteValidity => ['validade'],
            default => [],
        };
    }

    /** Os avisos cuja lista é de itens `<li>` com os campos separados por " - ", em vez de tabela (os títulos não valem). */
    public static function isList(Notice|Alert $notice): bool
    {
        return in_array($notice, [Notice::CargoReady, Notice::TemperatureLetterDeadline, Notice::CarrierWithoutImoFiles, Notice::HapagPending, Notice::ReleasePending, Notice::BrokerWithoutContact], true);
    }

    /**
     * Campos que o legado centraliza.
     *
     * @return list<string>
     */
    public static function centered(Notice|Alert $notice): array
    {
        return match ($notice) {
            Notice::ExpenseDue => ['dia_vencimento', 'data_vencimento'],
            Notice::DesiredEtaMismatch => ['etd', 'eta', 'eta_desejado'],
            default => [],
        };
    }

    /** Célula de título da coluna; o padrão é um <th>. */
    public static function headerCell(Notice|Alert $notice, string $title): string
    {
        return match ($notice) {
            Notice::PendingTakers => '<td bgcolor="#7e0001"><font face="Arial" color="white">'.e($title).'</font></td>',
            default => '<th>'.e($title).'</th>',
        };
    }

    /** As linhas alternam o fundo cinza e branco, como no legado. */
    public static function striped(Notice|Alert $notice): bool
    {
        return $notice === Alert::ChargesGenerated;
    }

    /** Atributos da tag <table> de cada aviso (os do legado); o padrão é só a borda. */
    public static function tableAttributes(Notice|Alert $notice): string
    {
        return match ($notice) {
            Notice::OpenImportCharges, Notice::CarrierConfirmations => '',
            Notice::StaleImportBookings => 'border=1 width="100%"',
            Alert::NfseNotIssued, Alert::InvoiceControlPending => 'cellpadding="4" border="1" style="border-collapse:collapse"',
            Notice::OpenChargesReport, Notice::ReleaseList, Notice::NotesMonthlyReport => 'border=1',
            Notice::PendingTakers => 'border="1" cellpadding="6" cellspacing="0"',
            Notice::ExpenseDue => 'border="1" cellpadding="4" cellspacing="0"',
            Notice::DemurrageList => 'width="960px" border="1"',
            Alert::ChargesGenerated => 'cellpadding=1',
            Notice::UnreviewedExpenses, Notice::OpenCommissions => 'border=1 cellpadding=4 cellspacing=0',
            default => 'border="1"',
        };
    }

    /**
     * Campos disponíveis no aviso: chave => [rótulo, valor da linha (a reserva, o container ou o array do aviso)].
     *
     * @return array<string, array{0: string, 1: Closure(mixed): scalar|HtmlString|null}>
     */
    public static function catalog(Notice|Alert $notice): array
    {
        if (self::defaults($notice) === []) {
            return [];
        }

        if (($labels = self::arrayFields($notice)) !== []) {
            return collect($labels)->map(fn (string $label, string $key): array => [$label, fn (array $row) => $row[$key] ?? ''])->all();
        }

        $booking = fn (string $label, Closure $value): array => [$label, fn (Embarque|FinDemurrage $row) => $value($row instanceof FinDemurrage ? $row->embarque : $row)];
        $fields = [
            'reserva' => $booking('Reserva', fn (Embarque $b) => $b->booking),
            'cliente' => $booking('Cliente', fn (Embarque $b) => $b->cliente?->nome),
            'cliente_cnpj' => $booking('Cliente (CNPJ)', fn (Embarque $b) => $b->cliente ? "{$b->cliente->nome} ({$b->cliente->cnpj})" : ''),
            'invoice' => $booking('Invoice', fn (Embarque $b) => $b->invoice),
            'house_bl' => $booking('House BL', fn (Embarque $b) => $b->house_bl),
            'master_bl' => $booking('Master BL', fn (Embarque $b) => $b->master_bl),
            'importador' => $booking('Importador', fn (Embarque $b) => $b->importador?->nome),
            'agente' => $booking('Agente', fn (Embarque $b) => $b->agente?->nome),
            'armador' => $booking('Armador', fn (Embarque $b) => $b->armador?->nome ?: $b->ciaAerea?->name),
            'navio' => $booking('Navio', fn (Embarque $b) => $b->navio?->nome),
            'navio_final' => $booking('Navio Final', fn (Embarque $b) => ($b->navioDestino ?? $b->navio)?->nome),
            'porto_origem' => $booking('Porto de origem', fn (Embarque $b) => $b->portoOrigem?->nome),
            'porto_destino' => $booking('Porto de destino', fn (Embarque $b) => $b->portoDestino?->nome),
            'incoterm' => $booking('Incoterm', fn (Embarque $b) => $b->incotermName()),
            'etd' => $booking('ETD', fn (Embarque $b) => self::date($b->saida_prevista)),
            'eta' => $booking('ETA', fn (Embarque $b) => self::date($b->chegada_prevista)),
            'chegada_texto' => $booking('Chegada prevista', fn (Embarque $b) => 'Chegada prevista para '.self::date($b->chegada_prevista)),
            'ultimo_tracking' => $booking('Último Tracking', fn (Embarque $b) => self::date($b->ultimo_tracking_em)),
            'saida_efetiva' => $booking('Saída Efetiva', fn (Embarque $b) => self::date($b->saida_efetiva)),
            'chegada_efetiva' => $booking('Chegada Efetiva', fn (Embarque $b) => self::date($b->chegada_efetiva)),
            'deadline_draft' => $booking('Deadline Draft Armador', fn (Embarque $b) => filled($b->deadline_draft_armador) && ! str_starts_with($b->deadline_draft_armador, '0000') ? date('d/m/Y H:i', strtotime($b->deadline_draft_armador)) : ''),
            'confirmacao' => $booking('Confirmação', fn (Embarque $b) => [0 => 'NÃO', 1 => 'SIM'][$b->controle_confirmacao] ?? ''),
            'free_time' => $booking('Free Time', fn (Embarque $b) => (int) $b->free_time),
            'exportador' => $booking('Exportador', fn (Embarque $b) => $b->exportador?->nome),
            'de' => $booking('DE', fn (Embarque $b) => $b->de),
            'cliente_de' => $booking('Cliente (DE)', fn (Embarque $b) => "{$b->cliente?->nome} ({$b->de})"),
            'deadline_carga' => $booking('Deadline de carga do armador', fn (Embarque $b) => self::date($b->deadline_carga_armador)),
            'deadline_carta_temperatura' => $booking('Dead line da carta de temperatura', fn (Embarque $b) => self::date($b->dead_line_carta_temperatura)),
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
    public static function isContainerNotice(Notice|Alert $notice): bool
    {
        return in_array($notice, [Notice::DemurrageOverdue, Notice::DemurrageSellers, Notice::FreehandOverdue, Notice::FreehandSellers, Notice::FreeTimeHalfUsed], true);
    }

    /**
     * As colunas do aviso: as salvas na tela ou, sem elas, as padrão; o título em branco vale o do catálogo.
     *
     * @return list<array{field: string, title: string}>
     */
    public static function columns(Notice|Alert $notice): array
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
