<?php

namespace App\Actions\CotacaoExpo;

/** Os textos da segunda página da proposta (cotacaoExpo/pdf do legado), como estão lá. */
final class QuotationPdfClauses
{
    public const IOF = '• Os valores apresentados nesta proposta terão adição de cobrança de IOF (3,5%).';

    public const INSURANCE = '• SUA CARGA NÃO ESTARÁ SEGURADA, A NÃO SER QUE SEJA NOS SOLICITADA A CONTRATAÇÃO DE SEGURO POR E-MAIL,'
        .' MEDIANTE APRESENTAÇÃO DE CÓPIA DA INVOICE CONSTANDO VALOR DA CARGA E NCM E A NOSSA CONFIRMAÇÃO DE “CARGA SEGURADA”.';

    public const MSC = 'Na ocorrência de avaria no container, o armador MSC cobra a Taxa Administrativa Legal (LAF) além do custo de avaria da unidade. Valores de acordo com a tabela vigente do armador MSC.';

    public const REMARKS = [
        '• Para destinos com In Land o embarque fica sujeito à limitação de peso imposta pelo Armador e/ou País de Destino.',
        '• Taxas adicionais ao frete tais como bunker, port congestion, GRI, Peak Season dentre outras; estarão sujeitas a reajuste e aplicação conforme decisão e política da Cia Marítima, sendo que serão aplicados os valores vigentes no momento do embarque ou chegada conforme política da companhia marítima.',
        '• Note que o transit time / rota acima informado é meramente ilustrativo e fornecido pelo armador estando sujeito à alteração sem aviso prévio, conforme decisão da Cia Marítima. Alterações estas que podem aumentar o transit time total do embarque, dobrando, triplicando ou aumentando ainda mais o transit time.',
        '• Embarque sujeito à taxas e procedimentos locais no País de Destino.',
        '• Sujeito à confirmação de espaço no navio e disponibilidade de equipamento.',
        '• Não incluso valores de detention/demurage e armazenagem no destino/origem.',
        '• O seguro da carga deve ser providenciado pelo cliente, desde a coleta da mercadoria, até o destino final, caso haja interesse, podemos oferecer e apresentar proposta também para este produto.',
        '• De acordo com a instrução Normativa da SRF n. 1037 de 04/06/10, os valores referentes ao transporte internacional de mercadorias com destino de países considerados paraísos fiscais, estão sujeitas à retenção de 33,33% do valor do frete internacional e taxas de destino/DAP, no qual serão repassados ao cliente/consignatário da carga.',
        '• Para os embarques FCL, a contagem dos dias de sobreestadia se inicia no momento da retirada da unidade no terminal designado pela armador e encerrará na data de embarque.',
        '• Nos termos da legislação em vigor os agentes de carga não são responsáveis pelos atrasos no embarque e na entrega no destino das mercadorias,'
            .' danos a carga trasportada na alteração e cancelamento de rotas marítimas, na substituição dos navios por parte dos transportadores contratados, e ,'
            .' principalmente nos casos fortuitos e de força maior especialmente greves e problemas decorrentes dos sistemas integrados de comunicação.',
        '• A DMF poderá efetivar a cobrança das despesas e de seus serviços prestados através de boleto bancário, sendo que desde já está autorizada a DMF'
            .', em caso de inadimplência superior a 15 (quinze) dias, promover o competente protesto, independente de prévia notificação.',
        '• Caso a CLIENTE atrase o pagamento por um período superior a 15 (quinze) dias, poderá ter seu nome credenciadojunto ao SPC (SERVIÇO DE PROTEÇÃO AO CREDITO).'
            .' Parágrafo único - após a quitação do débito, a DMF compromete-se a notificar o SPC no prazo maximo de 15 (quinze) dias.',
        '• Cargas Perigosas não declaradas corretamente estão sujeitas a uma multa de aproximadamente USD 15.000,00 por container. Além da multa, as companhias marítimas se reservam o direito de cobrar todos os custos e consequências relacionadas à violações, multas, danos, incidentes, queixas e ações corretivas do cliente/importador/exportador responsável pelo embarque. Caso a DMF venha a ser cobrada pela falta de declaração, estes custos serão cobrados, juntamente com nossas taxas administrativas.',
        '• IMPORTANTE: Informamos que, em virtude das políticas aplicadas pelos armadores, para os embarques cujo pagamento do frete e das taxas locais ultrapassem 4 dias corridos da atracação do navio no porto de origem, será cobrado multa e juros, sendo os valores variáveis para cada armador, conforme publicado no link http://dmflog.com.br/uploads/informativo_late_payment.pdf . Uma cópia desta política de cobrança pode ser solicitado por e-mail pelo endereço financeiro@dmflog.com.br ',
        '• A DMF recomenda que a transportadora contratada para o transporte de sua carga e de seus equipamentos cumpra os requisitos de segurança de inspeção prévia do contêiner anteriormente à estufagem a fim de detectar qualquer sinal de violação da estrutura da unidade de carga, assim como forneça o monitoramento do transporte.',
    ];

    public const CONFIDENTIALITY = 'Esta mensagem pode conter informação confidencial ou privilegiada'
        .' e seu encaminhamento somente é possível mediante autorização expressa do remetente,'
        .' sendo seu sigilo protegido por lei. Se você recebeu esta mensagem,'
        .' somente a repasse com a expressa autorização do remetente. Caso não seja o correto destinatário'
        .' ou a pessoa autorizada a receber esta mensagem, igualmente não pode usar, copiar ou divulgar as'
        .' informações nela contidas ou tomar qualquer ação baseada nessas informações. '
        .'Se você recebeu esta mensagem por engano, por favor, avise imediatamente ao remetente,'
        .' respondendo o e-mail e em seguida apague-a. Agradecemos sua cooperação.';
}
