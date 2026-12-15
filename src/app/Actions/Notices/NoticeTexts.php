<?php

namespace App\Actions\Notices;

use App\Actions\Booking\Ams\SendAms;
use App\Enums\Alert;
use App\Enums\Notice;

/**
 * Texto padrão (assunto e corpo com {{variáveis}}) de cada aviso e as variáveis que a rotina preenche. Sem texto salvo na tela
 * Avisos por e-mail vale este; "html" marca as variáveis que levam HTML pronto (tabelas) e por isso não são escapadas.
 */
class NoticeTexts
{
    /** @return array{subject: string, body: string, tags: array<string, array{label: string, sample: string, html?: bool}>} */
    public static function for(Notice|Alert $notice): array
    {
        if ($notice instanceof Alert) {
            [$subject, $body, $tags] = AlertTexts::for($notice);

            return ['subject' => $subject, 'body' => $body, 'tags' => [...self::bookingTags(), ...self::logoTag($body), ...$tags]];
        }

        $list = self::tag('Lista (tabela) calculada pela rotina', '<table border="1"><tr><th>Reserva</th><th>Cliente</th></tr><tr><td>BKG123</td><td>Cliente Exemplo</td></tr></table>', true);
        $date = self::tag('Data de hoje', '18/11/2026');

        [$subject, $body, $tags] = match ($notice) {
            Notice::OpenCharges => [
                '[Aviso] Reserva {{reserva}} está com cobrança(s) {{prazo}} em aberto',
                '<h3>Cobrança(s) {{prazo}} em aberto:</h3><p>Prezados, bom dia!</p><p>Até a presente data não constam em nossos registros o recebimento das taxas compreendidas no(s) BL(s) mencionado(s) abaixo:</p>{{lista}}'
                    .'<p>Caso já tenha sido efetuado o pagamento do débito apontado, favor encaminhar o comprovante de pagamento para o seguinte endereço: financeiro@dmflog.com.br para que possamos regularizar a situação.</p>'
                    .'<p>Caso o pagamento não tenha sido efetuado, gentileza confirmar a taxa na data do pagamento.</p>{{taxa_atraso}}',
                ['reserva' => self::tag('Reserva', 'BKG123'), 'prazo' => self::tag('Prazo (há 7 dias / há mais de 7 dias)', 'há 7 dias'), 'lista' => self::tag('Tabela da reserva com as cobranças', '<table border="1"><tr><th>Reserva</th><th>Cliente</th></tr><tr><td>BKG123</td><td>Cliente Exemplo</td></tr></table>', true), 'taxa_atraso' => self::tag('Taxa de atraso do armador (só aparece se cadastrada)', '', true)],
            ],
            Notice::OpenImportCharges => [
                'Cobranças há 7 dias sem pagamento',
                '<h3>Aviso: Cobranças em Aberto</h3><p>As cobranças abaixo foram geradas ha 7 dias e ainda não foram pagas</p>{{lista}}',
                ['lista' => $list],
            ],
            Notice::HapagPending => [
                '[FINANCEIRO] Reservas da Hapag pendentes de cobrança - EXPO',
                '<p>As seguintes reservas estão pendentes para serem geradas as cobranças</p>{{lista}}',
                ['lista' => $list],
            ],
            Notice::OpenChargesReport => [
                '[RELATÓRIO] Cobranças em aberto 7 dias+',
                '<p>Segue abaixo a relação de Cobranças em aberto a 7 dias+</p>{{lista}}',
                ['lista' => $list],
            ],
            Notice::ReleaseList => [
                'Relação de embarques para liberação {{data}}',
                '<h4>Segue abaixo a relação de reservas autorizadas para liberação de BL.</h4>{{lista}}',
                ['data' => self::tag('Data de hoje (dd-mm-aaaa)', '18-11-2026'), 'lista' => $list],
            ],
            Notice::PendingTakers => [
                'DMF Logistics: tomadores com pendência de cadastro - {{data}}',
                '<p>Há <strong>{{total}}</strong> {{tomadores}} com pendência de cadastro entre {{de}} e {{ate}}.</p><p><a href="{{link}}">Abrir a lista de tomadores</a></p>{{lista}}',
                ['data' => $date, 'total' => self::tag('Quantidade de tomadores', '3'), 'tomadores' => self::tag('"tomador" ou "tomadores"', 'tomadores'), 'de' => self::tag('Início do período', '18/11/2026'), 'ate' => self::tag('Fim do período', '23/11/2026'), 'link' => self::tag('Endereço da tela de tomadores', 'https://exemplo.local/admin/taker-check'), 'lista' => $list],
            ],
            Notice::ExpenseDue => [
                '[Aviso] Vencimento de despesas em 3 dias ({{vencimento}})',
                '<h3>Lembrete: os vencimentos abaixo ocorrem em 3 dias ({{vencimento}})</h3>{{lista}}<br/><h3>Despesas Cadastradas/Pendentes</h3><hr/>{{detalhes}}',
                ['vencimento' => self::tag('Data do vencimento', '21/11/2026'), 'lista' => $list, 'detalhes' => self::tag('Lançamentos abertos de cada vencimento', '<h4>Fornecedor / Categoria</h4><p><em>Nenhum lançamento aberto.</em></p>', true)],
            ],
            Notice::ExpenseReviewImport, Notice::ExpenseReviewExport => [
                '[DMF] Revisão de despesas - {{data}} - '.($notice === Notice::ExpenseReviewImport ? 'IMPO' : 'EXPO'),
                '{{venda_menor}}{{sem_cotacao}}',
                ['data' => $date, 'venda_menor' => self::tag('Despesas com venda (S/R) abaixo da compra (B/R), com o texto de apresentação', '', true), 'sem_cotacao' => self::tag('Despesas de moedas diferentes sem cotação, com o texto de apresentação', '', true)],
            ],
            Notice::UnreviewedExpenses => [
                '[Aviso] Embarques sem revisão de despesas',
                self::LOGO_BAR.'<p>Segue abaixo reservas que não tiveram suas despesas revisadas.</p><p>Por favor, revise as despesas para que a cobrança possa ser gerada.</p>{{lista}}',
                ['lista' => $list],
            ],
            Notice::BookingsWithoutNote => [
                '[Aviso] Embarques revisados sem nota anexada',
                '<img src="{{logo}}"/><p>Segue abaixo reservas com despesas revisadas que ainda não têm nota anexada.</p>{{lista}}',
                ['lista' => $list],
            ],
            Notice::MblRelease => [
                '[IMPORTANT] MBL Release Information: {{reserva}} - MBL: {{mbl}} - Cnee: {{importador}}',
                '<p>Dear all</p><p>We would like to inform that DMF didn’t receive local charges payment for booking {{reserva}} . Please note that MBL release will be made by SS Line once payment is confirmed.</p>'
                    .'<ul><li>MBL: {{mbl}}</li><li>HBL: {{hbl}}</li><li>ETD: {{etd}}</li><li>POD: {{pod}}</li></ul>',
                ['reserva' => self::tag('Reserva', 'BKG123'), 'mbl' => self::tag('MBL', 'MBL123'), 'hbl' => self::tag('HBL', 'HBL123'), 'etd' => self::tag('Data prevista', '2026-11-20'), 'pod' => self::tag('Porto de destino (país)', 'Santos (Brasil)'), 'importador' => self::tag('Importador (Cnee)', 'Importador Exemplo')],
            ],
            Notice::ExchangeDeadline => [
                '[Aviso] Data de Limite para Envio de Câmbios',
                '<h3>Gentileza observar o prazo para envio de Câmbio dos Agentes abaixo nos próximos 5 dias</h3>{{lista}}',
                ['lista' => $list],
            ],
            Notice::PriorityArrivals => [
                '[Aviso] Embarques Prioritários ETA próximo (+{{dias}} dias)',
                '<h3>Os seguintes embarques prioritários chegam em {{dias}} dias: </h3>{{lista}}',
                ['dias' => self::tag('Dias até a chegada (5 ou 2)', '5'), 'lista' => $list],
            ],
            Notice::Provisioning => [
                'Provisionamento {{titulo}} - Semana {{semana}} de {{ano}}',
                '<h1>Provisionamento</h1><h2>Semana: {{periodo}}</h2>{{lista}}',
                ['titulo' => self::tag('EXPORTAÇÕES ou IMPORTAÇÕES', 'EXPORTAÇÕES'), 'semana' => self::tag('Número da semana', '47'), 'ano' => self::tag('Ano', '2026'), 'periodo' => self::tag('Período (domingo a sábado)', '29/11/2026 a 05/12/2026'), 'lista' => $list],
            ],
            Notice::OpenCommissions => [
                'Comissões em aberto - {{data}}',
                '<p>Comissões em aberto:</p>{{lista}}',
                ['data' => $date, 'lista' => $list],
            ],
            Notice::OverdueNotes => [
                '[FINANCEIRO] Relação de Notas de Debito/Crédito emitidas +30 dias',
                '{{lista}}',
                ['lista' => self::tag('Tabela de notas por agente (ou "Nenhuma nota encontrada")', '<table border=1><tr><th>Agente</th><th>Nota</th></tr></table>', true)],
            ],
            Notice::NotesMonthlyReport => [
                'Relatório Controle de Notas -  {{mes}}/{{ano}}',
                '{{lista}}',
                ['mes' => self::tag('Mês anterior, em maiúsculas', 'OUTUBRO'), 'ano' => self::tag('Ano', '2026'), 'lista' => self::tag('Texto de apresentação e tabela de reservas (ou "Nenhuma alteração realizada.")', '<p>Relatório de reservas que NÃO necessitam de notas e tiveram seu status alterado no período de 01/10/2026 a 31/10/2026.</p><table border=1><tr><th>Reserva</th><th>Data da Alteração</th></tr></table>', true)],
            ],
            Notice::ImportWithoutNotes => [
                'DMF RELATÓRIO DE NOTAS IMPORTACÃO: {{mes}}/{{ano}}',
                '<p>Segue abaixo relação de reservas confirmadas este mês que não tem Notas Cadastradas</p>{{lista}}',
                ['mes' => self::tag('Mês atual, em maiúsculas', 'OUTUBRO'), 'ano' => self::tag('Ano', '2026'), 'lista' => self::tag('Lista das reservas sem notas', '<ul><li>BKG123</li></ul>', true)],
            ],
            Notice::ReadyToSendToAgent => self::controlePa('PREPAID ABROAD - Freight Invoices disponíveis para envio ao agente', 'As reservas abaixo possuem Freight Invoice disponíveis para envio ao agente'),
            Notice::ReadyToSendToCarrier => self::controlePa('PREPAID ABROAD - Freight Invoices disponíveis para envio ao Armador', 'As reservas abaixo possuem Freight Invoice disponíveis para envio ao Armador'),
            Notice::PendingReceipt => self::controlePa('PREPAID ABROAD - Pendências de Confirmação da Liberação', 'As reservas abaixo possuem Pendências de Confirmação da Liberação'),
            Notice::PendingPayment => self::controlePa('PREPAID ABROAD - Pendências de Pagamento de Frete', 'As reservas abaixo possuem Pendência de Pagamento de Frete ao Armador'),
            Notice::ConfirmedWithoutInvoice => self::controlePa('PREPAID ABROAD - Embarques Confirmados', 'As reservas abaixo tiveram seu embarque confirmado e não tem Freigth Invoice'),
            Notice::AmsMissingUs => self::amsMissing('[Aviso] Embarques sem AMS Enviado', 'Os seguintes embarques ainda não tem AMS enviado:'),
            Notice::AmsMissingMexico => self::amsMissing('[Aviso] Embarques sem AMS Enviado [México]', 'Os seguintes embarques ainda não tem AMS enviado [México]:'),
            Notice::AmsPendingAfrica => self::amsMissing('[Aviso] Embarques para África do Sul sem documentos enviados', 'As informações ainda não foram enviadas para as seguintes reservas:'),
            Notice::AmsPendingUae => self::amsMissing('[Aviso] Embarques para os Emirados Arabes Unidos sem documentos enviados', 'As informações ainda não foram enviadas para as seguintes reservas:'),
            Notice::AmsReminderAfrica => self::amsReminder('South Africa'),
            Notice::AmsReminderUae => self::amsReminder('United Arab Emirates'),
            Notice::AgentFreightInvoice => self::agentFreightInvoice(),
            Notice::FreehandOverdue => self::demurrageList('[Aviso] Containers Sem Data de Devolução +20 dias (Free Hand)', 'Os seguintes containers estão há mais de 20 dias sem a data de devolucão.'),
            Notice::FreehandSellers => self::demurrageList('[Aviso] Containers Sem Data de Devolução +20 dias (Free Hand)', 'Os seguintes containers estão há mais de 20 dias sem a data de devolucão.'),
            Notice::ImoDocuments => [
                'Aviso - Carga Perigosa: {{reserva}} - {{identificacao}}',
                '<h3>Aviso: Carga Perigosa</h3>Relação de BLs:{{bls}}<p>Invoice: {{invoice}}</p><p>Shipper: {{exportador}}</p><p>Chegada Prevista: {{data_chegada}}</p><p>{{instrucao}}</p>',
                [
                    'identificacao' => self::tag('Cliente; para a Dufrio, "DUFRIO - exportador - PI nr.: invoice"', 'Cliente Exemplo'),
                    'invoice' => self::tag('Invoice', 'INV123'),
                    'exportador' => self::tag('Exportador (Shipper) da reserva', 'Exportador Exemplo'),
                    'bls' => self::tag('Lista dos BLs da reserva', '<ul><li>HBL123</li></ul>', true),
                    'instrucao' => self::tag('Instrução IMO do armador', '<br />Instruções do armador', true),
                ],
            ],
            Notice::ImoCarrierControl => [
                '[Aviso] Controle Documentação IMO Armador',
                '<h3>Controle Documentação IMO</h3>Reservas com documentos IMO recebidos mas NÃO enviados ao armador.{{envio}}Reservas sem confirmação de recebimento dos documentos IMO por parte do armador.{{confirmacao}}',
                [
                    'envio' => self::tag('Reservas sem envio ao armador', '<ul><li>BKG123 - MAERSK</li></ul>', true),
                    'confirmacao' => self::tag('Reservas sem confirmação do armador', '<ul><li>BKG456 - MSC</li></ul>', true),
                ],
            ],
            Notice::CarrierWithoutImoFiles => [
                'Aviso - Armador sem Instrução/Arquivos IMO: ',
                '<h3>Aviso: Instruções para Carga Perigosa</h3><p>As reservas abaixo foram marcadas como tendo carga perigosa e no cadastro do Armador não há instrução/arquivos de carga perigosa.</p><p>Gentileza ajustar o cadastro do Armador. Esta mensagem NÃO será enviada novamente.</p>{{lista}}',
                ['lista' => self::tag('Lista "reserva - armador"', '<ul><li>BKG123 - MAERSK</li></ul>', true)],
            ],
            Notice::CarriersWithoutImoFiles => [
                '[AVISO] Armadores sem Documentos Carga Perigosa',
                '<p>Favor notar a relação de Armadores que possuem reservas com carga IMO mas ainda não possuem arquivos no cadastro "Documentos Carga Perigosa (IMPO)"</p><p><strong>Sem esses arquivos o aviso NÃO SERÁ ENVIADO!</strong></p>{{lista}}',
                ['lista' => self::tag('Armadores e suas reservas', '<ul><li>MAERSK<ul><li>BKG123</li></ul></li></ul>', true)],
            ],
            Notice::LclPending => ['[Aviso] Relação de embarques LCL', '<p>Os seguintes embarques LCL não tem chegada confirmada:</p>{{lista}}', ['lista' => $list]],
            Notice::FreeHandPending => ['[Aviso] Pendência de Free Hand', '<h3>Pendência de Free Hand</h3><p>Os seguintes embarques possuem pendências de free hand ainda não finalizadas.</p>{{lista}}', ['lista' => $list]],
            Notice::ReleasePending => ['[Aviso] Pendências de Liberação de Embarque', '<p>Gentileza verificar sobre as seguintes liberações de embarque: </p>{{lista}}', ['lista' => self::tag('Reservas e chegada prevista, calculadas pela rotina', '<ul><li>BKG123 - Chegada prevista para 19/11/2026</li></ul>', true)]],
            Notice::UnconfirmedDepartures => ['[Aviso] Pendências de confirmação de Embarque', '<h3>Os seguintes embarques tem pendências de confirmação de Embarque :</h3>{{lista}}', ['lista' => $list]],
            Notice::OriginDocsPending => ['[Aviso] Pendências liberação HBL original ao exportador', '<h3>Reservas:</h3>{{lista}}', ['lista' => $list]],
            Notice::CarrierConfirmations => [
                '[DMF] Exportaçoes confirmados em {{data}}: {{armadores}}',
                '<p>Bom dia. Abaixo relação de reservas dos armadores {{armadores}} confirmadas em {{data}}</p>{{lista}}',
                ['data' => self::tag('Dia da confirmação de saída', '09/11/2026'), 'armadores' => self::tag('Armadores do aviso (CMA-CGM/MSC ou ZIM)', 'ZIM'), 'lista' => self::tag('Tabela das reservas, ou o aviso de que não houve confirmação no dia', '<table><tr><th>Reserva</th></tr><tr><td>BKG123</td></tr></table>', true)],
            ],
            Notice::StaleExportBookings => ['[Aviso] Atualizar Reserva de Exportação', self::LOGO_BAR.'<h3>As seguintes reservas estão a 3 dias sem atualizações</h3>{{lista}}'.self::FOOTER_BAR, ['lista' => $list]],
            Notice::StaleImportBookings => ['[Aviso] Reservas com mais de 7 dias sem atualizações', '<h3>As seguintes reservas estão há 7 dias sem atualizações</h3>{{lista}}', ['lista' => $list]],
            Notice::PendingArrival => ['[Aviso] Embarques com ETA próximo', '<h3>Os seguintes embarques não têm chegada confirmada:</h3>{{lista}}', ['lista' => $list]],
            Notice::DeparturesHsudMaersk => ['Relação de Reservas HSUD/MAERSK ETD+10 dias', '<p>Segue abaixo a relação de reservas com ETD nos próximos dias</p>{{lista}}', ['lista' => $list]],
            Notice::DeparturesHapag => ['Relação de Reservas Hapag Lloyd ETD + 20 dias', '<p>Segue abaixo a relação de reservas do armador Hapag Lloyd com ETD nos próximos dias</p>{{lista}}', ['lista' => $list]],
            Notice::CargoReady => ['[Aviso] Previsão Carga Pronta (IMPO)', self::LOGO_BAR.'<h3>Embarques com previsão de carga pronta</h3><p>Os seguintes embarques possuem previsão de carga pronta para os próximos dias.</p>{{lista}}', ['lista' => $list]],
            Notice::SpecialInstructionsReport => [
                'Reservas de Exportação com Instrução Especial',
                '<table width="960" border="0"><tr bgcolor="#7e0001"><td></td></tr><tr><td><h3>As seguintes reservas possuem Instrução Especial</h3></td></tr><tr><td>{{lista}}</td></tr></table>',
                ['lista' => self::tag('Tabela das reservas, ou o aviso de que nenhuma tem instrução especial', '<table border="1"><tr><th>Reserva</th></tr><tr><td>ABC123</td></tr></table>', true)],
            ],
            Notice::BookingRemarksReport => [
                'Relatório de Observações de Embarque - {{data}}',
                '{{lista}}',
                ['data' => self::tag('Dia do relatório', '03/12/2026'), 'lista' => self::tag('Tabela das observações lançadas hoje', '<table><tr><th>Embarque</th></tr><tr><td>ABC123</td></tr></table>', true)],
            ],
            Notice::WithoutPreAdviseReport => [
                '[AVISO] Embarques de Exportação sem Pré-Aviso',
                '<table width="100%" border="0"><tr bgcolor="#7e0001"><td></td></tr><tr><td><h4>Segue abaixo relação dos embarques de exportação que NÃO tiveram envio de pré-alerta:</h4></td></tr><tr><td>{{lista}}</td></tr></table>',
                ['lista' => self::tag('Tabela das reservas, ou o aviso de que nenhuma foi encontrada', '<table border="1"><tr><th>Booking</th></tr><tr><td>ABC123</td></tr></table>', true)],
            ],
            Notice::VesselSchedule => [
                'Programação de Navios: {{data}}',
                '<table width="100%" border="0"><tr bgcolor="#7e0001"><td></td></tr><tr><td><h4>Segue abaixo relação dos navios com saída prevista até o dia {{data}}:</h4></td></tr><tr><td>{{lista}}</td></tr></table>',
                ['data' => self::tag('Dia do relatório', '03/12/2026'), 'lista' => self::tag('Tabela das reservas, ou o aviso de que nenhuma foi encontrada', '<table border="1"><tr><th>Booking</th></tr><tr><td>ABC123</td></tr></table>', true)],
            ],
            Notice::VesselsByPort => [
                'Relação de Navios x Porto {{porto}}',
                '<p>Segue abaixo a relação de Navios que irão embarcar nos próximos 14 dias para o porto de {{porto}}</p>{{lista}}',
                ['porto' => self::tag('Porto de origem', 'Santos'), 'lista' => self::tag('Tabela dos navios e bookings do porto', '<table border="1"><tr><th>Santos</th></tr></table>', true)],
            ],
            Notice::ExportExpenseChanges => [
                'Alterações em Exportações',
                '<h1>Alterações em Exportações</h1>{{lista}}',
                ['lista' => self::tag('Tabela das despesas, ou o aviso de que nenhuma foi encontrada', '<table border="1"><tr><th>Booking</th></tr><tr><td>ABC123</td></tr></table>', true)],
            ],
            Notice::ClientReportAgro, Notice::ClientReportBenoit, Notice::ClientReportCenterlux, Notice::ClientReportFcc, Notice::ClientReportKilling, Notice::ClientReportSoprano, Notice::ClientReportSopranoDiscount => [
                'Relação de Reservas {{cliente}}',
                '<p>Bom dia. Segue abaixo as reservas {{situacao}} da empresa {{cliente}} {{periodo}}.</p>{{lista}}{{resumo}}',
                ['cliente' => self::tag('Cliente', 'Soprano'), 'situacao' => self::tag('Embarcadas ou pagas', 'embarcadas'), 'periodo' => self::tag('Período', 'no mês anterior'), 'lista' => self::tag('Tabela das reservas', '<table border="1"><tr><th>FATURA/RESERVA</th></tr></table>', true), 'resumo' => self::tag('Total de containers e desconto', '<p>Houve um total de 10 containers embarcados.</p>', true)],
            ],
            Notice::BenoitMonthlyReport => [
                'BENOIT - EMBARQUES CONFIRMADOS {{mes}}',
                '<p>Prezado cliente,</p><p>Segue abaixo relatório de embarques confirmados no período de {{inicio}} a {{fim}}.</p>{{lista}}',
                ['mes' => self::tag('Mês anterior', 'NOVEMBRO/2026'), 'inicio' => self::tag('Primeiro dia', '01/11/2026'), 'fim' => self::tag('Último dia', '30/11/2026'), 'lista' => self::tag('Tabela das reservas', '<table border="1"><tr><th>Reserva</th></tr></table>', true)],
            ],
            Notice::BenoitWeeklyReport => [
                'BENOIT - EMBARQUES PREVISTOS: {{inicio}} - {{fim}}',
                '<p>Prezado cliente,</p><p>Segue abaixo relatório de embarques previstos para sair no período de {{inicio}} a {{fim}}.</p>{{lista}}',
                ['inicio' => self::tag('Primeiro dia', '09/12/2026'), 'fim' => self::tag('Último dia', '16/12/2026'), 'lista' => self::tag('Tabela das reservas', '<table border="1"><tr><th>Reserva</th></tr></table>', true)],
            ],
            Notice::OderichArrivalsReport => [
                'Embarques da Oderich Previstos para Chegar',
                '<table width="1024" border="0"><tr><td>{{lista}}</td></tr></table>',
                ['lista' => self::tag('Tabela das reservas', '<table border="1"><tr><th>Cliente</th></tr></table>', true)],
            ],
            Notice::ClientShipmentMap => [
                '[MAPA DE RESERVAS]  {{cliente}} {{data}}',
                '<p>Bom dia.<br/>Você está recebendo este relatório para auxiliar no controle e acompanhamento de seus embarques.</p><p>Atenciosamente, DMF Logistics</p>',
                ['cliente' => self::tag('Nome do cliente', 'Soprano'), 'data' => self::tag('Dia do envio', '03/12/2026')],
            ],
            Notice::BeeShipmentReport => [
                'DMF Logistics: Shipment Report - BEE LOGISTICS CORPORATION',
                '<table width="960" border="0"><tr bgcolor="#7e0001"><td></td></tr><tr><td><h3>Shipment Report</h3></td></tr><tr><td><br/> Enclosed to this message you will find our  Shipment Report.<br/> This report is related to the company <strong>BEE LOGISTICS CORPORATION</strong>.<br/> <br/>Our company is proud to work with you. Thank you for choosing us.<br/> <br/><br/>Regards,<br/> DMF Logistics Team <br/> <br/></td></tr></table>',
                [],
            ],
            Notice::CommercialFollowUpExport => [
                'Follow Up Comercial Exportacao - {{data}}',
                '<p>Boa noite!</p><p>Segue abaixo histórico de contatos Comercial Exportação.</p>{{lista}}',
                ['data' => self::tag('Dia do relatório', '03/12/2026'), 'lista' => self::tag('Tabela dos follow ups, ou o aviso de que nenhum foi registrado', '<table border="1"><tr><th>Responsável</th></tr><tr><td>Joana</td></tr></table>', true)],
            ],
            Notice::CommercialFollowUpImport => [
                'Follow Up Comercial Importação - {{data}}',
                '<p>Boa noite!</p><p>Segue abaixo histórico de contatos Comercial Importação.</p>{{lista}}',
                ['data' => self::tag('Dia do relatório', '03/12/2026'), 'lista' => self::tag('Tabela dos follow ups, ou o aviso de que nenhum foi registrado', '<table border="1"><tr><th>Responsável</th></tr><tr><td>Joana</td></tr></table>', true)],
            ],
            Notice::DailyExportReport => [
                'EXPORT REPORT - {{data_hora}}',
                '<table width="926px" border="0"><tr bgcolor="#eceef1"><td></td></tr><tr><td><font face="Arial" color="black"><h3>Relatório de Reservas EXPORT {{data}}</h3></font></td></tr><tr><td>{{lista}}</td></tr></table>',
                ['data' => self::tag('Dia do relatório', '03/12/2026'), 'data_hora' => self::tag('Data e hora do envio', '03/12/2026 14:00'), 'lista' => self::tag('Seções de reservas calculadas pela rotina', '<table border="1"><tr><th>Cliente</th></tr><tr><td>Cliente Exemplo</td></tr></table>', true)],
            ],
            Notice::DailyImportReport => [
                'IMPORT REPORT - {{data_hora}}',
                '<table width="926px" border="0"><tr bgcolor="#eceef1"><td></td></tr><tr><td><font face="Arial" color="black"><h3>Relatório de Reservas IMPO {{data}}</h3></font></td></tr><tr><td>{{lista}}</td></tr></table>',
                ['data' => self::tag('Dia do relatório', '03/12/2026'), 'data_hora' => self::tag('Data e hora do envio', '03/12/2026 14:00'), 'lista' => self::tag('Seções de reservas calculadas pela rotina', '<table border="1"><tr><th>Cliente</th></tr><tr><td>Cliente Exemplo</td></tr></table>', true)],
            ],
            Notice::ClientShipmentReport => [
                'DMF Logistics: Shipment Report - {{cliente}}',
                '<table width="960px"><tr><td><h3>Shipment Report</h3></td></tr><tr><td><font face="Arial"><br/> Enclosed to this message you will find our Shipment Report.<br/> This report is related to the company <strong>{{cliente}}</strong>.<br/> <br/>Our company is proud to work with you. Thank you for choosing us.<br/> <br/><br/>Regards, <br/> DMF Logistics Team <br/> <br/></font></td></tr><tr><td>{{lista}}</td></tr></table>',
                ['cliente' => self::tag('Nome do cliente', 'Cliente Exemplo'), 'lista' => self::tag('Tabela de reservas e totais, calculada pela rotina', '<table border="0"><tr><th>Booking</th></tr><tr><td>BKG123</td></tr></table>', true)],
            ],
            Notice::ImportDocuments => [
                '[DOCUMENTOS] Novo Embarque - {{reserva}} // Cnee: {{importador}}',
                '<table><tr><td><img src="{{logo}}"/></td></tr><tr><td>Segue em anexo documentos da reserva.</td></tr><tr style="height:15px;"></tr><tr><td><table><tr><th style="white-space: nowrap" align="left">Cliente:</th><td>{{cliente}}</td></tr><tr><th style="white-space: nowrap" align="left">Reserva:</th><td>{{reserva}}</td></tr><tr><th style="white-space: nowrap" align="left">Invoice:</th><td>{{invoice}}</td></tr><tr><th style="white-space: nowrap" align="left">Origem:</th><td>{{porto_origem}}</td></tr><tr><th style="white-space: nowrap" align="left">Destino:</th><td>{{porto_destino}}</td></tr><tr><th style="white-space: nowrap" align="left">Agente:</th><td>{{agente}}</td></tr><tr><th style="white-space: nowrap" align="left">Shipper:</th><td>{{exportador}}</td></tr><tr><th style="white-space: nowrap" align="left">Cnee:</th><td>{{importador}}</td></tr></table></td></tr><tr style="height:15px;"></tr><tr><td><hr/></td></tr></table>',
                ['cliente' => self::tag('Cliente da reserva', 'Cliente Exemplo'), 'invoice' => self::tag('Invoice', 'INV123'), 'exportador' => self::tag('Exportador (shipper)', 'Exportador Exemplo')],
            ],
            Notice::CnpjReviews => ['[Aviso] Consultas de Clientes', '<h3>Gentileza verificar as consultas abaixo</h3>{{lista}}', ['lista' => $list]],
            Notice::BlockedUsers => ['[AVISO] Usuarios Bloqueados!', '<p>Os seguintes usuarios do sistema estão bloqueados!</p>{{lista}}', ['lista' => $list]],
            Notice::NewAgents => ['Novos Agentes cadastrados no sistema', '<p><b>Tabela de agentes cadastrados no dia {{data}}.</b></p>{{lista}}', ['data' => self::tag('Dia do cadastro', '09/11/2026'), 'lista' => $list]],
            Notice::ClientRestrictions => ['[RELATÓRIO] Clientes com tratamento especial', '{{lista}}', ['lista' => self::tag('Tabelas de restrições parciais e totais, ou o aviso de que não há clientes com tratamento especial', '<p>Nenhum cliente com tratamento especial</p>', true)]],
            Notice::NoInsurance => ['[Aviso] Relação de Embarques sem seguro contratado', '{{lista}}', ['lista' => $list]],
            Notice::MissingPolicy => ['[Aviso] Embarques sem Apólice de Seguro Cadastradas', '<h3>As seguintes reservas não tem Apólice de Seguro cadastradas:</h3>{{lista}}', ['lista' => $list]],
            Notice::InsuranceWithoutValues => ['[Aviso] Seguros sem valores', '<h3>As seguintes reservas com data prevista de embarque próxima e não possuem valores</h3>{{lista}}', ['lista' => $list]],
            Notice::MercanteMissing => [
                'DMF Logistics: Relação de Reservas sem Mercante - {{despachante}}',
                '<p>Bom dia!</p><p>Segue abaixo a relação de reservas previstas para chegar nos próximos dias e que ainda não tem CE Mercante informado.</p><p>Favor nos informar, assim que possível, o número do CE Mercante para adicionarmos ao sistema.</p><p>Att.,</p><p>DMF Logistics</p>{{lista}}',
                ['despachante' => self::tag('Nome do despachante (ou "Despachante não definido")', 'Despachante Exemplo'), 'lista' => $list],
            ],
            Notice::MercanteValidity => ['[Aviso] Validade de registro expirando - MERCANTE', '{{lista}}', ['lista' => $list]],
            Notice::DesiredEtaMismatch => ['Relação de Embarques com ETA Desejado discrepante (3 dias+)', '{{lista}}', ['lista' => $list]],
            Notice::BrokerWithoutContact => ['Despachante sem Dados de Contato', '<h3>Despachantes sem Dados de Contato</h3><p>Os Despachantes abaixo estão sem dados de contato</p>{{lista}}', ['lista' => $list]],
            Notice::MblApprovalPending => [
                'Relação de MBL pendentes de aprovação',
                '<img src="{{logo}}"/><p>Segue abaixo relação de reservas que possuem MBL pendentes de aprovação.</p>{{lista}}<hr/>',
                ['lista' => $list],
            ],
            Notice::DirectBlWithoutMbl => ['[Aviso] Embarques com BL Direto sem MBL Salvo', '<h3>Os seguintes embarques tem BL Direto e ainda não tem MBL salvo:</h3>{{lista}}', ['lista' => $list]],
            Notice::OriginalBlReminder => [
                '[Lembrete] BL Original: {{reserva}}/{{invoice}}{{assunto_importador}}',
                '<p>Olá!</p><p>Esta mensagem é apenas um lembrete de que sua carga  sob nossa referência {{reserva}} e sua referência {{invoice}} está prevista para chegar no dia {{data_chegada}}</p><p>Você já recebeu o BL original físico para os procedimentos de liberação?</p><p>Caso tenha alguma dúvida, nossa equipe de documentação poderá ajudar. Envie um e-mail para docimportacao@dmflog.com.br ou ligue para (51) 3717-8202 / (51) 3717-8222.</p>',
                ['invoice' => self::tag('Referência (invoice) do cliente', 'INV123'), 'assunto_importador' => self::tag('" - importador" no assunto (em branco sem importador)', ' - Importador Exemplo')],
            ],
            Notice::DraftDeadline => ['[Aviso] Dead Line Draft Armador', '<h3>Dead Line Draft Armador</h3><p>Favor notar abaixo a relação de Embarques com Dead Line de Draft próximo</p>{{lista}}', ['lista' => self::tag('Reservas por porto e navio, calculadas pela rotina', '<h3>Porto: Santos</h3><h4>Navio: Navio Exemplo</h4><ul><li>Booking: BKG123</li></ul>', true)]],
            Notice::DraftReadiness => ['[Aviso] Prontidão de Draft', '<p>Abaixo relação de reservas com deadline de draft do armador vencendo no dia de hoje e que não tem o HBL informado:</p>{{lista}}', ['lista' => $list]],
            Notice::TemperatureLetterDeadline => [
                '[Aviso] Deadline Carta Temperatura',
                self::LOGO_BAR.'<h3>Deadline Carta Temperatura</h3><p>Os seguintes embarques possuem Dead Line Carta Temperatura para o dia {{data}}</p>{{lista}}',
                ['data' => self::tag('Dia do deadline', '19/11/2026'), 'lista' => self::tag('Reservas e exportadores, calculados pela rotina', '<ul><li>BKG123 - Exportador Exemplo</li></ul>', true)],
            ],
            Notice::ReeferDivergence => ['[Aviso] Temperatura REEFER divergente', '{{lista}}', ['lista' => self::tag('Tabelas de temperaturas por cliente, calculadas pela rotina', '<h3>Cliente Exemplo</h3><table border="1"><tr><th>Reserva</th></tr><tr><td>BKG123</td></tr></table>', true)]],
            Notice::DemurrageOverdue => self::demurrageList('[Aviso] Containers Sem Data de Devolução +20 dias', 'Os seguintes containers estão há mais de 20 dias sem a data de devolucão.'),
            Notice::DemurrageSellers => self::demurrageList('[Aviso] Containers Sem Data de Devolução +20 dias - Clientes: {{vendedor}}', 'Os seguintes containers estão há mais de 20 dias sem a data de devolucão.', tags: ['vendedor' => self::tag('Nome do vendedor', 'Vendedor Exemplo')]),
            Notice::FreeTimeHalfUsed => self::demurrageList('[Aviso] Embarques com 50% ou mais de free time utilizado', 'Abaixo relação de reservas cujo free time já passou da metade:'),
            Notice::DemurrageList => self::demurrageList('[Aviso] Relação de Equipamentos sem Guia de Devolução', 'Os containers abaixo encontram-se como não devolvidos em nosso sistema.', '<h3>Equipamentos vazios não devolvidos</h3>'),
            Notice::DemurrageClients => self::demurrageClient(
                '[Aviso] Equipamentos sem Guia de Devolução: {{reserva}}{{invoice}} / {{importador}}',
                'Equipamentos vazios não devolvidos / <i>Empty equipments marked as not returned</i>',
                'Os containers abaixo encontram-se como não devolvidos em nosso sistema. Caso já tenha sido efetuada a devolução dos mesmos, por gentileza, envie cópia da guia de devolução para info_demurrage@dmflog.com.br, para que possamos efetuar a devida baixa.<br><br><i>The follow equipments are marked as not returned in our system. In case those equipments were already returned we kindly asked that you please send us a copy of the return receipt to info_demurrage@dmflog.com.br, so we can  keep our system up to date.</i>',
                true,
            ),
            Notice::FreeTimeEnding => self::demurrageClient(
                '[Aviso] Free-time demurrage próximo a expirar: {{reserva}}{{invoice}} / {{importador}}',
                'Free-time Demurrage próximo a expirar / <i>Free-time demurrage is near to expire</i>',
                'Os containers abaixo encontram-se como não devolvidos em nosso sistema e o prazo de free-time está próximo de encerrar. Caso já tenha sido efetuada a devolução dos mesmos, por gentileza, nos enviar cópia da guia de devolução para que possamos efetuar a devida baixa.<br><br><i>The follow equipments are marked as not returned in our system and the free-time demurrage is near to expire. In case those equipments were already returned we kindly ask you to please send us a copy of the return receipt, so we can keep our system updated.</i>',
                false,
            ),
        };

        $tags = [...self::bookingTags(), ...self::logoTag($body), ...$tags];

        return compact('subject', 'body', 'tags');
    }

    /** Faixa vermelha com o logo no topo do e-mail, como os avisos do legado (EmailImages 'logo-dmf'). */
    public const LOGO_BAR = '<table width="960" border="0"><tr bgcolor="#7e0001"><td><img src="{{logo}}"/></td></tr></table>';

    /** Faixa vermelha com o telefone no fim do e-mail, como os avisos do legado. */
    public const FOOTER_BAR = '<table width="960" border="0"><tr bgcolor="#7e0001"><td><center><font face="Arial" color="white">DMF Logistics do Brasil - www.dmflog.com.br - +55 51 3717-8200 </font></center></td></tr></table>';

    /** @return array<string, array{label: string, sample: string, html: bool}> a variável {{logo}}, quando o corpo usa */
    private static function logoTag(string $body): array
    {
        return str_contains($body, '{{logo}}') ? ['logo' => self::tag('Endereço da imagem do cabeçalho', 'https://exemplo.local/images/email/logo.png')] : [];
    }

    /** @return array{0: string, 1: string, 2: array<string, array{label: string, sample: string, html: bool}>} */
    private static function agentFreightInvoice(): array
    {
        $rows = collect(['Booking' => 'reserva', 'House BL' => 'hbl', 'Master BL' => 'mbl', 'Shipper' => 'exportador', 'Consignee' => 'importador', 'Port of loading' => 'origem', 'Port of discharge' => 'destino', 'Ocean freight' => 'frete'])
            ->map(fn (string $tag, string $label) => '<tr><th align="left"><font face="Arial">'.$label.'</font></th><td><font face="Arial">{{'.$tag.'}}</font></td></tr>')
            ->implode('');

        return [
            'DMF Logistics: Freight Invoice request | {{reserva}}{{assunto_hbl}}',
            '<p><font face="Arial">{{saudacao}}</font></p>'
                .'<p><font face="Arial">In order to make sure cnee is billed in due time and payment from cnee is not left for the last minute causing delays to the release at destination; please upload your invoice billing cnee using the button below.</font></p>'
                .'{{botao}}'
                .'<p><font face="Arial" size="2" color="#666666">If the button does not open, copy this address into your browser:<br />{{link}}</font></p>'
                .'<table cellpadding="4" cellspacing="0" border="0">'.$rows.'</table>',
            [
                'saudacao' => self::tag('Saudação com o nome dos contatos ("Dear all," acima de 3)', 'Dear Ana,'),
                'botao' => self::tag('Botão de upload da invoice', '<a href="#">Upload invoice file</a>', true),
                'link' => self::tag('Endereço da página de upload', 'https://exemplo.local/freight-invoice/abc123'),
                'assunto_hbl' => self::tag('" | HBL ..." no assunto (em branco sem HBL)', ' | HBL HBL123'),
                'exportador' => self::tag('Exportador do embarque (Shipper)', 'Exportador Exemplo'),
                'origem' => self::tag('Porto de origem com o país', 'Hamburg (Alemanha)'),
                'destino' => self::tag('Porto de destino com o país', 'Santos (Brasil)'),
                'frete' => self::tag('Billing do ocean freight (PP, PA)', 'PP'),
            ],
        ];
    }

    /** @return array<string, array{label: string, sample: string, html: bool}> variáveis prontas da reserva (BookingTags) */
    public static function bookingTags(): array
    {
        return array_map(fn (array $tag) => self::tag($tag[0], $tag[1]), BookingTags::TAGS);
    }

    /** @return array{label: string, sample: string, html: bool} */
    public static function tag(string $label, string $sample, bool $html = false): array
    {
        return ['label' => $label, 'sample' => $sample, 'html' => $html];
    }

    /** @return array{0: string, 1: string, 2: array<string, array{label: string, sample: string, html: bool}>} */
    private static function controlePa(string $subject, string $intro): array
    {
        return [$subject, $intro.'{{lista}}', ['lista' => self::tag('Tabela de reservas calculada pela rotina', '<table border="1"><tr><th>Reserva</th></tr><tr><td>BKG123</td></tr></table>', true)]];
    }

    /** @return array{0: string, 1: string, 2: array<string, array{label: string, sample: string, html: bool}>} */
    private static function amsMissing(string $subject, string $intro): array
    {
        return [$subject, '<h3>'.$intro.'</h3>{{lista}}', ['lista' => self::tag('Tabela de reservas calculada pela rotina', '<table border="1"><tr><th>Reserva</th><th>Cliente</th><th>ETD</th></tr><tr><td>BKG123</td><td>Cliente Exemplo</td><td>20/11/2026</td></tr></table>', true)]];
    }

    /** @return array{0: string, 1: string, 2: array<string, array{label: string, sample: string, html: bool}>} */
    private static function amsReminder(string $destination): array
    {
        return [
            "DMF Brazil - Shipment Registration to {$destination}: {{reserva}} - {{hbl}} -  [Reminder #{{dias}}]",
            SendAms::INTRO.'{{dados}}',
            ['dias' => self::tag('Dias desde o envio do registro', '3'), 'dados' => self::tag('Tabela com os dados do embarque e os containers', '<table><tr><th align="left">Booking</th><td>BKG123</td></tr></table>', true)],
        ];
    }

    /** @return array{0: string, 1: string, 2: array<string, array{label: string, sample: string, html: bool}>} */
    private static function demurrageList(string $subject, string $intro, string $title = '', array $tags = []): array
    {
        return [$subject, $title.'<p>'.$intro.'</p>{{lista}}', [...$tags, 'lista' => self::tag('Tabela de containers calculada pela rotina', '<table border="1"><tr><th>Container</th><th>Reserva</th></tr><tr><td>MSKU1234567</td><td>BKG123</td></tr></table>', true)]];
    }

    /** @return array{0: string, 1: string, 2: array<string, array{label: string, sample: string, html: bool}>} aviso bilíngue ao cliente (português e inglês) */
    private static function demurrageClient(string $subject, string $title, string $intro, bool $withHistory): array
    {
        $body = '<table width="960" border="0"><tr bgcolor="#7e0001"><td><img src="{{logo}}"/></td></tr>'
            .'<tr><td><h3><font face="Arial" color="black">'.$title.'</font></h3></td></tr>'
            .'<tr><td>'.$intro.'<br><br>{{identificacao}}<ul>{{lista}}</ul>'
            .'<br>O Armador NÃO está concedendo desconto/isenção de demurrage.<br>O Armador ESTÁ cobrando taxas de avaria. Atenção e cuidado no manuseio da(s) unidade(s).'
            .'<br><br><i>The Carrier is NOT giving discount or waived for demurrage fees. Return your(s) container(s) within the free time in order to avoid extra costs.</i>'
            .'<br><i>The Carrier is charging container damage fees. Attention and careful at handling of(s) unit(s).</i>'
            .'<br><br>AVISO: Está é uma mensagem gerada automaticamente.<br><br><i>NOTICE: This is an automatic generated message.</i></td></tr>'
            .'<tr bgcolor="#7e0001"><td><center><font face="Arial" color="white">DMF Logistics do Brasil - www.dmflog.com.br - +55 51 3717-8200</font></center></td></tr></table>'
            .($withHistory ? '{{historico}}' : '');

        return [$subject, $body, [
            'invoice' => self::tag('" / invoice" no assunto (em branco sem invoice)', ' / INV123'),
            'logo' => self::tag('Endereço da imagem do cabeçalho', 'https://exemplo.local/images/email/logo_head.png'),
            'identificacao' => self::tag('Booking, invoice e house BL da reserva', '<b>Booking:</b> BKG123  <b>Invoice:</b> INV123', true),
            'lista' => self::tag('Tabela de equipamentos calculada pela rotina', '<table border="1"><tr><th>Equipment</th><th>Arrival Date</th><th>Free Time</th></tr><tr><td>MSKU1234567</td><td>20/11/2026</td><td>7</td></tr></table>', true),
            ...($withHistory ? ['historico' => self::tag('Eventos da reserva, se o cliente recebe o histórico completo', '<table><tr><th colspan="2">Eventos/Events</th></tr></table>', true)] : []),
        ]];
    }
}
