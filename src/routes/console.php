<?php

use App\Actions\AccountingCovers\GenerateCoverSummaries;
use App\Actions\AccountingCovers\RefreshCoverSummaries;
use App\Actions\AgentNotes\OverdueNotesNotice;
use App\Actions\Booking\Ams\AmsNotices;
use App\Actions\Booking\BookingsWithoutNoteNotice;
use App\Actions\Booking\ExpenseReviewNotice;
use App\Actions\Booking\FreightInvoice\RequestAgentInvoice;
use App\Actions\Booking\Notices\DocumentNotices;
use App\Actions\Booking\Notices\ImoNotices;
use App\Actions\Booking\Notices\ImportDocumentsNotice;
use App\Actions\Booking\Notices\InsuranceNotices;
use App\Actions\Booking\Notices\RegistrationNotices;
use App\Actions\Booking\Notices\ReleaseNotices;
use App\Actions\Booking\Notices\ScheduleNotices;
use App\Actions\Booking\Notices\ShipmentNotices;
use App\Actions\Booking\Notices\StaleTrackingNotices;
use App\Actions\Booking\UnreviewedExpensesNotice;
use App\Actions\Cobranca\Generation\GenerateAllCharges;
use App\Actions\Cobranca\Notices\HapagPendingNotice;
use App\Actions\Cobranca\Notices\MblReleaseNotice;
use App\Actions\Cobranca\Notices\OpenChargeReminders;
use App\Actions\Cobranca\Notices\OpenChargesReport;
use App\Actions\Cobranca\Notices\OpenImportChargesNotice;
use App\Actions\Cobranca\Notices\PendingTakersNotice;
use App\Actions\Cobranca\Notices\ReleaseList;
use App\Actions\Comissoes\OpenCommissionsNotice;
use App\Actions\Companies\Notices\CompanyNotices;
use App\Actions\ContainerTimes\Notices\DemurrageNotices;
use App\Actions\ControlePa\ControlePaNotices;
use App\Actions\Expenses\ExpenseDueNotice;
use App\Actions\Financeiro\ExchangeDeadlineNotice;
use App\Actions\Financeiro\ImportWithoutNotesReport;
use App\Actions\Financeiro\NotesControlMonthlyReport;
use App\Actions\Financeiro\PriorityArrivalsNotice;
use App\Actions\Financeiro\ProvisioningNotice;
use App\Actions\PaymentOrders\Generation\GeneratePaymentOrders;
use App\Actions\PaymentOrders\Other\GenerateOtherPaymentOrders;
use App\Actions\Reports\BeeShipmentReport;
use App\Actions\Reports\ClientBookingReports;
use App\Actions\Reports\ClientShipmentMap;
use App\Actions\Reports\ClientShipmentReport;
use App\Actions\Reports\ClientVolumeReports;
use App\Actions\Reports\CommercialFollowUpReport;
use App\Actions\Reports\DailyBookingReport;
use App\Actions\Reports\ExportBookingReports;
use App\Actions\Reports\ExportExpenseChangesReport;
use App\Actions\Reports\ExportVesselReports;
use App\Enums\Notice;
use App\Enums\Routine;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// o schedule:run só confere o horário de cada rotina quando chega a vez dela, depois das anteriores terem rodado: vale o minuto em que ele começou, senão quem espera na fila perde o dia
Event::listen(CommandStarting::class, function (CommandStarting $event): void {
    if ($event->command === 'schedule:run') {
        app()->instance('schedule.started_at', now());
    }
});

$scheduledMinute = fn (): string => (app()->bound('schedule.started_at') ? app('schedule.started_at') : now())->format('H:i');

// executeGeraCobranca (legado): gera as ICs de todas as reservas com despesas pendentes.
Artisan::command('cobranca:gerar', function () {
    try {
        $created = app(GenerateAllCharges::class)(null);
    } catch (DomainException $e) {
        $this->warn($e->getMessage());

        return 1;
    }

    $this->info($created ? "{$created} cobrança(s) gerada(s) com sucesso!" : 'Nenhuma cobrança gerada!');

    return 0;
})->purpose('Gera as Instruções de Cobrança das reservas com despesas pendentes');

// desligado até o cron do tracking parar de chamar cobranca/geraCobranca (COBRANCA_GERACAO_AUTOMATICA=true)
Schedule::command('cobranca:gerar')
    ->hourly()
    ->withoutOverlapping()
    ->when(fn () => (bool) config('services.cobranca.automatic_generation') && Routine::GenerateCharges->enabled() && Routine::GenerateCharges->runsToday());

// rotinas do módulo cron do legado: [comando, Action, descrição, método]; o horário vem de App\Enums\Notice::time() (tela Avisos por e-mail)
$notices = [
    ['relatorios:bee-shipment-report', BeeShipmentReport::class, 'BEE Logistics: Shipment Report em PDF das exportações marítimas abertas (enviaReservaBee)'],
    ['relatorios:mapa-reservas-clientes', ClientShipmentMap::class, 'Mapa de Reservas em PDF aos clientes com importação a caminho ou em terra (mapaEmbarquesClientes)'],
    ['relatorios:benoit-embarques-confirmados', ClientBookingReports::class, 'Benoit: embarques confirmados no mês anterior, no dia 1º (relatorioEmbarquesBenoit)', 'benoitMonthly'],
    ['relatorios:benoit-embarques-previstos', ClientBookingReports::class, 'Benoit: embarques previstos para sair entre 6 e 13 dias (relatorioSemanalEmbarquesBenoit)', 'benoitWeekly'],
    ['relatorios:oderich-chegadas', ClientBookingReports::class, 'Oderich: importações com chegada prevista em até 10 dias (embarquesSemChegadaOderich)', 'oderichArrivals'],
    ['relatorios:cliente-agro', ClientVolumeReports::class, 'Reservas embarcadas da Agro International no mês anterior e o desconto por container (reservasAgro)', 'agro'],
    ['relatorios:cliente-benoit', ClientVolumeReports::class, 'Reservas pagas pela Benoit no mês anterior (cobranças normais, marítimo) (reservasBenoit)', 'benoit'],
    ['relatorios:cliente-centerlux', ClientVolumeReports::class, 'Importações marítimas embarcadas da Centerlux nos 3 meses anteriores e o desconto por container (reservasCenterlux)', 'centerlux'],
    ['relatorios:cliente-fcc', ClientVolumeReports::class, 'Importações embarcadas da FCC no mês anterior e o desconto por container (reservasFcc)', 'fcc'],
    ['relatorios:cliente-killing', ClientVolumeReports::class, 'Importações marítimas embarcadas da Killing (6 empresas) no mês anterior e o desconto por container (reservasKilling)', 'killing'],
    ['relatorios:cliente-soprano', ClientVolumeReports::class, 'Cobranças da Soprano pagas no mês anterior, com PTAX (reservasSoprano)', 'soprano'],
    ['relatorios:cliente-soprano-desconto', ClientVolumeReports::class, 'Importações marítimas embarcadas da Soprano nos 3 meses anteriores e o desconto por container (reservasSopranoDesconto)', 'sopranoDiscount'],
    ['relatorios:programacao-navios', ExportVesselReports::class, 'Exportações marítimas sem saída confirmada, por navio (relatorioSaidaNavio)', 'schedule'],
    ['relatorios:navios-por-porto', ExportVesselReports::class, 'Navios com deadline de draft do armador em 14 dias, por porto (relatorioNavios)', 'byPort'],
    ['relatorios:alteracoes-exportacao', ExportExpenseChangesReport::class, 'Despesas de exportação alteradas depois da confirmação de saída (controleAlteracoesExpo)'],
    ['relatorios:instrucao-especial', ExportBookingReports::class, 'Exportações com instrução especial e sem saída confirmada (relatorioInstrucaoEspecialEmbarque)', 'specialInstructions'],
    ['relatorios:observacoes-embarque', ExportBookingReports::class, 'Observações de embarque lançadas hoje (relatorioObservacoesEmbarque)', 'remarks'],
    ['relatorios:sem-pre-aviso', ExportBookingReports::class, 'Exportações marítimas sem pré-aviso (relatorioPreAviso)', 'withoutPreAdvise'],
    ['relatorios:follow-up-comercial-exportacao', CommercialFollowUpReport::class, 'Follow ups comerciais de exportação ainda não relatados (enviaRelatorioFupComercialExportacao)', 'export'],
    ['relatorios:follow-up-comercial-importacao', CommercialFollowUpReport::class, 'Follow ups comerciais de importação ainda não relatados (enviaRelatorioFupComercialImportacao)', 'import'],
    ['cobranca:aviso-aberta', OpenChargeReminders::class, 'Avisa os clientes das cobranças em aberto há 7 dias ou mais (avisoCobrancaAberta)'],
    ['cobranca:aviso-aberta-impo', OpenImportChargesNotice::class, 'Avisa o financeiro das ICs de importação em aberto há 7 dias (avisoCobrancaAbertaImpo)'],
    ['cobranca:aviso-hapag', HapagPendingNotice::class, 'Avisa o financeiro das exportações Hapag pendentes de cobrança (avisoCobrancaHapag)'],
    ['cobranca:relatorio-aberta', OpenChargesReport::class, 'Relatório interno das cobranças em aberto há 7 dias ou mais (relatorioCobrancaAberta)'],
    ['cobranca:relacao-liberacao', ReleaseList::class, 'Relação de reservas autorizadas para liberação de BL (relacaoCobrancaReservaExpo)'],
    ['cobranca:aviso-pendencia-tomador', PendingTakersNotice::class, 'Avisa o chamado dos tomadores com pendência de cadastro nos próximos 5 dias (avisoPendenciaTomador)'],
    ['cobranca:aviso-vencimento-despesa', ExpenseDueNotice::class, 'Lembrete dos vencimentos de despesas em 3 dias (avisoVencimentoDespesa)'],
    ['despesas:aviso-revisao-importacao', ExpenseReviewNotice::class, 'Despesas de importação lançadas hoje com venda abaixo da compra ou sem cotação (verificaDespesas)', 'imports'],
    ['despesas:aviso-revisao-exportacao', ExpenseReviewNotice::class, 'Despesas de exportação lançadas hoje com venda abaixo da compra ou sem cotação (verificaDespesas)', 'exports'],
    ['despesas:aviso-sem-revisao', UnreviewedExpensesNotice::class, 'Importações marítimas sem revisão de despesas, chegada em até 3 dias (relacaoReservasSemRevisao)'],
    ['despesas:aviso-sem-nota-anexada', BookingsWithoutNoteNotice::class, 'Importações marítimas com despesas revisadas e sem Credit/Debit Note anexada (relacaoReservasSemNota)'],
    ['cobranca:aviso-liberacao-mbl', MblReleaseNotice::class, 'Avisa os agentes das exportações com frete a receber e chegada em até 5 dias (avisoAgenteFaltaPagamento)'],
    ['financeiro:aviso-limite-cambio', ExchangeDeadlineNotice::class, 'Agentes com prazo de envio de câmbio nos próximos 5 dias (avisoFinanceiroVencimentoEnvioCambio)'],
    ['financeiro:aviso-embarques-prioritarios', PriorityArrivalsNotice::class, 'Embarques prioritários que chegam em 5 e 2 dias (avisoFinanceiroEmbarquesPrioritarios)'],
    ['comissoes:aviso-abertas', OpenCommissionsNotice::class, 'Comissões de embarque em aberto, ao financeiro (avisoComissoesAbertas)'],
    ['notas-agentes:aviso-atrasadas', OverdueNotesNotice::class, 'Notas de débito/crédito de exportação emitidas há mais de 30 dias (debitNotesAtrasadas)'],
    ['notas:relatorio-status-mensal', NotesControlMonthlyReport::class, 'Reservas que deixaram de precisar de nota no mês anterior, só no dia 1º (relatorioStatusNotas)'],
    ['notas:relatorio-impo-sem-notas', ImportWithoutNotesReport::class, 'Importações confirmadas no mês sem nota de débito/crédito, só no último dia (enviaRelatorioImpoSemNotas)'],
    ['controle-pa:aviso-envio-agente', ControlePaNotices::class, 'Freight Invoices prontas para envio ao agente (controlePaAvisoEnvioAgente)', 'readyToSendToAgent'],
    ['controle-pa:aviso-envio-armador', ControlePaNotices::class, 'Freight Invoices prontas para envio ao armador (controlePaAvisoEnvioArmador)', 'readyToSendToCarrier'],
    ['controle-pa:aviso-pendencia-confirmacao', ControlePaNotices::class, 'Pagamentos ao armador sem recibo (controlePaAvisoPendenciaConfirmacao)', 'pendingReceipt'],
    ['controle-pa:aviso-pendencia-pagamento', ControlePaNotices::class, 'Freight Invoices do armador sem pagamento (controlePaAvisoPendenciaPagamento)', 'pendingPayment'],
    ['controle-pa:aviso-embarques-confirmados', ControlePaNotices::class, 'Embarques confirmados sem Freight Invoice (controlePaAvisoReservasConfirmadas)', 'confirmedWithoutInvoice'],
    ['ams:aviso-eua', AmsNotices::class, 'Embarques para os EUA sem AMS enviado, ETD em até 7 dias (avisoAms)', 'missingUs'],
    ['ams:aviso-mexico', AmsNotices::class, 'Embarques para o México sem AMS enviado, ETD em até 7 dias (avisoAmsMexico)', 'missingMexico'],
    ['ams:aviso-africa', AmsNotices::class, 'Embarques para a África do Sul sem documentos enviados, ETD em até 5 dias (avisoAmsAfrica)', 'pendingAfrica'],
    ['ams:aviso-uae', AmsNotices::class, 'Embarques para os Emirados Árabes sem documentos enviados, ETD em até 5 dias (avisoAmsUae)', 'pendingUae'],
    ['ams:lembrete-africa', AmsNotices::class, 'Lembrete ao agente da África do Sul do registro ainda não confirmado (enviaReminderAmsAfrica)', 'reminderAfrica'],
    ['ams:lembrete-uae', AmsNotices::class, 'Lembrete ao agente dos Emirados Árabes do registro ainda não confirmado (enviaReminderAmsUae)', 'reminderUae'],
    ['importacao:aviso-invoice-agente', RequestAgentInvoice::class, 'Pede ao agente de origem a freight invoice das importações com ocean freight PP ou PA (avisoInvoiceAgenteImpo)'],
    ['importacao:aviso-eta', ScheduleNotices::class, 'Importações marítimas sem chegada confirmada e ETA em até 3 dias (avisoEta)', 'pendingArrival'],
    ['exportacao:aviso-etd-hsud-maersk', ScheduleNotices::class, 'Exportações HSUD e Maersk com ETD em até 10 dias (avisoEtd10Dias)', 'departuresHsudMaersk'],
    ['exportacao:aviso-etd-hapag', ScheduleNotices::class, 'Exportações Hapag Lloyd com ETD em até 20 dias (avisoEtdHapag)', 'departuresHapag'],
    ['importacao:aviso-carga-pronta', ScheduleNotices::class, 'Importações marítimas com carga pronta daqui a 2 e 15 dias (avisoCargaPronta)', 'cargoReady'],
    ['exportacao:aviso-bl-direto-sem-mbl', DocumentNotices::class, 'Exportações com BL direto e saída confirmada sem MBL salvo (avisoBlDireto)', 'directBlWithoutMbl'],
    ['importacao:relacao-aprovacao-mbl', DocumentNotices::class, 'Reservas com MBL pendente de aprovação (relacaoAprovacaoMbl)', 'mblApprovalPending'],
    ['importacao:envio-documentos', ImportDocumentsNotice::class, 'Documentos da importação (frete de compra, cotação e billing) à equipe (enviaDocumentosImpo)', 'send'],
    ['cadastro:aviso-consulta-cnpj', CompanyNotices::class, 'Consultas de CNPJ vencidas ou vencendo em 15 dias (avisoConsultaCnpj)', 'cnpjReviews'],
    ['cadastro:aviso-usuarios-bloqueados', CompanyNotices::class, 'Usuários bloqueados por tentativas de senha (avisoUsuariosBloqueados)', 'blockedUsers'],
    ['agentes:relacao-cadastrados', CompanyNotices::class, 'Agentes cadastrados no dia (enviaRelAgentesCadastrados)', 'newAgents'],
    ['cadastro:relatorio-clientes-restricoes', CompanyNotices::class, 'Clientes com restrição parcial ou total (relatorioClientesComRestricoes)', 'clientRestrictions'],
    ['importacao:aviso-embarques-sem-seguro', InsuranceNotices::class, 'Importações sem seguro contratado após o booking programado (relacaoEmbarquesNovosSemSeguro)', 'withoutInsurance'],
    ['exportacao:aviso-reservas-sem-apolice', InsuranceNotices::class, 'Exportações com seguro lançado e sem apólice no deadline de draft (reservasSemApoliceSeguro)', 'missingPolicy'],
    ['importacao:aviso-seguros-sem-valores', InsuranceNotices::class, 'Reservas de seguro sem valores com embarque próximo (verificaReservasSeguro)', 'insuranceWithoutValues'],
    ['importacao:aviso-ce-mercante', RegistrationNotices::class, 'Reservas sem CE Mercante, um e-mail por despachante (ceMercanteImport)', 'mercanteMissing'],
    ['importacao:aviso-validade-mercante', RegistrationNotices::class, 'Registro no Mercante dos agentes expirando em 60 dias (validadeCeMercanteAgente)', 'mercanteValidity'],
    ['importacao:aviso-eta-desejado', RegistrationNotices::class, 'Embarques com ETA previsto 4 dias ou mais após o desejado (verificaEtaDesejado)', 'desiredEtaMismatch'],
    ['importacao:aviso-despachante-sem-contato', RegistrationNotices::class, 'Despachantes sem dados de contato nas reservas de hoje (verificaDmfBroker)', 'brokerWithoutContact'],
    ['importacao:lembrete-bl-original', DocumentNotices::class, 'Lembra o cliente do BL original das importações que chegam em 15 dias (avisoBlOriginal)', 'originalBlReminder'],
    ['exportacao:aviso-deadline-draft', DocumentNotices::class, 'Reservas com deadline de draft do armador em até 5 dias (avisoDraftArmador)', 'draftDeadline'],
    ['exportacao:aviso-prontidao-draft', DocumentNotices::class, 'Prontidão de draft vencendo hoje sem HBL (avisoDeadlineDraftArmador)', 'draftReadiness'],
    ['exportacao:aviso-deadline-carta-temperatura', DocumentNotices::class, 'Deadline da carta de temperatura (avisoDeadlineCartaTemperatura)', 'temperatureLetterDeadline'],
    ['exportacao:aviso-temperatura-reefer', DocumentNotices::class, 'Temperatura reefer divergente entre a reserva e o BL (avisoTemperaturaReeferDivergente)', 'reeferTemperatureDivergence'],
    ['demurrage:aviso-free-hand', DemurrageNotices::class, 'Containers free hand sem data de devolução com chegada há mais de 20 dias (avisoFreehand)', 'freehandOverdue'],
    ['demurrage:aviso-free-hand-vendedores', DemurrageNotices::class, 'Containers free hand sem devolução dos clientes de cada vendedor (avisoFreehandVendedores)', 'freehandOverdueBySeller'],
    ['importacao:aviso-carga-perigosa', ImoNotices::class, 'Avisa o cliente da carga perigosa com as instruções e arquivos do armador (avisoImo)', 'cargoWarning'],
    ['importacao:aviso-imo-armador', ImoNotices::class, 'Controle da documentação IMO enviada ao armador (avisoImoArmador)', 'carrierControl'],
    ['importacao:aviso-armador-sem-imo', ImoNotices::class, 'Armadores sem instrução ou arquivos IMO nas reservas cadastradas hoje (avisoDocumentosImo)', 'carrierWithoutInstructions'],
    ['importacao:relacao-armadores-sem-imo', ImoNotices::class, 'Armadores com reservas IMO e sem documentos de carga perigosa (verificaDocumentosArmadorImo)', 'carriersWithoutFiles'],
    ['importacao:aviso-lcl', ShipmentNotices::class, 'Embarques LCL sem chegada confirmada (avisoLcl)', 'lclPending'],
    ['importacao:aviso-pendencia-free-hand', ShipmentNotices::class, 'Pendências de free hand com ETA em até 14 dias (freeHandPendencia)', 'freeHandPending'],
    ['importacao:aviso-liberacao-embarque', ReleaseNotices::class, 'Pendências de liberação de embarque (avisoLiberacaoEmbarque)', 'releasePending'],
    ['importacao:aviso-embarques-nao-confirmados', ReleaseNotices::class, 'Importações com ETD vencido sem confirmação (avisoEmbarquesNaoConfirmados)', 'unconfirmedDepartures'],
    ['importacao:aviso-envio-docs-origem', ReleaseNotices::class, 'Liberação do HBL original ao exportador pendente (avisoEnvioDocsOrigem)', 'originDocsPending'],
    ['exportacao:aviso-confirmacao-armadores', ReleaseNotices::class, 'Exportações confirmadas CMA-CGM/MSC e ZIM, ao financeiro (avisoConfirmacaoEmbarqueArmadores)', 'carrierConfirmations'],
    ['exportacao:aviso-atualizar-reserva', StaleTrackingNotices::class, 'Exportações sem tracking há 3 dias (avisoAtualizarReservaExpo)', 'staleExports'],
    ['importacao:aviso-atualizar-reserva', StaleTrackingNotices::class, 'Importações marítimas sem tracking há 7 dias (avisoAtualizarReservaImpo)', 'staleImports'],
    ['demurrage:aviso-sem-devolucao', DemurrageNotices::class, 'Containers sem data de devolução com chegada há mais de 20 dias, ao financeiro e ao tracking (avisoDemurrage)', 'overdue'],
    ['demurrage:aviso-vendedores', DemurrageNotices::class, 'Containers sem devolução dos clientes de cada vendedor, a cada 5 dias (avisoDemurrageVendedores)', 'overdueBySeller'],
    ['demurrage:aviso-free-time-metade', DemurrageNotices::class, 'Embarques com 50% ou mais do free time utilizado (avisoFreeTimeProximo)', 'freeTimeHalfUsed'],
    ['demurrage:relacao-sem-devolucao', DemurrageNotices::class, 'Relação dos equipamentos sem guia de devolução, ao suporte (relacaoDemurrageCliente)', 'overdueList'],
    ['demurrage:aviso-clientes', DemurrageNotices::class, 'Avisa os clientes dos equipamentos com free time vencido e sem guia de devolução (avisoDemurrageCliente)', 'overdueToClients'],
    ['demurrage:aviso-free-time-clientes', DemurrageNotices::class, 'Avisa os clientes dos equipamentos com free time a vencer em 5, 10 e 15 dias (avisoPreDemurrageCliente)', 'freeTimeEndingToClients'],
];

foreach ($notices as $row) {
    [$command, $action, $purpose] = $row;
    $method = $row[3] ?? null; // método da Action quando ela agrupa vários avisos

    Artisan::command($command, function () use ($action, $method) {
        $this->info(($method ? app($action)->$method() : app($action)()).' registro(s) processado(s).');
    })->purpose($purpose);

    //  horários chutados (o crontab do tracking não está no repo); confirmar com produção antes de ligar
    // desligado até o cron do tracking parar de chamar cron/<rotina> (COBRANCA_ROTINAS_AUTOMATICAS=true)
    // avisoPendenciaTomador rodava só em dias úteis (0 8 * * 1-5): é o dia da semana padrão dele no enum Notice
    // roda a cada minuto e só passa no horário e nos dias da semana gravados na tela Avisos por e-mail
    Schedule::command($command)
        ->everyMinute()
        ->withoutOverlapping()
        ->when(fn () => (bool) config('services.cobranca.automatic_notices')
            && $scheduledMinute() === Notice::from($command)->time()
            && Notice::from($command)->runsToday());
}

// cron/enviaReservaHtml (legado): de hora em hora, manda o relatório de reservas aos clientes cuja agenda (tela Envio de Relatórios) cai no dia da semana e na hora de agora.
Artisan::command('relatorios:envio-reservas-cliente', function () {
    $this->info(app(ClientShipmentReport::class)().' relatório(s) enviado(s).');
})->purpose('Relatório de reservas aos clientes agendados para esta hora (enviaReservaHtml)');

//  de hora em hora, na hora cheia, como o legado (o crontab do tracking não está no repo); confirmar com produção antes de ligar
// desligado até o cron do tracking parar de chamar cron/enviaReservaHtml (COBRANCA_ROTINAS_AUTOMATICAS=true); o fuso do app decide a hora
Schedule::command('relatorios:envio-reservas-cliente')
    ->hourly()
    ->withoutOverlapping()
    ->when(fn () => (bool) config('services.cobranca.automatic_notices') && Notice::ClientShipmentReport->enabled());

// cron/enviaRelReservasExp e enviaRelReservasImp (legado): relatório das reservas cadastradas hoje, só com as ainda não relatadas no dia; depois das 19h é o final e só sai se houver reserva nova.
Artisan::command('relatorios:reservas-exportacao', function () {
    $this->info(app(DailyBookingReport::class)->export().' reserva(s) listada(s).');
})->purpose('Relatório diário das reservas de exportação cadastradas hoje (enviaRelReservasExp)');

Artisan::command('relatorios:reservas-importacao', function () {
    $this->info(app(DailyBookingReport::class)->import().' reserva(s) listada(s).');
})->purpose('Relatório diário das reservas de importação cadastradas hoje (enviaRelReservasImp)');

//  de hora em hora é um chute (o crontab do tracking não está no repo); confirmar com produção antes de ligar
// desligado até o cron do tracking parar de chamar cron/enviaRelReservasExp e cron/enviaRelReservasImp (COBRANCA_ROTINAS_AUTOMATICAS=true)
foreach (['relatorios:reservas-exportacao', 'relatorios:reservas-importacao'] as $command) {
    Schedule::command($command)
        ->hourly()
        ->withoutOverlapping()
        ->when(fn () => (bool) config('services.cobranca.automatic_notices') && Notice::from($command)->enabled());
}

// cron/provisionamento (legado): o assunto leva o número da semana, então roda uma vez por semana (segunda por padrão; dia e hora editáveis na tela Avisos por e-mail; confirmar com o crontab de produção).
Artisan::command('financeiro:provisionamento-semanal', function () {
    $this->info(app(ProvisioningNotice::class)().' reserva(s) listada(s).');
})->purpose('Provisionamento de receitas e despesas da semana daqui a 2 semanas, exportação e importação (provisionamento)');

Schedule::command('financeiro:provisionamento-semanal')
    ->everyMinute()
    ->withoutOverlapping()
    ->when(fn () => (bool) config('services.cobranca.automatic_notices') && $scheduledMinute() === Notice::Provisioning->time() && Notice::Provisioning->runsToday());

// ordemPagamento/geraOrdemPagamento (legado): gera as ordens de pagamento ao armador das reservas com pagamento pendente.
Artisan::command('ordens-pagamento:gerar', function () {
    try {
        $created = app(GeneratePaymentOrders::class)->all();
    } catch (DomainException $e) {
        $this->warn($e->getMessage());

        return 1;
    }

    $this->info($created ? "{$created} ordem(ns) de pagamento gerada(s) com sucesso!" : 'Nenhuma ordem de pagamento gerada!');

    return 0;
})->purpose('Gera as ordens de pagamento ao armador das reservas com pagamento pendente');

//  de hora em hora é um chute (o crontab do tracking não está no repo); confirmar com produção antes de ligar
// desligado até o cron do tracking parar de chamar ordemPagamento/geraOrdemPagamento (ORDEM_PAGAMENTO_GERACAO_AUTOMATICA=true)
Schedule::command('ordens-pagamento:gerar')
    ->hourly()
    ->withoutOverlapping()
    ->when(fn () => (bool) config('services.ordem_pagamento.automatic_generation') && Routine::GeneratePaymentOrders->enabled() && Routine::GeneratePaymentOrders->runsToday());

// ordemPagamentoOutros/geraOrdemPagamento (legado): gera as ordens de pagamento a despachante, cia aérea e seguro.
Artisan::command('ordens-pagamento-outros:gerar', function () {
    try {
        $created = app(GenerateOtherPaymentOrders::class)->all();
    } catch (DomainException $e) {
        $this->warn($e->getMessage());

        return 1;
    }

    $this->info($created ? "{$created} ordem(ns) de pagamento gerada(s) com sucesso!" : 'Nenhuma ordem de pagamento gerada!');

    return 0;
})->purpose('Gera as ordens de pagamento de outros das reservas com pagamento pendente');

//  de hora em hora é um chute (o crontab do tracking não está no repo); confirmar com produção antes de ligar
// desligado até o cron do tracking parar de chamar ordemPagamentoOutros/geraOrdemPagamento (ORDEM_PAGAMENTO_OUTROS_GERACAO_AUTOMATICA=true)
Schedule::command('ordens-pagamento-outros:gerar')
    ->hourly()
    ->withoutOverlapping()
    ->when(fn () => (bool) config('services.ordem_pagamento_outros.automatic_generation') && Routine::GenerateOtherPaymentOrders->enabled() && Routine::GenerateOtherPaymentOrders->runsToday());

// cron/manutencao (legado), capas normais: gera o resumo_resultado das capas arquivadas e avisa quem favoritou a reserva.
Artisan::command('capas:resumo-gerar', function () {
    $this->info(app(GenerateCoverSummaries::class)().' resumo(s) gerado(s).');
})->purpose('Gera o resumo de resultado das capas de contabilidade arquivadas');

//  diário às 02:00 é um chute (o crontab do tracking não está no repo); confirmar com produção antes de ligar
// desligado até o cron do tracking parar de chamar cron/manutencao (CAPAS_ROTINAS_AUTOMATICAS=true)
// roda a cada minuto e só passa no horário gravado na tela Avisos por e-mail (padrão 02:00)
Schedule::command('capas:resumo-gerar')
    ->everyMinute()
    ->withoutOverlapping()
    ->when(fn () => (bool) config('services.capas.automatic_routines')
        && Routine::GenerateCoverSummaries->enabled()
        && Routine::GenerateCoverSummaries->runsToday()
        && $scheduledMinute() === Routine::GenerateCoverSummaries->time());

// capasContabilidade/atualizarResumoResultado (legado): recalcula rs e resultado dos resumos; só sob demanda.
Artisan::command('capas:resumo-atualizar {--data-min= : criadas a partir de (AAAA-MM-DD)} {--data-max= : criadas até (AAAA-MM-DD)}', function () {
    $count = app(RefreshCoverSummaries::class)(
        $this->option('data-min') ? Carbon\Carbon::parse($this->option('data-min')) : null,
        $this->option('data-max') ? Carbon\Carbon::parse($this->option('data-max')) : null,
    );

    $this->info("Atualizados {$count} registros de resumo.");
})->purpose('Recalcula o resumo de resultado das capas de contabilidade');
