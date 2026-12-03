<?php

namespace App\Actions\CotacaoXls;

use App\Models\CotacaoXls;
use App\Models\CotacaoXlsArmadorDespesa;
use App\Models\CotacaoXlsItem;
use App\Models\FinExpenses;
use App\Models\TipoContainer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\StringValueBinder;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Drawing;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * cotacaoXls/xls (legado): o tarifário do cliente na planilha, nas posições do legado: o frete (valor mais profit) de cada rota por
 * equipamento, depois as taxas de destino de cada armador por destino e equipamento, com a observação do armador ao lado, e as
 * cláusulas. Sem o armador, a planilha sai sem a coluna do armador, o nome dele sobre as taxas e as observações.
 *
 * Diferenças do legado: sai em .xlsx (o legado gerava .xls) e, por correção, a rota sem origem, destino ou frete de um equipamento
 * deixa a célula em branco (o legado parava com erro) e a taxa gravada duas vezes na mesma célula ocupa uma célula só (o legado
 * empurrava as taxas seguintes da linha para a direita).
 */
class ExportTariff
{
    private const BLACK = '000000';

    private const GRAY = 'CCCBC7';

    private const CLAUSES = '
• Sujeito a ajustes e inclusões de taxas no mercante por parte do Armador/Co-loader. A DMF não se responsabiliza pelos valores adicionados no Mercante pelo Armador/Co-loader.

• A DMF Logistics poderá efetivar a cobrança das despesas e de seus serviços prestados através de boleto bancário, sendo que desde já está autorizada a, em caso de inadimplência superior a 15 (quinze) dias, promover o competente protesto, independente de prévia notificação.
• Caso o CLIENTE atrase o pagamento por um período superior a 15 (quinze) dias, poderá ter seu nome credenciado junto ao SPC (SERVIÇO DE PROTEÇÃO AO CREDITO). Parágrafo único - após a quitação do débito, a DMF Logistics compromete-se a notificar o SPC no prazo máximo de 15 (quinze) dias.
• O prazo para pagamento a que se referem as cláusulas acima, começa a contar a partir da descarga do container no porto, onde dá-se por encerrada a prestação de serviços e a responsabilidade da DMF Logistics.

• Os valores apresentados nesta proposta estão sujeitos a cobrança de IOF (3,5%).
• Nos termos do que dispõe a regulamentação do Decreto-Lei nº 37/1966 e os artigos 710 e seguintes do Código Civil, a DMF LOGISTICS DO BRASIL LTDA., na condição de agente e mandatária (de acordo com o art. 653 do Código Civil), não responde por danos diretos ou indiretos ocasionados a carga, tais como aqueles provenientes de perda, extravio, avaria, atrasos, entre outros.

• O seguro da carga deve ser providenciado pelo cliente, desde a coleta da mercadoria até o destino final, caso haja interesse, podemos oferecer e apresentar proposta também para este produto.
• Taxas adicionais ao frete tais como bunker, port congestion, GRI, Peak Season dentre outras; estarão sujeitas a reajuste e aplicação conforme decisão e política da Cia Marítima, sendo que serão aplicados os valores vigentes no momento do embarque ou chegada conforme política da companhia marítima.
• Tarifas ofertados neste proposta comercial estão sujeitos à disponibilidade de espaços e equipamentos.
• As taxas de destino (BL fee, Capatazzia, DPP, EHC, ISPS dentre outros) serão cobradas de acordo com a data de chegada do container ao porto de descarga. Taxas locais sujeitas à alteração sem aviso prévio por parte do armador.
• Validade: Frete válido para cargas embarcadas até a data mencionada no campo "Validade" acima (BL ON BOARD DATE). Embarques após esta data estarão sujeito a variações de frete, conforme política do armador.
• Não consta no valor do frete valores de detention/demurage e armazenagem no destino/origem.
• Free Time Demurrage (NOT STORAGE): Dias livres para devolução dos containers vazios ao armador. O prazo começa a contar a partir da atracação do navio. Caso haja retenção dos equipamentos por prazo superior ao acordado, a cobrança da sobrestadia (demurrage) será feita via boleto bancário, não havendo pagamento, o título será protestado.
• Demurrage FEE (em Dólar) é considerado por dias corridos. Valores disponíveis em nosso website www.dmflog.com.br.
• Em caso de avaria e/ou necessidade de lavagem do equipamento, os custos serão por conta do importador e a cobrança efetuada via boleto bancário. Não havendo pagamento, o título será protestado.
• Pedimos que as reservas sejam solicitadas com no mínimo 15 dias de antecedência da data do embarque, para evitarmos assim quaisquer possíveis atrasos, tanto na reserva de espaço nos navios como para a retirada de equipamentos vazios.
• De acordo com a instrução Normativa da SRF n. 1037 de 04/06/10, os valores referentes ao transporte internacional de mercadorias com destino de países considerados paraísos fiscais, estão sujeitas à retenção de 33,33% do valor do frete internacional e taxas de destino/DAP, no qual serão repassados ao contratante/consignatário da carga embarque.
• Note que o transit time / rota acima informado é meramente ilustrativo e fornecido pelo armador estando sujeito à alteração sem aviso prévio, conforme decisão da Cia Marítima. Alterações estas que podem aumentar o transit time total do embarque, dobrando, triplicando ou aumentando ainda mais o transit time.
• Nos termos da legislação em vigor os agentes de carga não são responsáveis pelos atrasos no embarque e na entrega no destino das mercadorias, danos a carga transportada na alteração e cancelamento de rotas marítimas, na substituição dos navios por parte dos transportadores contratados, e, principalmente nos casos fortuitos e de força maior especialmente greves e problemas decorrentes dos sistemas integrados de comunicação.
• A DMF Logistics poderá efetivar a cobrança das despesas e de seus serviços prestados através de boleto bancário, sendo que desde já está autorizada a, em caso de inadimplência superior a 15 (quinze) dias, promover o competente protesto, independente de prévia notificação.
• Caso o CLIENTE atrase o pagamento por um período superior a 15 (quinze) dias, poderá ter seu nome credenciado junto ao SPC (SERVIÇO DE PROTEÇÃO AO CREDITO). Parágrafo único - após a quitação do débito, a DMF Logistics compromete-se a notificar o SPC no prazo máximo de 15 (quinze) dias.
• O PRAZO PARA PAGAMENTO A QUE SE REFEREM AS CLÁUSULAS ACIMA, COMEÇA A CONTAR A PARTIR DA DESCARGA DO CONTAINER NO PORTO, ONDE DÁ-SE POR ENCERRADA A PRESTAÇÃO DE SERVIÇOS E A RESPONSABILIDADE DA DMF LOGISTICS.
• Informamos que para a solicitação de desbloqueio do sistema mercante (retenção de frete) se faz necessário a entrega de uma via do BL ORIGINAL junto ao representante da DMF no porto de descarga.
• Caso os documentos para a liberação não sejam entregues na data do pagamento, poderá ocasionar cobrança de diferença cambial.
• Não sendo expressamente informado pelo contratante durante a cotação o valor da carga a ser transportada, a responsabilidade do emissor do conhecimento de embarque, do transportador e de seus respectivos agentes fica limitada a USD 1.000,00.
• SUA CARGA NÃO ESTARÁ SEGURADA, A NÃO SER QUE SEJA NOS SOLICITADA A CONTRATAÇÃO DE SEGURO POR E-MAIL, MEDIANTE APRESENTAÇÃO DE CÓPIA DA INVOICE CONSTANDO VALOR DA CARGA E NCM E A NOSSA CONFIRMAÇÃO DE “CARGA SEGURADA”.
• IMPORTANTE: Informamos que, em virtude das políticas aplicadas pelos armadores, para os embarques cujo pagamento do frete e das taxas locais ultrapassem 4 dias corridos da atracação do navio no porto de origem, será cobrado multa e juros, sendo os valores variáveis para cada armador, conforme publicado no link http://dmflog.com.br/uploads/informativo_late_payment.pdf . Uma cópia desta política de cobrança pode ser solicitado por e-mail pelo endereço financeiro@dmflog.com.br
• Cargas Perigosas não declaradas corretamente estão sujeitas a uma multa de aproximadamente USD 15.000,00 por container. Além da multa, as companhias marítimas se reservam o direito de cobrar todos os custos e consequências relacionadas à violações, multas, danos, incidentes, queixas e ações corretivas do cliente/importador/exportador responsável pelo embarque. Caso a DMF venha a ser cobrada pela falta de declaração, estes custos serão cobrados, juntamente com nossas taxas administrativas.
Esta mensagem pode conter informação confidencial ou privilegiada e seu encaminhamento somente é possível mediante autorização expressa do remetente, sendo seu sigilo protegido por lei. Se você recebeu esta mensagem, somente a repasse com a expressa autorização do remetente. Caso não seja o correto destinatário ou a pessoa autorizada a receber esta mensagem, igualmente não pode usar, copiar ou divulgar as informações nela contidas ou tomar qualquer ação baseada nessas informações.
Se você recebeu esta mensagem por engano, por favor, avise imediatamente ao remetente, respondendo o e-mail e em seguida apague-a. Agradecemos sua cooperação.';

    public function __construct(private CarrierNotes $notes) {}

    public function __invoke(CotacaoXls $quotation, bool $showCarrier = true): StreamedResponse
    {
        $book = $this->build($quotation, $showCarrier);

        return response()->streamDownload(fn () => (new Xlsx($book))->save('php://output'), 'tarifario_dmf.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function build(CotacaoXls $quotation, bool $showCarrier = true): Spreadsheet
    {
        $quotation->loadMissing(['cliente', 'autor']);
        $routes = $quotation->items()->with(['armador', 'portoOrigem', 'portoDestino', 'valores.moeda'])->get();
        $equipments = TipoContainer::query()->whereKey($quotation->equipmentIds())->get()->sortBy(fn (TipoContainer $type) => $quotation->equipmentIds()->search($type->getKey()))->values();
        $destinations = $quotation->destinationIds();
        $ports = DB::table('porto')->whereIn('porto_id', $destinations)->pluck('nome', 'porto_id');

        $book = new Spreadsheet;
        $book->setValueBinder((new StringValueBinder)->setNumericConversion(false)->setNullConversion(false));
        $book->getDefaultStyle()->getAlignment()->setWrapText(true);
        $sheet = $book->getActiveSheet()->setShowGridlines(false);

        $this->logo($sheet);
        $sheet->getRowDimension(1)->setRowHeight(20);
        foreach ([2, 3, 4] as $row) {
            $sheet->getRowDimension($row)->setRowHeight(30);
        }
        $sheet->getColumnDimension('A')->setWidth(40);
        foreach (range('B', 'M') as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }

        $headers = [
            ...($showCarrier ? ['Armador'] : []),
            'Origem', 'Destino', ...$equipments->pluck('nome')->all(), 'Transit Time', 'Rota', 'Validade Inicial', 'Validade Final', 'Free Time',
        ];
        $last = count($headers) - 1;
        $this->row($sheet, 5, $headers, 0, $this->style('header'));
        $sheet->setAutoFilter($this->range(0, 5, $last, 5));

        $this->put($sheet, 0, 1, 'Cotação de Frete Marítimo - '.$quotation->cliente?->nome, $this->style('title'), $this->range(0, 1, $last, 1));
        $this->put($sheet, $last, 2, $quotation->referencia, $this->style('bold'));
        $this->put($sheet, $last, 3, $quotation->created_at?->format('d/m/Y'), $this->style('bold'));

        $line = 6;
        foreach ($routes as $route) {
            $this->routeRow($sheet, $line++, $route, $equipments, $showCarrier);
        }

        $line += 2;
        foreach ($quotation->carrierIds() as $carrier) {
            $line = $this->fees($sheet, $line, $quotation, $carrier, $routes, $equipments, $destinations, $ports, $showCarrier);
        }

        $line += 2;
        $this->put($sheet, 0, $line, ltrim(self::CLAUSES, "\n"), $this->style('left'), $this->range(0, $line, 9, $line + 52));

        $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_PORTRAIT)->setPaperSize(PageSetup::PAPERSIZE_A4)->setFitToPage(true)->setFitToWidth(1)->setFitToHeight(0);

        return $book;
    }

    /** @param  Collection<int, TipoContainer>  $equipments */
    private function routeRow(Worksheet $sheet, int $line, CotacaoXlsItem $route, Collection $equipments, bool $showCarrier): void
    {
        $date = fn ($value) => $value?->format('d/m/Y');
        $days = fn ($value) => filled($value) ? $value.' dias' : '';
        $cells = [
            ...($showCarrier ? [[$route->armador?->nome, 'left']] : []),
            [$route->portoOrigem?->nome, 'left'],
            [$route->portoDestino?->nome, 'left'],
            ...$equipments->map(function (TipoContainer $type) use ($route) {
                $freight = $route->valores->firstWhere('tipo_container_id', $type->getKey());

                return [$freight ? $this->money($freight->moeda?->symbol, $freight->valor + $freight->profit) : '', 'right'];
            })->all(),
            [$days($route->transit_time), 'center'],
            [$route->rota, 'center'],
            [$date($route->validade), 'right'],
            [$date($route->validade_final), 'right'],
            [$days($route->free_time), 'center'],
        ];

        foreach ($cells as $column => [$value, $style]) {
            $this->put($sheet, $column, $line, $value, $this->style($style));
        }
    }

    /**
     * O bloco de um armador: o nome, "Taxas de Destino", os destinos com os equipamentos, uma linha por despesa e, ao lado, a
     * observação. Devolve a linha em que começa o próximo bloco.
     *
     * @param  Collection<int, CotacaoXlsItem>  $routes
     * @param  Collection<int, TipoContainer>  $equipments
     * @param  Collection<int, int>  $destinations
     * @param  Collection<int, string>  $ports
     */
    private function fees(Worksheet $sheet, int $line, CotacaoXls $quotation, int $carrier, Collection $routes, Collection $equipments, Collection $destinations, Collection $ports, bool $showCarrier): int
    {
        $fees = $quotation->despesas()->with('moeda')->where('armador_id', $carrier)->orderBy('cotacao_xls_armador_despesa_id')->get();
        $expenses = FinExpenses::with('unity')->whereKey($fees->pluck('despesa_id')->unique())->get()
            ->sortBy(fn (FinExpenses $expense) => $fees->search(fn (CotacaoXlsArmadorDespesa $fee) => (int) $fee->despesa_id === (int) $expense->id))
            ->values();
        $lastColumn = $destinations->count() * $equipments->count();
        $header = $this->style('header');
        $carrierLine = $line;

        if ($showCarrier) {
            $this->put($sheet, 0, $line, $routes->firstWhere('armador_id', $carrier)?->armador?->nome, $header, $this->range(0, $line, $lastColumn, $line));
        }

        $line++;
        $this->put($sheet, 0, $line, 'Taxas de Destino', $header, $this->range(0, $line, $lastColumn, $line));
        $line++;

        if ($showCarrier) {
            $noteColumn = $lastColumn + 1;
            $noteLastColumn = $noteColumn + 4 + $equipments->count();
            $this->put($sheet, $noteColumn, $carrierLine, 'Observação:', $header, $this->range($noteColumn, $carrierLine, $noteLastColumn, $carrierLine));
            $this->put($sheet, $noteColumn, $carrierLine + 1, (string) $this->notes->get((int) $quotation->getKey(), $carrier), $this->style('top'), $this->range($noteColumn, $carrierLine + 1, $noteLastColumn, $carrierLine + 3 + $expenses->count()));
        }

        $this->put($sheet, 0, $line, '', $header);
        $this->put($sheet, 0, $line + 1, 'Taxa', $header);

        $column = 1;
        foreach ($destinations as $port) {
            $this->put($sheet, $column, $line, $ports[$port] ?? '', $header, $this->range($column, $line, $column + $equipments->count() - 1, $line));

            foreach ($equipments as $type) {
                $this->put($sheet, $column++, $line + 1, $type->nome, $header);
            }
        }

        $line += 2;
        foreach ($expenses as $expense) {
            $this->put($sheet, 0, $line, $expense->label, $this->style('left'));
            $column = 1;

            foreach ($destinations as $port) {
                foreach ($equipments as $type) {
                    $fee = $fees->first(fn (CotacaoXlsArmadorDespesa $fee) => (int) $fee->despesa_id === (int) $expense->id && (int) $fee->porto_id === $port && (int) $fee->tipo_container_id === (int) $type->getKey());
                    $this->put($sheet, $column++, $line, $fee ? $this->money($fee->moeda?->symbol, $fee->valor + $fee->profit) : '', $this->style('right'));
                }
            }

            $line++;
        }

        return $line + 2;
    }

    private function logo(Worksheet $sheet): void
    {
        $logo = new Drawing;
        $logo->setName('Logo');
        $logo->setDescription('DMF Logo');
        $logo->setPath(resource_path('images/logo_dmf_excel.jpg'));
        $logo->setCoordinates('A2');
        $logo->setOffsetX(70);
        $logo->setOffsetY(10);
        $logo->setResizeProportional(false);
        $logo->setWidth(200);
        $logo->setHeight(100);
        $logo->setWorksheet($sheet);
    }

    /** @param  list<string>  $values */
    private function row(Worksheet $sheet, int $line, array $values, int $from, array $style): void
    {
        foreach ($values as $offset => $value) {
            $this->put($sheet, $from + $offset, $line, $value, $style);
        }
    }

    /** @param  array<string, mixed>  $style */
    private function put(Worksheet $sheet, int $column, int $line, ?string $value, array $style, ?string $merge = null): void
    {
        $cell = Coordinate::stringFromColumnIndex($column + 1).$line;
        $sheet->setCellValue($cell, (string) $value);

        if ($merge) {
            $sheet->mergeCells($merge);
        }

        $sheet->getStyle($merge ?? $cell)->applyFromArray($style);
    }

    private function range(int $fromColumn, int $fromLine, int $toColumn, int $toLine): string
    {
        return Coordinate::stringFromColumnIndex($fromColumn + 1).$fromLine.':'.Coordinate::stringFromColumnIndex($toColumn + 1).$toLine;
    }

    private function money(?string $symbol, float $value): string
    {
        return $symbol.' '.number_format($value, 2, ',', '.');
    }

    /** Os estilos do legado: título, negrito, cabeçalho cinza e as células com borda, alinhadas à esquerda, ao centro, à direita ou no topo. */
    private function style(string $name): array
    {
        $border = ['borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::BLACK]]]];
        $align = fn (string $horizontal, string $vertical = Alignment::VERTICAL_CENTER) => ['alignment' => ['horizontal' => $horizontal, 'vertical' => $vertical]];
        $fill = fn (string $rgb) => ['fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $rgb]]];
        $font = fn (bool $bold, int $size) => ['font' => ['bold' => $bold, 'size' => $size, 'color' => ['rgb' => self::BLACK]]];

        return match ($name) {
            'title' => [...$border, ...$align(Alignment::HORIZONTAL_CENTER), ...$fill(self::GRAY), ...$font(true, 14)],
            'bold' => [...$border, ...$align(Alignment::HORIZONTAL_CENTER), ...$font(true, 10)],
            'header' => [...$border, ...$align(Alignment::HORIZONTAL_CENTER), ...$fill(self::GRAY), ...$font(true, 10)],
            'left' => [...$border, ...$align(Alignment::HORIZONTAL_LEFT), ...$font(false, 10)],
            'center' => [...$border, ...$align(Alignment::HORIZONTAL_CENTER), ...$font(false, 10)],
            'right' => [...$border, ...$align(Alignment::HORIZONTAL_RIGHT), ...$font(false, 10)],
            'top' => [...$border, ...$align(Alignment::HORIZONTAL_LEFT, Alignment::VERTICAL_TOP), ...$font(false, 10)],
        };
    }
}
