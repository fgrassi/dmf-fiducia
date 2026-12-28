<?php

namespace App\Actions\CotacaoSeguro;

/** Os textos fixos do PDF da cotação de seguro (cotacaoSeguro/pdf do legado). */
class QuotationPdfClauses
{
    public const GENERAL = <<<'HTML'


        Vício de origem* e vício próprio* <b><u>não</u></b> possuem cobertura de seguro.

        Condições de aceitação para mercadorias novas e sem uso.

        <b><u>Havendo qualquer alteração na quantidade de carga e/ou valor da invoice, é necessário o envio dos documentos atualizados para nova averbação do seguro. É de responsabilidade do importador ou de seu representante o envio dos documentos atualizados para a solicitação da nova averbação.</u></b>
        É obrigatório que os veículos transportadores, percurso rodoviário, estejam monitorados através de sistema de rastreamento.

        Permanência de 60 dias a partir da chegada da mercadoria nos portos e de 30 dias a partir da chegada da mercadoria em aeroportos.
        HTML;

    public const DAMAGE = <<<'HTML'

        Orientações básicas que devem ser tomadas pelo importador ou seu representante quando ocorrer avaria.

        A Seguradora deverá ser informada imediatamente para que possa analisar e tomar as devidas providências e orientações nas situações abaixo:

        1) Qualquer informação da avaria informada na origem, durante a viagem marítima, aérea ou terrestre, porto de destino ou recinto alfandegado;

        2) Qualquer informação da avaria através de um TFA (Termo de Faltas e Avarias), Presença de Carga, Mantra ou qualquer outro documento emitido, com a finalidade de informar faltas e avarias;

        Essas medidas que devem ser tomadas pelo importador ou seu representante são fundamentais para que a Seguradora exerça seu direito constitucional de sub-rogar-se junto ao causador dos danos em caso de uma eventual indenização ao Segurado.

        <b style="color:red">IMPORTANTE: </b> O não cumprimento por parte do importador ou seu representante das orientações acima exime a Seguradora de qualquer indenização que possa haver em caso de avarias ou perdas cobertas pelo contrato de seguro.
        Em caso de sinistro, caso se comprova a inobservância das condições acima dispostas, o segurado perderá o direito de recebimento de qualquer indenização.

        Seguro exportação: Importante ler as cláusulas no Certificado de Seguro de Exportação.

        Para qualquer dúvida adicional, maiores detalhes e explicações, favor entrar em contato.

        * Vício próprio - inerente à própria mercadoria

        * Vício de origem - exemplos: má estiva, mau acondicionamento (mercadoria má embalada), retirada de container avariado na origem.
        HTML;
}
