<?php

namespace App\Actions\Notices;

use App\Enums\Alert;

/**
 * Texto padrão (assunto e corpo com {{variáveis}}) de cada alerta do sistema, como o ponto de disparo o montava; a tela de edição
 * do e-mail grava a troca em notice_settings. "html" marca as variáveis que levam HTML pronto (não são escapadas).
 */
class AlertTexts
{
    /** @return array{0: string, 1: string, 2: array<string, array{label: string, sample: string, html: bool}>} assunto, corpo e variáveis (fora as da reserva) */
    public static function for(Alert $alert): array
    {
        $tag = NoticeTexts::tag(...);
        $client = $tag('Cliente', 'Cliente Exemplo');
        $user = $tag('Usuário', 'Maria');
        $justification = $tag('Justificativa', 'Justificativa de exemplo', true);
        $message = $tag('Mensagem calculada pelo sistema', '<p>Texto de exemplo</p>', true);
        $title = $tag('Título calculado pelo sistema', 'Título de exemplo');
        $details = $tag('Detalhes calculados pelo sistema', '<table border="1"><tr><th>Item</th><td>Valor</td></tr></table>', true);
        $table = $tag('Tabela calculada pelo sistema', '<table border="1"><tr><th>Reserva</th><th>Cliente</th></tr><tr><td>BKG123</td><td>Cliente Exemplo</td></tr></table>', true);
        $datetime = $tag('Data e hora', '18/11/2026 14:30:00');
        $plural = $tag('"s" quando há mais de um documento (em branco no singular)', 's');
        $type = $tag('Tipo da cobrança no assunto (em branco na cobrança comum)', ' - DEMURRAGE');
        $invoice = $tag('Invoice da reserva', 'INV-123');

        return match ($alert) {
            Alert::NfseNotIssued => [
                'DMF Logistics: {{quantidade}} NFSe(s) não emitida(s) na geração da instrução de cobrança',
                'As reservas abaixo não tiveram NFSe emitida automaticamente. Quando a cobrança está em branco, a IC não foi gerada (CNPJ/CPF do tomador inválido ou ausente) e o cron tentará novamente após a correção do Consignee/Shipper do BL. Se a IC já existir, corrija os dados e reemita a NFSe na cobrança.<br/><br/>{{lista}}',
                ['quantidade' => $tag('Quantidade de reservas', '2'), 'lista' => $table],
            ],
            Alert::ReceiptDeleted => ['Recibo/Declaração Excluída', '{{mensagem}}', ['mensagem' => $tag('Texto do histórico da exclusão', 'Recibo excluído por Maria.')]],
            Alert::ChargeDeleted => ['Cobranca Excluída', '{{mensagem}}', ['mensagem' => $tag('Texto do histórico da exclusão', 'Cobrança excluída por Maria.')]],
            Alert::ChargeItemsDeleted => [
                'DMF Logistics: Exclusão de despesas na IC #{{ic}}{{reserva_assunto}}',
                '<p>Usuário <strong>{{usuario}}</strong> excluiu despesa(s) da instrução de cobrança <strong>#{{ic}}</strong>{{reserva_texto}} em {{data_hora}}.</p><p><strong>Justificativa:</strong> {{justificativa}}</p>{{tabela}}'
                    .'<p><strong>Total anterior:</strong> R$ {{total_anterior}}<br /><strong>Total atual:</strong> R$ {{total}}<br /><strong>IOF atual:</strong> R$ {{iof}}</p><p><strong>Histórico registrado na IC:</strong><br />{{historico}}</p>{{aviso_nfse}}',
                [
                    'ic' => $tag('Número da IC', '1234'),
                    'reserva_assunto' => $tag('" — reserva" no assunto (em branco sem reserva)', ' — BKG123'),
                    'reserva_texto' => $tag('"(reserva ...)" no texto (em branco sem reserva)', ' (reserva <strong>BKG123</strong>)', true),
                    'usuario' => $user,
                    'data_hora' => $datetime,
                    'justificativa' => $tag('Justificativa', 'Lançada em duplicidade'),
                    'tabela' => $tag('Tabela das despesas excluídas', '<table border="1"><tr><th>Despesa</th><th>Valor (R$)</th></tr><tr><td>Frete</td><td>R$ 100,00</td></tr></table>', true),
                    'total_anterior' => $tag('Total da IC antes da exclusão', '1.000,00'),
                    'total' => $tag('Total atual da IC', '900,00'),
                    'iof' => $tag('IOF atual da IC', '3,15'),
                    'historico' => $tag('Histórico registrado na IC', 'Despesa excluída', true),
                    'aviso_nfse' => $tag('Aviso de NFS-e autorizada (só aparece quando a IC tem NFS-e)', '<p style="color:#a94442;"><strong>Atenção:</strong> esta IC possui NFS-e autorizada.</p>', true),
                ],
            ],
            Alert::ReceiptsSent => [
                'DMF Logistics: Recibo{{s}} de Pagamento {{tipo}}: {{reserva}} - {{invoice}} - {{cliente}}',
                '<table width="960px" border="0"><tr bgcolor="#7e0001"><td></td></tr><tr><td><h3><font face="Arial" color="black">Recibo{{s}} de Pagamento </font></h3></td></tr>'
                    .'<tr><td><font face="Arial"><strong>Cliente</strong><br/><br/> Em anexo você encontrará {{recibos}} de Pagamento {{gerados}} através de nosso sistema.<br/>{{aviso_nfse}}<br/> <br/><br/>Atenciosamente,<br/> Equipe da DMF Logistics <br/> <br/></font></td></tr></table>',
                [
                    's' => $plural,
                    'tipo' => $type,
                    'invoice' => $invoice,
                    'cliente' => $client,
                    'recibos' => $tag('"os Recibos Originais" ou "o Recibo Original"', 'os Recibos Originais'),
                    'gerados' => $tag('"gerados" ou "gerado"', 'gerados'),
                    'aviso_nfse' => $tag('Aviso de que a NFS-e vai em e-mail separado (só aparece quando ela ainda não foi enviada)', '<br/>A NFS-e correspondente será enviada em e-mail separado, assim que autorizada.<br/>', true),
                ],
            ],
            Alert::BoletoDeclarationSent => [
                'DMF Logistics: Demonstrativo de Baixa do Boleto Bancário{{tipo}}: {{reserva}} - {{invoice}} - {{cliente}}',
                '<table width="960px" border="0"><tr bgcolor="#7e0001"><td></td></tr><tr><td><h3><font face="Arial" color="black">Demonstrativo de Baixa do Boleto Bancário </font></h3></td></tr>'
                    .'<tr><td><font face="Arial"><strong>Cliente</strong><br/><br/> Em anexo você encontrará o Demonstrativo dos Valores pertinentes ao Boleto Bancário gerado através de nosso sistema.<br/><br/> <br/><br/>Atenciosamente,<br/> Equipe da DMF Logistics <br/> <br/></font></td></tr></table>',
                ['tipo' => $type, 'invoice' => $invoice, 'cliente' => $tag('Cliente com o CNPJ', 'Cliente Exemplo (00.000.000/0001-00)')],
            ],
            Alert::NfseAuthorized => [
                'DMF Logistics: NFS-e Autorizada{{s}}{{tipo}}: {{reserva}} - {{invoice}} - {{cliente}}',
                '<table width="960px" border="0"><tr bgcolor="#7e0001"><td></td></tr><tr><td><h3><font face="Arial" color="black">NFS-e Autorizada{{s}}</font></h3></td></tr>'
                    .'<tr><td><font face="Arial"><strong>Cliente</strong><br/><br/>{{introducao}}<br/>{{notas}}<br/>{{anexos}}<br/><br/><br/>Atenciosamente,<br/> Equipe da DMF Logistics <br/><br/></font></td></tr></table>',
                [
                    's' => $plural,
                    'tipo' => $type,
                    'invoice' => $invoice,
                    'cliente' => $client,
                    'introducao' => $tag('Frase de abertura (singular ou plural)', 'Segue a NFS-e autorizada referente ao pagamento do processo abaixo.'),
                    'notas' => $tag('Dados de cada NFS-e: referência, chave de acesso, link de validação e valor', '<br/>Referência DMF: <strong>INV-123</strong><br/>', true),
                    'anexos' => $tag('Frase sobre os arquivos em anexo (singular ou plural)', 'O XML e o PDF DANFSe da nota seguem em anexo.'),
                ],
            ],
            Alert::NfseAuthorizedWithInstruction => [
                'DMF Logistics: Instrução de Cobrança e NFS-e Autorizada{{s}}{{tipo}}: {{reserva}} - {{invoice}} - {{cliente}}',
                '<table width="960px" border="0"><tr bgcolor="#7e0001"><td>&nbsp;</td></tr>{{saudacao}}<tr><td><h3><font face="Arial" color="black">Instrução de Cobrança e NFS-e Autorizada{{s}}</font></h3></td></tr>{{secoes}}'
                    .'<tr><td><hr/></td></tr><tr><td><h3><font face="Arial" color="black">NFS-e Autorizada{{s}}</font></h3></td></tr>'
                    .'<tr><td><font face="Arial">{{anexos}}{{notas}}<br/><br/>Atenciosamente,<br/>Departamento Financeiro<br/><br/></font></td></tr>'
                    .'<tr bgcolor="#7e0001"><td><center><font face="Arial" color="white">DMF Logistics do Brasil - www.dmflog.com.br - +55 51 3717-8200 </font></center></td></tr></table>',
                [
                    's' => $plural,
                    'tipo' => $type,
                    'invoice' => $invoice,
                    'cliente' => $client,
                    'saudacao' => $tag('"Prezado Cliente," (em branco para o cliente com exceção)', '<tr><td><font face="Arial"><strong>Prezado Cliente,</strong></font></td></tr>', true),
                    'secoes' => $tag('Seções da instrução de cobrança (textos do cadastro "Textos de E-mail (IC)")', '<tr><td>Instrução de cobrança</td></tr>', true),
                    'anexos' => $tag('Frases sobre os arquivos em anexo: NFS-e, IC e boletos', 'Em anexo também encontra-se a NFS-e autorizada (XML e PDF DANFSe) referente ao processo abaixo.<br/>', true),
                    'notas' => $tag('Dados de cada NFS-e: referência, chave de acesso, link de validação e valor', '<br/>Referência DMF: <strong>INV-123</strong><br/>', true),
                ],
            ],
            Alert::DebitNote, Alert::CreditNote => [
                'DMF Logistics: {{nota}} {{numero}} - VESSEL {{navio}} - HBL {{hbl}} - BOOKING {{reserva}}',
                '<table width="840px" border="0" bgcolor="#FFFFFF"><tr bgcolor="#7e0001"><td colspan="4">&nbsp;</td></tr><tr><td colspan="4"><font face="Arial">Please note the attached {{tipo_nota}} regarding the following shipment:</font></td></tr>'
                    .'<tr><td>ETD: </td><td>{{etd}}</td></tr><tr><td>ETA: </td><td>{{eta}}</td></tr><tr><td>Vessel:</td><td>{{navio}}</td></tr><tr><td>Ss Line: </td><td>{{armador}}</td></tr>'
                    .'<tr><td>Shipper:</td><td>{{shipper}}</td></tr><tr><td>C/nee: </td><td>{{importador}}</td></tr><tr><td>Port of Loading: </td><td>{{porto_origem}}</td></tr><tr><td>Port of Discharge: </td><td>{{porto_destino}}</td></tr>'
                    .'<tr><td>HBL: </td><td>{{hbl}}</td></tr><tr><td>MBL: </td><td>{{mbl}}</td></tr><tr><td>Freight: </td><td>{{frete}}</td></tr>'
                    .'<tr bgcolor="#640000"><td colspan="4" align="center"><font face="Arial" color="white">DMF Logistics do Brasil LTDA</font></td></tr></table>',
                self::noteTags($tag),
            ],
            Alert::NoteConversion => [
                'DMF Logistics: CONVERSÃO DE {{nota}} {{numero}} - VESSEL {{navio}} - HBL {{hbl}} - BOOKING {{reserva}}',
                NoticeTexts::LOGO_BAR.'<p>A nota gerada para este embarque precisa ser convertida para EURO</p>',
                self::noteTags($tag),
            ],
            Alert::ManualSettlement => [
                'DMF Logistics: Cobrança com Baixa Manual',
                'A cobranca do embarque {{reserva}} {{acao}}, com a seguinte justificativa e responsável: {{justificativa}}',
                ['acao' => $tag('O que aconteceu com a cobrança', 'sofreu baixa manual'), 'justificativa' => $tag('Justificativa e responsável', 'Pago por fora')],
            ],
            Alert::CurrencyRate, Alert::ChargeChecks => ['DMF Logistics: {{titulo}}', '{{mensagem}}', ['titulo' => $title, 'mensagem' => $message]],
            Alert::ChargeGeneratedManually => [
                'DMF Logistics: Cobrança gerada manualmente:{{reserva}}',
                '<p>A reserva {{reserva}} teve a cobrança gerada manualmente pelo usuario {{usuario}}.',
                ['usuario' => $user],
            ],
            Alert::ChargesGenerated => [
                'DMF Logistics: {{quantidade}} cobrança(s) gerada(s) com sucesso',
                'As seguintes cobranças foram geradas com sucesso. {{lista}}',
                ['quantidade' => $tag('Quantidade de cobranças', '3'), 'lista' => $table],
            ],
            Alert::InvoiceControlPending => ['DMF Logistics: Controle de Invoice: pendentes e aguardando arquivo', '{{lista}}', ['lista' => $table]],
            Alert::MandatoryInsuranceWaived => [
                '[Aviso] Cliente com Seguro Obrigatório sem Reserva de Seguro - {{reserva}}',
                '<h3>Seguro Obrigatório</h3><p>O cliente <b>{{cliente}}</b> possui em nosso sistema o controle de Seguro Obrigatório.</p><p>Entretanto, o usuário {{usuario}} informou que não é necessário contratar seguro para a reserva <b>{{reserva}}</b> criada no dia {{data_hora}} conforme justificativa abaixo:</p><p>Justificativa: {{justificativa}}</p>',
                ['cliente' => $client, 'usuario' => $user, 'data_hora' => $tag('Data e hora da criação', '18/11/2026 às 14:30'), 'justificativa' => $justification],
            ],
            Alert::DirectBlCollect => [
                '[Aviso] Reserva com BL DIRETO: SIM e Local Pagamento: CC - {{reserva}}',
                '<p>Gentileza notar que a reserva <strong>{{reserva}}</strong> atende as condições:</p><ul><li>BL DIRETO: Sim</li><li>Local de Pagamento do Frete: CC</li></ul><p>Solicitamos a revisão deste booking para validação das informações.</p><p><strong>Dados do Booking:</strong></p><ul><li>Booking: {{reserva}}</li><li>Cliente: {{cliente}}</li><li>Armador: {{armador}}</li><li>Porto de Destino: {{porto_destino}}</li></ul>',
                ['cliente' => $client],
            ],
            Alert::GuaranteeDepositReview => [
                'Revisão de Reserva - Depósito de Garantia: {{reserva}}',
                '<h3>Matriz de Despesas - Depósito de Garantia</h3><p>Prezado usuário.<br/>A reserva {{reserva}} teve despesas atualizadas a partir da Matriz de Despesas - Depósito de Garantia.<br/>É necessário verificar os valores de venda (S/R).</p>',
                [],
            ],
            Alert::ArrivalDivergence => [
                '[FINANCEIRO] Alerta de Alterações: {{reserva}}',
                '<p>Existe inconsistência entre as despesas da reserva e as despesas do cadastro do armador/porto. Verifique!</p>',
                [],
            ],
            Alert::Deconsolidation => ['AVISO: Desconsolidação inferior à 3 dias da atracação do navio', 'Gentileza verificar o embarque: {{reserva}}', []],
            Alert::ReleasePending => ['Nova pendência de Liberação de Embarque - {{reserva}}', 'Gentileza verificar sobre a liberação de embarque - {{reserva}}', []],
            Alert::DeparturePa => [
                'Embarque com despesas do tipo PA / {{exportador}}',
                'É necessário revisar o embarque {{reserva}}, pois existem despesas do tipo PA',
                ['exportador' => $tag('Exportador (Shipper) da reserva', 'Exportador Exemplo')],
            ],
            Alert::Momast => [
                '[DMF] Nova reserva Duroline/Stemco com embarque confirmado: {{reserva}}',
                'A reserva {{reserva}} teve seu embarque confirmado e é necessário gerar o arquivo MOMAST',
                [],
            ],
            Alert::BlExpensesReview => ['Verificar despesas - {{reserva}}', 'Favor atualizar os valores conforme os dados atualizados da carga', []],
            Alert::FreightPlaceImport, Alert::FreightPlaceExport => [
                '[ALERTA] Inconsistência de Local de Pagamento de Frete: {{reserva}}',
                '<p>Gentileza notar que há inconsistência entre a informação de local de pagamento do frete e as depesas lançadas no sistema. Gentileza verificar.</p><ul><li>Reserva: {{reserva}}</li><li>BL: {{bl}}</li><li>Cliente: {{cliente}}</li><li>Local de Pagamento do Frete (BL): {{local_bl}}</li><li>Local de Pagamento do Frete (Reserva): {{local_reserva}}</li></ul>',
                ['bl' => $tag('BL', 'HBL123'), 'cliente' => $client, 'local_bl' => $tag('Local de pagamento do frete no BL', 'CC'), 'local_reserva' => $tag('Local de pagamento do frete na reserva', 'PP')],
            ],
            Alert::LclVolume => [
                'Volume de LCL divergente entre Reserva e Draft: {{reserva}} - {{bl}} - {{cliente}}',
                '<p>O volume do equipamento LCL no BL {{bl}} está divergente do que foi informado na reserva. Gentileza verificar!</p><p>Equipamentos no Draft {{bl}}</p>{{equipamentos_draft}}<p>Equipamentos na Reserva {{reserva}}</p>{{equipamentos_reserva}}',
                [
                    'bl' => $tag('BL', 'HBL123'),
                    'cliente' => $client,
                    'equipamentos_draft' => $tag('Equipamentos do draft', '<ul><li>LCL1 - 2.5</li></ul>', true),
                    'equipamentos_reserva' => $tag('Equipamentos da reserva', '<ul><li>LCL - 3,00</li></ul>', true),
                ],
            ],
            Alert::LclNotes => [
                '[FINANCEIRO] Alerta de Alterações - LCL: {{reserva}}',
                '<p>O embarque {{reserva}} possui Notas Cadastradas e os dados do Container foram atualizados</p>',
                [],
            ],
            Alert::ReeferTemperature => [
                '[Aviso] Temperatura REEFER divergente - {{reserva}}',
                '<p>Foi identificada divergência entre a temperatura informada na <strong>reserva</strong> e na <strong>aprovação de BL</strong> para o booking <strong>{{reserva}}</strong>:</p><table cellpadding="0" cellspacing="0" border="0"><tr><td valign="top" style="padding-right: 16px"><p>Reserva:</p>{{tabela_reserva}}</td><td valign="top"><p>Aprovação de BL:</p>{{tabela_bl}}</td></tr></table><p>Solicitamos a revisão deste booking para validação das informações.</p>',
                ['tabela_reserva' => $tag('Temperaturas da reserva', '<table border="1"><tr><th>equipamento</th><th>temperatura</th></tr></table>', true), 'tabela_bl' => $tag('Temperaturas da aprovação de BL', '<table border="1"><tr><th>equipamento</th><th>temperatura</th></tr></table>', true)],
            ],
            Alert::InsuredBookingCancelled => [
                'AVISO! Cancelamento de Reserva com Seguro',
                'A reserva {{reserva}} foi cancelada, gentileza verificar, pois existe seguro adicionado.<br/><br/>Segue a justificativa do cancelamento:<br/>{{justificativa}}',
                ['justificativa' => $justification],
            ],
            Alert::ExpenseChangedWithNotes => [
                '[FINANCEIRO] Alerta de Alterações: {{reserva}}',
                '<p>A seguinte despesa foi alterada: {{despesa}}</p><p>O embarque {{reserva}} possui Notas Cadastradas</p>',
                ['despesa' => $tag('Despesa alterada', 'Frete')],
            ],
            Alert::HouseBlValue => [
                '[AVISO] Atualização de valor House BL | {{reserva}} | {{importador}}',
                NoticeTexts::LOGO_BAR.'<table><tr><td>Segue abaixo informações de atualização do valor House BL.</td></tr><tr style=\'height:15px;\'></tr><tr><td><table><tr><th style=\'white-space: nowrap\' align=\'left\'>Reserva:</th><td>{{reserva}}</td></tr><tr><th style=\'white-space: nowrap\' align=\'left\'>Importador:</th><td>{{importador}}</td></tr><tr><th style=\'white-space: nowrap\' align=\'left\'>Valor:</th><td>{{valor}}</td></tr><tr><th style=\'white-space: nowrap\' align=\'left\'>Justificativa:</th><td>{{justificativa}}</td></tr><tr><th style=\'white-space: nowrap\' align=\'left\'>Atualizado por:</th><td>{{usuario}}</td></tr><tr><th style=\'white-space: nowrap\' align=\'left\'>Atualizado em:</th><td>{{data_hora}}</td></tr></table></td></tr><tr><td><hr/></td></tr></table>',
                ['valor' => $tag('Valor do House BL', 'Frete USD 1.000,00', true), 'justificativa' => $tag('Justificativa', 'Justificativa de exemplo'), 'usuario' => $user, 'data_hora' => $datetime],
            ],
            Alert::LargeShip => [
                '[Aviso] Navio com mais de 300 metros de comprimento',
                NoticeTexts::LOGO_BAR.'<h3>O navio selecionado possui mais de 300 metros de comprimento.</h3><table border="1" cellpadding="4"><tr><th align="left">Navio</th><td>{{navio}}</td></tr><tr><th align="left">Tamanho</th><td>{{tamanho}}</td></tr><tr><th align="left">Porto de Destino</th><td>{{porto_destino}}</td></tr><tr><th align="left">Saída Prevista</th><td>{{saida_prevista}}</td></tr><tr><th align="left">Chegada Prevista</th><td>{{chegada_prevista}}</td></tr><tr><th align="left">Armador</th><td>{{armador}}</td></tr><tr><th align="left">Cliente</th><td>{{cliente}}</td></tr><tr><th align="left">Booking</th><td>{{reserva}}</td></tr></table>',
                ['navio' => $tag('Navio da rota', 'Navio Exemplo'), 'tamanho' => $tag('Tamanho do navio', '320m'), 'saida_prevista' => $tag('Saída prevista da rota', '20/11/2026'), 'chegada_prevista' => $tag('Chegada prevista da rota', '20/12/2026'), 'cliente' => $client],
            ],
            Alert::Demurrage, Alert::Detention => [
                'Embarque com incidencia de {{tipo}}',
                '<table width="960px" border="0"><tr bgcolor="#7e0001"><td><img src="{{logo}}"/></td></tr><tr><td><h3><font face="Arial" color="black">Equipamentos em {{tipo}}</font></h3></td></tr>'
                    .'<tr><td>O embarque {{reserva}} possui pelo menos um container onde houve a incidência de {{tipo_minusculo}}.<p>Cliente: {{cliente}}</p><p>Armador: {{armador}}</p>'
                    .'<table cellspacing="0" cellpadding="10" border="0"><tr style="background-color:#eceef1"><td>{{aviso_cliente}}</td></tr></table><br/>{{tabela}}</td></tr>'
                    .'<tr bgcolor="#7e0001"><td><center><font face="Arial" color="white">DMF Logistics do Brasil - www.dmflog.com.br - +55 51 3717-8200</font></center></td></tr></table>',
                [
                    'tipo' => $tag('Demurrage ou Detention', 'Demurrage'),
                    'tipo_minusculo' => $tag('demurrage ou detention, em minúsculas', 'demurrage'),
                    'cliente' => $client,
                    'aviso_cliente' => $tag('Aviso do cliente que só aceita pagar os valores cobrados pelo armador (só aparece quando cadastrado)', '<p><strong>Este cliente somente aceita pagar os valores cobrados pelo Armador!</strong></p>', true),
                    'tabela' => $tag('Tabela dos containers com a incidência', '<table border="1"><tr><th>Container</th><th>Demurrage</th></tr><tr><td>ABCD1234567</td><td>3 dias</td></tr></table>', true),
                ],
            ],
            Alert::CarrierMatrixImport, Alert::CarrierMatrixExport => [
                'Atualizacão de taxas [{{setor}}]{{complemento}}',
                '{{mensagem}}',
                ['setor' => $tag('IMPO ou EXPO', 'IMPO'), 'complemento' => $tag('": Nova despesa Armador ..." no assunto (em branco quando a taxa substitui outra)', ': Nova despesa Armador MAERSK'), 'mensagem' => $message],
            ],
            Alert::BrokerRatesImport, Alert::BrokerRatesExport => ['Atualizacão de taxas', '{{mensagem}}', ['mensagem' => $message]],
            Alert::ClientBoletoRemoved => [
                'Remoção de Prazo Negociado de Cliente: {{cliente}}',
                'Prazo negociado de cliente removido com sucesso.<br/>Cliente: {{cliente}}<br/>CNPJ: {{cnpj}}<br/>Justificativa: {{justificativa}}<br/>Responsável: {{usuario}}',
                ['cliente' => $client, 'cnpj' => $tag('CNPJ do cliente', '00.000.000/0001-00'), 'justificativa' => $tag('Justificativa', 'Justificativa de exemplo'), 'usuario' => $user],
            ],
            Alert::FollowUpChanged => [
                'FUP alterado',
                'O FUP abaixo já havia sido enviado e foi alterado pelo usuario {{usuario}} <br />Cliente: {{cliente}}<br /><br />Antiga descricão: <br />{{descricao_antiga}} <br /> Nova descricão: <br />{{descricao_nova}}',
                ['usuario' => $user, 'cliente' => $client, 'descricao_antiga' => $tag('Descrição antiga', 'Texto antigo', true), 'descricao_nova' => $tag('Descrição nova', 'Texto novo', true)],
            ],
            Alert::ExpensesNotImported => [
                'Revisão de Reserva: {{reserva}} - DESPESAS NÃO IMPORTADAS',
                '<h3>Matriz de Despesas</h3><p>Prezado usuário.<br/>A reserva {{reserva}} - {{cliente}} está com status de Despesas Revisadas marcado como <strong>SIM</strong>, mas o sistema identificou as despesas abaixo na Matriz de Despesas e <strong>NÃO FORAM ADICIONADAS À RESERVA</strong>.<br/>É necessário verificar se elas devem ou não ser adicionadas.</p>{{lista}}',
                ['cliente' => $client, 'lista' => $table],
            ],
            Alert::QuotationValidityChanged => [
                'Alteração da Data de Validade da Cotação - {{reserva}} - {{exportador}}',
                'Justificativa: {{justificativa}}',
                ['exportador' => $tag('Exportador da reserva', 'Exportador Exemplo'), 'justificativa' => $justification],
            ],
            Alert::InsurancePolicyUpdate => [
                'AVISO! Atualização de Apólice: {{reserva}} - {{cliente}}',
                '{{motivo}} e o embarque possui seguro contratado. Gentileza atualizar a Apólice da Reserva<br/>{{reserva}}',
                ['cliente' => $client, 'motivo' => $tag('Motivo', 'Houve antecipação do ETD')],
            ],
            Alert::BookingDeletedImport, Alert::BookingDeletedExport => [
                '[Aviso] Reserva Excluída - {{reserva}}',
                NoticeTexts::LOGO_BAR.'<h3>Reserva Excluída</h3>A reserva <b>{{reserva}}</b> foi excluída pelo usuário {{usuario}} no dia {{data}} as {{hora}}<p>Justificativa: {{justificativa}}</p>',
                ['usuario' => $user, 'data' => $tag('Data da exclusão', '18/11/2026'), 'hora' => $tag('Hora da exclusão', '14:30'), 'justificativa' => $justification],
            ],
            Alert::MblAwaitingApproval => self::mbl('[AVISO] MBL disponível para aprovação - {{reserva}} - {{cliente}}', 'Segue abaixo informações do MBL que está disponível para aprovação.', 'Incluído por', 'Incluído em', $tag),
            Alert::MblApproved => self::mbl('[AVISO] MBL Aprovado - {{reserva}} - {{cliente}}', 'Segue abaixo informações do MBL que foi aprovado.', 'Aprovado por', 'Aprovado em', $tag),
            Alert::AgentInvoiceReceived => [
                'Freight Invoice recebida do agente | {{reserva}}',
                '<p>O agente de origem enviou a freight invoice da reserva <strong>{{reserva}}</strong>.</p><p>O arquivo está em Documentos de Embarque, tipo FREIGHT INVOICE.</p><p>House BL: {{hbl}}<br />Master BL: {{mbl}}</p>',
                [],
            ],
        };
    }

    /** @return array<string, array{label: string, sample: string, html: bool}> variáveis do e-mail da nota de débito/crédito ao agente */
    private static function noteTags(callable $tag): array
    {
        return [
            'nota' => $tag('Tipo da nota em maiúsculas', 'DEBIT NOTE'),
            'tipo_nota' => $tag('Tipo da nota', 'Debit Note'),
            'numero' => $tag('Número da nota', 'DN 0001/2026'),
            'navio' => $tag('Navio da reserva', 'Navio Exemplo'),
            'etd' => $tag('Saída confirmada (ETD)', 'Nov-20-2026'),
            'eta' => $tag('Chegada prevista (ETA)', 'Dec-20-2026'),
            'shipper' => $tag('Shipper (cliente da reserva)', 'Exportador Exemplo'),
            'porto_origem' => $tag('Porto de origem, com o país', 'Santos (Brasil)'),
            'porto_destino' => $tag('Porto de destino, com o país', 'Rotterdam (Países Baixos)'),
            'frete' => $tag('Incoterm da reserva', 'CIF'),
        ];
    }

    /** @return array{0: string, 1: string, 2: array<string, array{label: string, sample: string, html: bool}>} aviso de MBL (MblNotice) */
    private static function mbl(string $subject, string $intro, string $by, string $at, callable $tag): array
    {
        $row = fn (string $label, string $variable): string => "<tr><th style=\"white-space: nowrap\" align=\"left\">{$label}:</th><td>{{{$variable}}}</td></tr>";

        return [
            $subject,
            '<img src="{{logo}}"/><p>'.$intro.'</p><table>'.$row('Reserva', 'reserva').$row('Arquivo', 'arquivo').$row($by, 'usuario').$row($at, 'data_hora').'</table><hr/>',
            [
                'cliente' => $tag('Cliente', 'Cliente Exemplo'),
                'logo' => $tag('Endereço da imagem do cabeçalho', 'https://exemplo.local/images/email/head_pront.png'),
                'arquivo' => $tag('Nome do arquivo', 'mbl.pdf'),
                'usuario' => $tag('Usuário', 'Maria'),
                'data_hora' => $tag('Data e hora', '18-11-2026 14:30:00'),
            ],
        ];
    }
}
