<?php

namespace App\Actions\CotacaoImpo;

/** Os textos fixos da proposta, copiados sem alteração de geraPdfCotacaoImpo (legado). */
class QuotationPdfClauses
{
    public const EMPHASIS = <<<'TEXT'

• Os valores apresentados nesta proposta serão acrescidos da cobrança de IOF (3,5%).
• Nos termos do que dispõe a regulamentação do Decreto-Lei nº 37/1966 e os artigos 710 e seguintes do Código Civil, a DMF LOGISTICS DO BRASIL LTDA., na condição de agente e mandatária (de acordo com o art. 653 do Código Civil), não responde por danos diretos ou indiretos ocasionados a carga,   tais como aqueles provenientes de perda, extravio, avaria, atrasos, entre outros.
TEXT;

    public const MSC = <<<'TEXT'

• Na ocorrência de avaria no container, o armador MSC cobra a Taxa Administrativa Legal (LAF) além do custo de avaria da unidade. Valores de acordo com a tabela vigente do armador MSC.

TEXT;

    public const GENERAL = <<<'TEXT'

• O seguro da carga deve ser providenciado pelo cliente, desde a coleta da mercadoria até o destino final, caso haja interesse, podemos oferecer e apresentar proposta também para este produto. 
• Taxas adicionais ao frete tais como bunker, port congestion, GRI, Peak Season dentre outras; estarão sujeitas a reajuste e aplicação conforme decisão e política da Cia Marítima, sendo que serão aplicados os valores vigentes no momento do embarque ou chegada conforme política da companhia marítima.
• Tarifas ofertados neste proposta comercial estão sujeitos à disponibilidade de espaços e equipamentos.
• As taxas de destino (BL fee, Capatazzia, DPP, EHC, ISPS dentre outros) serão cobradas de acordo com a data de chegada do container ao porto de descarga. Taxas locais sujeitas à alteração sem aviso prévio por parte do armador.
• Validade: Frete válido para cargas embarcadas até a data mencionada no campo "Validade" acima (BL ON BOARD DATE). Embarques após esta data estarão sujeito a variações de frete, conforme política do armador. 
• Não consta no valor do frete valores de detention/demurage e armazenagem no destino/origem. 
• Free Time Demurrage (NOT STORAGE): Dias livres para devolução dos containers vazios ao armador. O prazo começa a contar a partir da atracação do navio. Caso haja retenção dos equipamentos por prazo superior ao acordado, a cobrança da sobrestadia (demurrage) será feita via boleto bancário, não havendo pagamento, o título será protestado.

TEXT;

    public const DEMURRAGE = <<<'TEXT'
• Demurrage FEE (em Dólar) é considerado por dias corridos. Valores disponíveis em nosso website www.dmflog.com.br.
TEXT;

    public const DEMURRAGE_TRIANGULAR = <<<'TEXT'
• Demurrage FEE (em Dólar) é considerado por dias corridos. Valores disponíveis sob solicitação.
TEXT;

    public const PAYMENT = <<<'TEXT'

• Em caso de avaria e/ou necessidade de lavagem do equipamento, os custos serão por conta do importador e a cobrança efetuada via boleto bancário. Não havendo pagamento, o título será protestado.
• Pedimos que as reservas sejam solicitadas com no mínimo 15 dias de antecedência da data do embarque, para evitarmos assim quaisquer possíveis atrasos, tanto na reserva de espaço nos navios como para a retirada de equipamentos vazios. 
• De acordo com a instrução Normativa da SRF n. 1037 de 04/06/10, os valores referentes ao transporte internacional de mercadorias com destino de países considerados paraísos fiscais, estão sujeitas à retenção de 33,33% do valor do frete internacional e taxas de destino/DAP, no qual serão repassados ao contratante/consignatário da carga embarque. 
• Note que o transit time / rota acima informado é meramente ilustrativo e fornecido pelo armador estando sujeito à alteração sem aviso prévio, conforme decisão da Cia Marítima. Alterações estas que podem aumentar o transit time total do embarque, dobrando, triplicando ou aumentando ainda mais o transit time. 
• Nos termos da legislação em vigor os agentes de carga não são responsáveis pelos atrasos no embarque e na entrega no destino das mercadorias, danos a carga transportada na alteração e cancelamento de rotas marítimas, na substituição dos navios por parte dos transportadores contratados, e, principalmente nos casos fortuitos e de força maior especialmente greves e problemas decorrentes dos sistemas integrados de comunicação. 
• A DMF Logistics poderá efetivar a cobrança das despesas e de seus serviços prestados através de boleto bancário, sendo que desde já está autorizada a, em caso de inadimplência superior a 15 (quinze) dias, promover o competente protesto, independente de prévia notificação.
• Caso o CLIENTE atrase o pagamento por um período superior a 15 (quinze) dias, poderá ter seu nome credenciado junto ao SPC (SERVIÇO DE PROTEÇÃO AO CREDITO). Parágrafo único - após a quitação do débito, a DMF Logistics compromete-se a notificar o SPC no prazo máximo de 15 (quinze) dias.
• O PRAZO PARA PAGAMENTO A QUE SE REFEREM AS CLÁUSULAS  ACIMA, COMEÇA A CONTAR A PARTIR DA DESCARGA DO CONTAINER NO PORTO, ONDE DÁ-SE POR ENCERRADA A PRESTAÇÃO DE SERVIÇOS E A RESPONSABILIDADE DA DMF LOGISTICS.
• Informamos que para a solicitação de desbloqueio do sistema mercante (retenção de frete) se faz necessário a entrega de uma via do BL ORIGINAL junto ao representante da DMF no porto de descarga.
• Caso os documentos para a liberação não sejam entregues na data do pagamento, poderá ocasionar cobrança de diferença cambial.
• Não sendo expressamente informado pelo contratante durante a cotação o valor da carga a ser transportada, a responsabilidade do emissor do conhecimento de embarque, do transportador e de seus respectivos agentes fica limitada a USD 1.000,00.
• SUA CARGA NÃO ESTARÁ SEGURADA, A NÃO SER QUE SEJA NOS SOLICITADA A CONTRATAÇÃO DE SEGURO POR E-MAIL, MEDIANTE APRESENTAÇÃO DE CÓPIA DA INVOICE CONSTANDO VALOR DA CARGA E NCM E A NOSSA CONFIRMAÇÃO DE “CARGA SEGURADA”.
• IMPORTANTE: Informamos que, em virtude das políticas aplicadas pelos armadores, para os embarques cujo pagamento do frete e das taxas locais ultrapassem 4 dias corridos da atracação do navio no porto de origem, será cobrado multa e juros, sendo os valores variáveis para cada armador, conforme publicado no link http://dmflog.com.br/uploads/informativo_late_payment.pdf . Uma cópia desta política de cobrança pode ser solicitado por e-mail pelo endereço financeiro@dmflog.com.br
• Cargas Perigosas não declaradas corretamente estão sujeitas a uma multa de aproximadamente USD 15.000,00 por container. Além da multa, as companhias marítimas se reservam o direito de cobrar todos os custos e consequências relacionadas à violações, multas, danos, incidentes, queixas e ações corretivas do cliente/importador/exportador responsável pelo embarque. Caso a DMF venha a ser cobrada pela falta de declaração, estes custos serão cobrados, juntamente com nossas taxas administrativas.

TEXT;

    public const TRIANGULAR = <<<'TEXT'

• Sujeito a aplicação de taxas na origem e destino         
• Valores devem ser depositados sem desconto de tarifas bancárias. Taxas bancárias referentes a transferência internacional por conta do pagador, valores não inclusos na cotação.
• Seguro internacional não incluso no valor do frete.
• Frete pago na origem.
• Caso o importador ou exportador se recusem a efetuar o pagamento das taxas de origem ou destino, estes valores serão cobrados diretamente do contratante do frete no Brasil.
• Havendo solicitação de valores de seguro:
    - Salientamos que este seguro não cobre valores de impostos e avarias no container. Caso queira seguro com coberturas adicionais gentileza informar.
    - O SEGURO DEVERÁ SER CONTRATADO ANTES DO INÍCIO DO RISCO.
    - Em caso de avaria, o Segurado obriga-se a nos comunicar do evento antes da nacionalização da mercadoria, para que não perca o direito à indenização junto a Cia. Seguradora.
    - Sem cobertura para casos de molhadura.
    - Má estiva e mau acondicionamento da mercadoria (vício de origem) não são cobertos pelo seguro de transporte.
    - Em casos de Vício Próprio não há cobertura de Seguro.
    - Condições de aceitação para mercadorias novas e sem uso.
        
TEXT;

    public const CONFIDENTIALITY = <<<'TEXT'

Esta mensagem pode conter informação confidencial ou privilegiada e seu encaminhamento somente é possível mediante autorização expressa do remetente, sendo seu sigilo protegido por lei. Se você recebeu esta mensagem, somente a repasse com a expressa autorização do remetente. Caso não seja o correto destinatário ou a pessoa autorizada a receber esta mensagem, igualmente não pode usar, copiar ou divulgar as informações nela contidas ou tomar qualquer ação baseada nessas informações.
Se você recebeu esta mensagem por engano, por favor, avise imediatamente ao remetente, respondendo o e-mail e em seguida apague-a. Agradecemos sua cooperação.
TEXT;

    public const SANTOS_DTA = <<<'TEXT'
• A partir de 15/01/18 os terminais em Santos passaram a cobrar a taxa de serviços administrativos para execuçao de DTA (DTA HUB). A cobrança limita-se aos serviços administrativos, não  compreendendo os serviços de transporte até o destino final, nem armazenagem. Faturamento efetuado diretamente pelo terminal ao cliente.
TEXT;

    public const LCL_NOTES = <<<'TEXT'
• Sujeito a ajustes e inclusões de taxas no mercante por parte do Armador/Co-loader. A DMF não se responsabiliza pelos valores adicionados no Mercante pelo Armador/Co-loader.
Free Time Armazenagem em Santos conforme política do terminal. Após este período haverá cobrança de armazenagem conforme tabela do terminal - 2º PERÍODO.
TEXT;

    public const FCL_NOTES = <<<'TEXT'
• Sujeito a ajustes e inclusões de taxas no mercante por parte do Armador/Co-loader. A DMF não se responsabiliza pelos valores adicionados no Mercante pelo Armador/Co-loader.
TEXT;

    public const BOLETO = <<<'TEXT'
• A DMF Logistics poderá efetivar a cobrança das despesas e de seus serviços prestados através de boleto bancário, sendo que desde já está autorizada a, em caso de inadimplência superior a 15 (quinze) dias, promover o competente protesto, independente de prévia notificação.
• Caso o CLIENTE atrase o pagamento por um período superior a 15 (quinze) dias, poderá ter seu nome credenciado junto ao SPC (SERVIÇO DE PROTEÇÃO AO CREDITO). Parágrafo único - após a quitação do débito, a DMF Logistics compromete-se a notificar o SPC no prazo máximo de 15 (quinze) dias.
•O prazo para pagamento a que se referem as cláusulas  acima, começa a contar a partir da descarga do container no porto, onde dá-se por encerrada a prestação de serviços e a responsabilidade da DMF Logistics.
TEXT;
}
