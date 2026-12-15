<?php

namespace App\Enums;

use App\Enums\Concerns\StoresNoticeSetting;

/**
 * Avisos automáticos por e-mail (módulo cron do legado) com destinatários fixos. O padrão de cada um é o que o legado tinha
 * no código; a tela Configurações > Avisos por e-mail grava a troca em notice_settings.
 */
enum Notice: string
{
    use StoresNoticeSetting;

    case OpenCharges = 'cobranca:aviso-aberta';
    case OpenImportCharges = 'cobranca:aviso-aberta-impo';
    case HapagPending = 'cobranca:aviso-hapag';
    case OpenChargesReport = 'cobranca:relatorio-aberta';
    case ReleaseList = 'cobranca:relacao-liberacao';
    case PendingTakers = 'cobranca:aviso-pendencia-tomador';
    case ExpenseDue = 'cobranca:aviso-vencimento-despesa';
    case ExpenseReviewImport = 'despesas:aviso-revisao-importacao';
    case ExpenseReviewExport = 'despesas:aviso-revisao-exportacao';
    case UnreviewedExpenses = 'despesas:aviso-sem-revisao';
    case BookingsWithoutNote = 'despesas:aviso-sem-nota-anexada';
    case MblRelease = 'cobranca:aviso-liberacao-mbl';
    case ExchangeDeadline = 'financeiro:aviso-limite-cambio';
    case PriorityArrivals = 'financeiro:aviso-embarques-prioritarios';
    case Provisioning = 'financeiro:provisionamento-semanal';
    case OpenCommissions = 'comissoes:aviso-abertas';
    case OverdueNotes = 'notas-agentes:aviso-atrasadas';
    case NotesMonthlyReport = 'notas:relatorio-status-mensal';
    case ImportWithoutNotes = 'notas:relatorio-impo-sem-notas';
    case ReadyToSendToAgent = 'controle-pa:aviso-envio-agente';
    case ReadyToSendToCarrier = 'controle-pa:aviso-envio-armador';
    case PendingReceipt = 'controle-pa:aviso-pendencia-confirmacao';
    case PendingPayment = 'controle-pa:aviso-pendencia-pagamento';
    case ConfirmedWithoutInvoice = 'controle-pa:aviso-embarques-confirmados';
    case AmsMissingUs = 'ams:aviso-eua';
    case AmsMissingMexico = 'ams:aviso-mexico';
    case AmsPendingAfrica = 'ams:aviso-africa';
    case AmsPendingUae = 'ams:aviso-uae';
    case AmsReminderAfrica = 'ams:lembrete-africa';
    case AmsReminderUae = 'ams:lembrete-uae';
    case AgentFreightInvoice = 'importacao:aviso-invoice-agente';
    case DemurrageOverdue = 'demurrage:aviso-sem-devolucao';
    case DemurrageSellers = 'demurrage:aviso-vendedores';
    case FreeTimeHalfUsed = 'demurrage:aviso-free-time-metade';
    case DemurrageList = 'demurrage:relacao-sem-devolucao';
    case DemurrageClients = 'demurrage:aviso-clientes';
    case FreeTimeEnding = 'demurrage:aviso-free-time-clientes';
    case FreehandOverdue = 'demurrage:aviso-free-hand';
    case FreehandSellers = 'demurrage:aviso-free-hand-vendedores';
    case ImoDocuments = 'importacao:aviso-carga-perigosa';
    case ImoCarrierControl = 'importacao:aviso-imo-armador';
    case CarrierWithoutImoFiles = 'importacao:aviso-armador-sem-imo';
    case CarriersWithoutImoFiles = 'importacao:relacao-armadores-sem-imo';
    case LclPending = 'importacao:aviso-lcl';
    case FreeHandPending = 'importacao:aviso-pendencia-free-hand';
    case ReleasePending = 'importacao:aviso-liberacao-embarque';
    case UnconfirmedDepartures = 'importacao:aviso-embarques-nao-confirmados';
    case OriginDocsPending = 'importacao:aviso-envio-docs-origem';
    case CarrierConfirmations = 'exportacao:aviso-confirmacao-armadores';
    case StaleExportBookings = 'exportacao:aviso-atualizar-reserva';
    case StaleImportBookings = 'importacao:aviso-atualizar-reserva';
    case PendingArrival = 'importacao:aviso-eta';
    case DeparturesHsudMaersk = 'exportacao:aviso-etd-hsud-maersk';
    case DeparturesHapag = 'exportacao:aviso-etd-hapag';
    case CargoReady = 'importacao:aviso-carga-pronta';
    case DirectBlWithoutMbl = 'exportacao:aviso-bl-direto-sem-mbl';
    case MblApprovalPending = 'importacao:relacao-aprovacao-mbl';
    case DailyExportReport = 'relatorios:reservas-exportacao';
    case DailyImportReport = 'relatorios:reservas-importacao';
    case CommercialFollowUpExport = 'relatorios:follow-up-comercial-exportacao';
    case CommercialFollowUpImport = 'relatorios:follow-up-comercial-importacao';
    case SpecialInstructionsReport = 'relatorios:instrucao-especial';
    case BookingRemarksReport = 'relatorios:observacoes-embarque';
    case WithoutPreAdviseReport = 'relatorios:sem-pre-aviso';
    case VesselSchedule = 'relatorios:programacao-navios';
    case VesselsByPort = 'relatorios:navios-por-porto';
    case ExportExpenseChanges = 'relatorios:alteracoes-exportacao';
    case ClientReportAgro = 'relatorios:cliente-agro';
    case ClientReportBenoit = 'relatorios:cliente-benoit';
    case ClientReportCenterlux = 'relatorios:cliente-centerlux';
    case ClientReportFcc = 'relatorios:cliente-fcc';
    case ClientReportKilling = 'relatorios:cliente-killing';
    case ClientReportSoprano = 'relatorios:cliente-soprano';
    case ClientReportSopranoDiscount = 'relatorios:cliente-soprano-desconto';
    case BenoitMonthlyReport = 'relatorios:benoit-embarques-confirmados';
    case BenoitWeeklyReport = 'relatorios:benoit-embarques-previstos';
    case OderichArrivalsReport = 'relatorios:oderich-chegadas';
    case ClientShipmentMap = 'relatorios:mapa-reservas-clientes';
    case BeeShipmentReport = 'relatorios:bee-shipment-report';
    case ClientShipmentReport = 'relatorios:envio-reservas-cliente';
    case ImportDocuments = 'importacao:envio-documentos';
    case CnpjReviews = 'cadastro:aviso-consulta-cnpj';
    case BlockedUsers = 'cadastro:aviso-usuarios-bloqueados';
    case NewAgents = 'agentes:relacao-cadastrados';
    case ClientRestrictions = 'cadastro:relatorio-clientes-restricoes';
    case NoInsurance = 'importacao:aviso-embarques-sem-seguro';
    case MissingPolicy = 'exportacao:aviso-reservas-sem-apolice';
    case InsuranceWithoutValues = 'importacao:aviso-seguros-sem-valores';
    case MercanteMissing = 'importacao:aviso-ce-mercante';
    case MercanteValidity = 'importacao:aviso-validade-mercante';
    case DesiredEtaMismatch = 'importacao:aviso-eta-desejado';
    case BrokerWithoutContact = 'importacao:aviso-despachante-sem-contato';
    case OriginalBlReminder = 'importacao:lembrete-bl-original';
    case DraftDeadline = 'exportacao:aviso-deadline-draft';
    case DraftReadiness = 'exportacao:aviso-prontidao-draft';
    case TemperatureLetterDeadline = 'exportacao:aviso-deadline-carta-temperatura';
    case ReeferDivergence = 'exportacao:aviso-temperatura-reefer';

    /** Dias da semana de 0 (domingo) a 6 (sábado). */
    private const EVERY_DAY = [0, 1, 2, 3, 4, 5, 6];

    private const FINANCE = 'financeiro@dmflog.com.br';

    private const IT = 'it@dmflog.com.br';

    private const BILLING = 'cobranca@dmflog.com.br';

    private const DRAFT = 'draft@dmflog.com.br';

    private const MARCIA = 'marcia@dmflog.com.br';

    private const EXPORT_TEAM = 'exportacao@dmflog.com.br';

    private const IMPORT_TEAM = 'importacao@dmflog.com.br';

    private const IT_CALLS = 'chamado@dmflog.com.br';

    private const TRACKING = 'tracking@dmflog.com.br';

    private const TRACKING_IMPORT = 'trackingimp@dmflog.com.br';

    /** @return array{label: string, weekdays: list<int>|null, fixed_days?: string, time: string, to: list<string>|null, cc: list<string>} to null: contatos da própria reserva; weekdays null: dia fixo (fixed_days) */
    private function definition(): array
    {
        $daily = ['weekdays' => self::EVERY_DAY, 'time' => '08:00'];
        $controlePa = [...$daily, 'to' => [self::FINANCE], 'cc' => []];

        return match ($this) {
            self::OpenCharges => ['label' => 'Clientes: cobranças em aberto há 7 dias ou mais (Para: contatos de cobrança da reserva)', ...$daily, 'to' => null, 'cc' => [self::BILLING]],
            self::OpenImportCharges => ['label' => 'Cobranças de importação em aberto há 7 dias', ...$daily, 'to' => [self::FINANCE], 'cc' => []],
            self::HapagPending => ['label' => 'Exportações Hapag pendentes de cobrança', ...$daily, 'to' => [self::FINANCE, self::IT], 'cc' => []],
            self::OpenChargesReport => ['label' => 'Relatório interno das cobranças em aberto', ...$daily, 'to' => [self::BILLING, 'chamado@dmflog.com.br'], 'cc' => []],
            self::ReleaseList => ['label' => 'Reservas autorizadas para liberação de BL', 'weekdays' => self::EVERY_DAY, 'time' => '18:00', 'to' => [self::FINANCE, 'diego@dmflog.com.br', 'docexp@dmflog.com.br'], 'cc' => [self::IT]],
            self::PendingTakers => ['label' => 'Tomadores com pendência de cadastro', 'weekdays' => [1, 2, 3, 4, 5], 'time' => '08:00', 'to' => ['chamado@dmflog.com.br'], 'cc' => []],
            self::ExpenseDue => ['label' => 'Vencimento de despesas em 3 dias', ...$daily, 'to' => [self::FINANCE, self::IT], 'cc' => []],
            self::ExpenseReviewImport => ['label' => 'Revisão das despesas lançadas hoje (importação)', 'weekdays' => self::EVERY_DAY, 'time' => '18:00', 'to' => [self::BILLING, 'imp2@dmflog.com.br', 'imp3@dmflog.com.br', 'imp4@dmflog.com.br', 'imp5@dmflog.com.br'], 'cc' => []],
            self::ExpenseReviewExport => ['label' => 'Revisão das despesas lançadas hoje (exportação)', 'weekdays' => self::EVERY_DAY, 'time' => '18:00', 'to' => [self::BILLING, 'douglas@dmflog.com.br'], 'cc' => []],
            self::UnreviewedExpenses => ['label' => 'Importações sem revisão de despesas, chegada em até 3 dias', ...$daily, 'to' => ['imp2@dmflog.com.br', 'imp3@dmflog.com.br', 'imp4@dmflog.com.br', 'imp5@dmflog.com.br', self::FINANCE], 'cc' => []],
            self::BookingsWithoutNote => ['label' => 'Importações marítimas com despesas revisadas e sem Credit/Debit Note anexada (ETA de 2026 em diante)', ...$daily, 'to' => ['suporte1@dmflog.com.br'], 'cc' => []],
            self::MblRelease => ['label' => 'Agentes: frete a receber e chegada em até 5 dias (Para: contatos da reserva)', ...$daily, 'to' => null, 'cc' => [self::FINANCE]],
            self::ExchangeDeadline => ['label' => 'Prazo de envio de câmbio dos agentes', ...$daily, 'to' => [self::FINANCE], 'cc' => []],
            self::PriorityArrivals => ['label' => 'Embarques prioritários com chegada próxima', ...$daily, 'to' => [self::FINANCE], 'cc' => []],
            self::Provisioning => ['label' => 'Provisionamento semanal de receitas e despesas', 'weekdays' => [1], 'time' => '08:00', 'to' => [self::MARCIA, self::IT], 'cc' => []],
            self::OpenCommissions => ['label' => 'Comissões de embarque em aberto', ...$daily, 'to' => ['financeiro5@dmflog.com.br', self::MARCIA], 'cc' => []],
            self::OverdueNotes => ['label' => 'Notas de agentes emitidas há mais de 30 dias', ...$daily, 'to' => [self::MARCIA, self::FINANCE, 'chamado@dmflog.com.br'], 'cc' => []],
            self::NotesMonthlyReport => ['label' => 'Relatório mensal do controle de notas', 'weekdays' => null, 'fixed_days' => 'Dia 1º', 'time' => '08:00', 'to' => [self::MARCIA], 'cc' => []],
            self::ImportWithoutNotes => ['label' => 'Importações confirmadas no mês sem nota de débito/crédito', 'weekdays' => null, 'fixed_days' => 'Último dia do mês', 'time' => '08:00', 'to' => [self::IT, self::FINANCE], 'cc' => []],
            self::ReadyToSendToAgent => ['label' => 'Freight Invoices prontas para envio ao agente', ...$controlePa],
            self::ReadyToSendToCarrier => ['label' => 'Freight Invoices prontas para envio ao armador', ...$controlePa],
            self::PendingReceipt => ['label' => 'Pagamentos ao armador sem recibo', ...$controlePa],
            self::PendingPayment => ['label' => 'Freight Invoices do armador sem pagamento', ...$controlePa],
            self::ConfirmedWithoutInvoice => ['label' => 'Embarques confirmados sem Freight Invoice', ...$controlePa],
            self::AmsMissingUs => ['label' => 'avisoAms', ...$daily, 'to' => [self::DRAFT], 'cc' => []],
            self::AmsMissingMexico => ['label' => 'avisoAmsMexico', ...$daily, 'to' => [self::DRAFT], 'cc' => []],
            self::AmsPendingAfrica => ['label' => 'avisoAmsAfrica', ...$daily, 'to' => [self::DRAFT], 'cc' => []],
            self::AmsPendingUae => ['label' => 'avisoAmsUae', ...$daily, 'to' => [self::DRAFT], 'cc' => []],
            self::AmsReminderAfrica => ['label' => 'enviaReminderAmsAfrica', ...$daily, 'to' => null, 'cc' => [self::DRAFT]],
            self::AmsReminderUae => ['label' => 'enviaReminderAmsUae', ...$daily, 'to' => null, 'cc' => [self::DRAFT]],
            self::DemurrageOverdue => ['label' => 'Containers sem data de devolução há mais de 20 dias', ...$daily, 'to' => ['fz@dmflog.com.br', 'diego@dmflog.com.br', self::FINANCE, self::TRACKING_IMPORT], 'cc' => []],
            self::DemurrageSellers => ['label' => 'Vendedores: containers sem devolução há mais de 20 dias, a cada 5 dias (Para: o vendedor)', ...$daily, 'to' => null, 'cc' => []],
            self::FreeTimeHalfUsed => ['label' => 'Embarques com 50% ou mais do free time utilizado', ...$daily, 'to' => ['diego@dmflog.com.br', self::TRACKING], 'cc' => []],
            self::DemurrageList => ['label' => 'Relação de equipamentos sem guia de devolução', ...$daily, 'to' => ['suporte@dmflog.com.br'], 'cc' => []],
            self::DemurrageClients => ['label' => 'Clientes: equipamentos sem guia de devolução (Para: contatos de demurrage da reserva; a cópia vai oculta)', ...$daily, 'to' => null, 'cc' => [self::TRACKING]],
            self::FreeTimeEnding => ['label' => 'Clientes: free time prestes a expirar, 15, 10 e 5 dias antes (Para: contatos de demurrage da reserva; a cópia vai oculta)', ...$daily, 'to' => null, 'cc' => [self::TRACKING_IMPORT]],
            self::FreehandOverdue => ['label' => 'Containers free hand sem data de devolução há mais de 20 dias', ...$daily, 'to' => [self::IMPORT_TEAM, self::MARCIA, self::TRACKING_IMPORT], 'cc' => []],
            self::FreehandSellers => ['label' => 'Vendedores: containers free hand sem devolução há mais de 20 dias (Para: o vendedor)', ...$daily, 'to' => null, 'cc' => []],
            self::ImoDocuments => ['label' => 'Clientes: aviso de carga perigosa com as instruções do armador, chegada em até 15 dias (Para: contatos de rastreamento da reserva; a cópia vai junto)', ...$daily, 'to' => null, 'cc' => ['docimportacao@dmflog.com.br']],
            self::ImoCarrierControl => ['label' => 'Controle da documentação IMO enviada ao armador e ainda sem confirmação', ...$daily, 'to' => ['docimportacao@dmflog.com.br'], 'cc' => []],
            self::CarrierWithoutImoFiles => ['label' => 'Armadores sem instrução ou arquivos IMO, reservas cadastradas hoje', ...$daily, 'to' => [self::IT_CALLS], 'cc' => []],
            self::CarriersWithoutImoFiles => ['label' => 'Armadores com reservas IMO e sem documentos de carga perigosa', ...$daily, 'to' => ['docimportacao@dmflog.com.br'], 'cc' => []],
            self::LclPending => ['label' => 'Embarques LCL sem chegada confirmada', ...$daily, 'to' => [self::TRACKING, 'diego@dmflog.com.br'], 'cc' => []],
            self::FreeHandPending => ['label' => 'Pendências de free hand com ETA em até 14 dias', ...$daily, 'to' => ['imp2@dmflog.com.br', 'imp3@dmflog.com.br', 'imp5@dmflog.com.br'], 'cc' => []],
            self::ReleasePending => ['label' => 'Pendências de liberação de embarque, chegada em até 14 dias', ...$daily, 'to' => [self::IMPORT_TEAM], 'cc' => []],
            self::UnconfirmedDepartures => ['label' => 'Importações marítimas com ETD vencido e sem confirmação de saída', ...$daily, 'to' => [self::IMPORT_TEAM, 'docimportacao@dmflog.com.br'], 'cc' => []],
            self::OriginDocsPending => ['label' => 'Liberação do HBL original ao exportador pendente, chegada em até 14 dias', ...$daily, 'to' => [self::IMPORT_TEAM], 'cc' => []],
            self::CarrierConfirmations => ['label' => 'Exportações CMA-CGM/MSC (saída há 10 dias) e ZIM (saída há 4 dias), ao financeiro', ...$daily, 'to' => [self::FINANCE], 'cc' => []],
            self::StaleExportBookings => ['label' => 'Exportações em andamento há 3 dias ou mais sem atualização de rastreamento', ...$daily, 'to' => [self::EXPORT_TEAM, self::TRACKING_IMPORT, 'diego@dmflog.com.br', 'docimp3@dmflog.com.br'], 'cc' => []],
            self::StaleImportBookings => ['label' => 'Importações marítimas em andamento há 7 dias ou mais sem atualização de rastreamento', ...$daily, 'to' => ['diego@dmflog.com.br', self::TRACKING_IMPORT, 'docimp3@dmflog.com.br'], 'cc' => []],
            self::PendingArrival => ['label' => 'Importações marítimas sem chegada confirmada, ETA em até 3 dias', ...$daily, 'to' => ['diego@dmflog.com.br', self::TRACKING], 'cc' => []],
            self::DeparturesHsudMaersk => ['label' => 'Exportações HSUD e Maersk com ETD em até 10 dias', ...$daily, 'to' => [self::EXPORT_TEAM], 'cc' => []],
            self::DeparturesHapag => ['label' => 'Exportações Hapag Lloyd com ETD em até 20 dias', ...$daily, 'to' => [self::EXPORT_TEAM], 'cc' => []],
            self::CargoReady => ['label' => 'Importações com previsão de carga pronta em 2 e 15 dias', ...$daily, 'to' => [self::IMPORT_TEAM], 'cc' => []],
            self::DailyExportReport => ['label' => 'Relatório diário de reservas de exportação cadastradas hoje (marítimo, aéreo e cancelados)', ...$daily, 'to' => [self::EXPORT_TEAM, 'mgt@dmflog.com.br', 'it@dmflog.com.br'], 'cc' => []],
            self::DailyImportReport => ['label' => 'Relatório diário de reservas de importação cadastradas hoje (marítimo, aéreo, seguro e cancelados)', ...$daily, 'to' => [self::IMPORT_TEAM, 'mgt@dmflog.com.br', 'it@dmflog.com.br'], 'cc' => []],
            self::CommercialFollowUpExport => ['label' => 'Follow ups comerciais de exportação ainda não relatados', 'weekdays' => self::EVERY_DAY, 'time' => '18:00', 'to' => ['fabiano@dmflog.com.br', 'fernando@dmflog.com.br', self::EXPORT_TEAM], 'cc' => []],
            self::CommercialFollowUpImport => ['label' => 'Follow ups comerciais de importação ainda não relatados', 'weekdays' => self::EVERY_DAY, 'time' => '18:00', 'to' => ['fabiano@dmflog.com.br', 'fernando@dmflog.com.br', self::IMPORT_TEAM], 'cc' => []],
            self::SpecialInstructionsReport => ['label' => 'Exportações com instrução especial e sem saída confirmada', ...$daily, 'to' => [self::EXPORT_TEAM, 'trackingexp@dmflog.com.br', self::TRACKING_IMPORT], 'cc' => []],
            self::BookingRemarksReport => ['label' => 'Observações de embarque lançadas hoje (só sai se houve alguma)', 'weekdays' => self::EVERY_DAY, 'time' => '18:00', 'to' => [self::MARCIA], 'cc' => []],
            self::WithoutPreAdviseReport => ['label' => 'Exportações marítimas sem pré-aviso, saída há 5 dias ou mais (mesma lista da tela Exceções Pré-Alerta)', ...$daily, 'to' => [self::DRAFT], 'cc' => []],
            self::VesselSchedule => ['label' => 'Programação de navios: exportações marítimas sem saída confirmada, ETD nos últimos 120 dias', ...$daily, 'to' => [self::EXPORT_TEAM, self::TRACKING, self::DRAFT], 'cc' => []],
            self::VesselsByPort => ['label' => 'Navios e bookings com deadline de draft do armador nos próximos 14 dias, um e-mail por porto de origem', ...$daily, 'to' => [self::DRAFT, self::IT_CALLS], 'cc' => []],
            self::ExportExpenseChanges => ['label' => 'Despesas de exportação lançadas ou alteradas depois da confirmação de saída', ...$daily, 'to' => [self::IT, 'douglas@dmflog.com.br'], 'cc' => []],
            self::ClientReportAgro => ['label' => 'Reservas embarcadas da Agro International no mês anterior e o desconto por container', 'weekdays' => null, 'fixed_days' => 'Dia 1º', 'time' => '08:00', 'to' => [self::IT, self::MARCIA], 'cc' => []],
            self::ClientReportBenoit => ['label' => 'Reservas pagas pela Benoit no mês anterior (cobranças normais, marítimo)', 'weekdays' => null, 'fixed_days' => 'Dia 1º', 'time' => '08:00', 'to' => [self::IT, self::MARCIA], 'cc' => []],
            self::ClientReportCenterlux => ['label' => 'Importações marítimas embarcadas da Centerlux nos 3 meses anteriores e o desconto por container', 'weekdays' => null, 'fixed_days' => 'Dia 1º de mar, jun, set e dez', 'time' => '08:00', 'to' => [self::IT, self::MARCIA], 'cc' => []],
            self::ClientReportFcc => ['label' => 'Importações embarcadas da FCC no mês anterior e o desconto por container', 'weekdays' => null, 'fixed_days' => 'Dia 1º', 'time' => '08:00', 'to' => [self::IT, self::MARCIA], 'cc' => []],
            self::ClientReportKilling => ['label' => 'Importações marítimas embarcadas da Killing (6 empresas) no mês anterior e o desconto por container', 'weekdays' => null, 'fixed_days' => 'Dia 1º', 'time' => '08:00', 'to' => [self::IT, self::MARCIA], 'cc' => []],
            self::ClientReportSoprano => ['label' => 'Cobranças da Soprano pagas no mês anterior, com PTAX', 'weekdays' => null, 'fixed_days' => 'Dia 1º', 'time' => '08:00', 'to' => [self::IT, self::MARCIA], 'cc' => []],
            self::ClientReportSopranoDiscount => ['label' => 'Importações marítimas embarcadas da Soprano nos 3 meses anteriores e o desconto por container', 'weekdays' => null, 'fixed_days' => 'Dia 1º de jan, abr, jul e out', 'time' => '08:00', 'to' => [self::IT, self::MARCIA], 'cc' => []],
            self::BenoitMonthlyReport => ['label' => 'Benoit: embarques confirmados no mês anterior (ao cliente, Impo e Financeiro)', 'weekdays' => null, 'fixed_days' => 'Dia 1º', 'time' => '08:00', 'to' => ['jaqueline.almeida@benoit.com.br', self::IMPORT_TEAM, self::FINANCE], 'cc' => []],
            self::BenoitWeeklyReport => ['label' => 'Benoit: embarques previstos para sair entre 6 e 13 dias', 'weekdays' => [1], 'time' => '08:00', 'to' => [self::IMPORT_TEAM], 'cc' => []],
            self::OderichArrivalsReport => ['label' => 'Oderich: importações com chegada prevista em até 10 dias e sem chegada efetiva', ...$daily, 'to' => ['diego@dmflog.com.br', self::TRACKING], 'cc' => []],
            self::ClientShipmentMap => ['label' => 'Mapa de Reservas (PDF) aos contatos de importação dos clientes com embarque a caminho ou em terra sujeito a demurrage', ...$daily, 'to' => [], 'cc' => []],
            self::BeeShipmentReport => ['label' => 'BEE Logistics: Shipment Report (PDF) das exportações marítimas abertas, à equipe da BEE', 'weekdays' => [1], 'time' => '08:00', 'to' => ['Pony.vnsgn@beelogistics.com', 'Bonnie.vnsgn@beelogistics.com', 'Mary.vnsgn@beelogistics.com'], 'cc' => []],
            self::ClientShipmentReport => ['label' => 'Relatório de reservas aos clientes, no dia e na hora da tela Envio de Relatórios', ...$daily, 'to' => [], 'cc' => []],
            self::ImportDocuments => ['label' => 'Documentos da importação (frete de compra, cotação e billing) à equipe, uma vez por reserva', ...$daily, 'to' => ['imp2@dmflog.com.br', 'imp3@dmflog.com.br', 'imp4@dmflog.com.br', 'imp5@dmflog.com.br'], 'cc' => []],
            self::CnpjReviews => ['label' => 'Consultas de CNPJ vencidas ou vencendo em até 15 dias', ...$daily, 'to' => [self::IT_CALLS], 'cc' => []],
            self::BlockedUsers => ['label' => 'Usuários ativos bloqueados por tentativas de senha', ...$daily, 'to' => [self::IT_CALLS], 'cc' => []],
            self::NewAgents => ['label' => 'Agentes cadastrados no dia', ...$daily, 'to' => ['fz@dmflog.com.br', 'diego@dmflog.com.br', self::MARCIA], 'cc' => []],
            self::ClientRestrictions => ['label' => 'Clientes com restrição parcial ou total', ...$daily, 'to' => ['mgt@dmflog.com.br'], 'cc' => []],
            self::NoInsurance => ['label' => 'Importações com booking programado enviado na semana e seguro não contratado', ...$daily, 'to' => [self::IMPORT_TEAM], 'cc' => []],
            self::MissingPolicy => ['label' => 'Exportações com despesa de seguro e deadline de draft hoje, sem apólice cadastrada', ...$daily, 'to' => [self::EXPORT_TEAM], 'cc' => []],
            self::InsuranceWithoutValues => ['label' => 'Reservas de seguro sem valores, com a reserva marítima saindo em até 7 dias', ...$daily, 'to' => ['imp2@dmflog.com.br', 'imp3@dmflog.com.br', 'imp4@dmflog.com.br', 'imp5@dmflog.com.br'], 'cc' => []],
            self::MercanteMissing => ['label' => 'Importações marítimas com chegada em até 10 dias e sem CE Mercante, por despachante', ...$daily, 'to' => ['docimportacao@dmflog.com.br'], 'cc' => []],
            self::MercanteValidity => ['label' => 'Registro no Mercante de agentes expirando em até 60 dias', ...$daily, 'to' => ['docimportacao@dmflog.com.br'], 'cc' => []],
            self::DesiredEtaMismatch => ['label' => 'Embarques com ETA previsto 4 dias ou mais após o ETA desejado', ...$daily, 'to' => [self::IMPORT_TEAM], 'cc' => []],
            self::BrokerWithoutContact => ['label' => 'Despachantes sem dados de contato em reservas de importação cadastradas hoje', ...$daily, 'to' => ['imp2@dmflog.com.br', 'imp3@dmflog.com.br', 'imp4@dmflog.com.br', 'imp5@dmflog.com.br', 'diego@dmflog.com.br'], 'cc' => []],
            self::MblApprovalPending => ['label' => 'Importações com MBL anexado e pendente de aprovação', ...$daily, 'to' => ['imp2@dmflog.com.br', 'imp3@dmflog.com.br', 'imp4@dmflog.com.br', 'imp5@dmflog.com.br'], 'cc' => []],
            self::DirectBlWithoutMbl => ['label' => 'Exportações com BL direto e saída confirmada sem MBL salvo', ...$daily, 'to' => [self::DRAFT], 'cc' => []],
            self::OriginalBlReminder => ['label' => 'Clientes: lembrete do BL original, chegada em 15 dias (Para: contatos de rastreamento da reserva; a cópia vai oculta)', ...$daily, 'to' => null, 'cc' => ['confirmacao@dmflog.com.br']],
            self::DraftDeadline => ['label' => 'Deadline de draft do armador em até 5 dias', ...$daily, 'to' => [self::DRAFT, self::EXPORT_TEAM, self::TRACKING_IMPORT], 'cc' => []],
            self::DraftReadiness => ['label' => 'Prontidão de draft vencendo hoje, sem HBL', ...$daily, 'to' => [self::DRAFT], 'cc' => []],
            self::TemperatureLetterDeadline => ['label' => 'Deadline da carta de temperatura', ...$daily, 'to' => [self::EXPORT_TEAM], 'cc' => []],
            self::ReeferDivergence => ['label' => 'Temperatura reefer divergente entre a reserva e o BL', ...$daily, 'to' => [self::EXPORT_TEAM, self::DRAFT], 'cc' => []],
            self::AgentFreightInvoice => ['label' => 'Agentes de origem: pedido da freight invoice (Para: contatos do agente; a cópia só vai do 4º envio em diante)', ...$daily, 'to' => null, 'cc' => ['importacao@dmflog.com.br']],
        };
    }

    public function label(): string
    {
        return $this->definition()['label'];
    }

    /** Dias em que o aviso roda ("Diário", "Dias úteis", "Seg, Qua"...); o horário é o de time(). */
    public function days(): string
    {
        $weekdays = $this->weekdays();

        return $weekdays === null ? $this->definition()['fixed_days'] : self::weekdaysLabel($weekdays);
    }

    protected function defaultWeekdays(): ?array
    {
        return $this->definition()['weekdays'];
    }

    protected function defaultTime(): string
    {
        return $this->definition()['time'];
    }

    /** Os endereços de copies() vão em cópia oculta (o cliente não vê). */
    public function copiesAreBlind(): bool
    {
        return in_array($this, [self::OpenCharges, self::DemurrageClients, self::FreeTimeEnding, self::OriginalBlReminder], true);
    }

    public function hasFixedRecipients(): bool
    {
        return $this->definition()['to'] !== null;
    }

    /** @return list<string> */
    public function recipients(): array
    {
        return $this->setting()?->recipients ?: ($this->definition()['to'] ?? []);
    }

    /** @return list<string> */
    public function copies(): array
    {
        return $this->setting()?->cc ?? $this->definition()['cc'];
    }
}
