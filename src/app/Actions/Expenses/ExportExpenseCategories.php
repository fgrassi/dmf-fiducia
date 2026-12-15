<?php

namespace App\Actions\Expenses;

use App\Models\CategoriaDespesa;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** despesa/exportCategoriaDespesaXls (legado): planilha "Categorias" com a categoria, o código e o nome da conta contábil dela. */
class ExportExpenseCategories
{
    public function __invoke(): StreamedResponse
    {
        $book = $this->build();

        return response()->streamDownload(fn () => (new Xlsx($book))->save('php://output'), 'categorias_despesa_'.now()->format('Ymd_His').'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function build(): Spreadsheet
    {
        $book = new Spreadsheet;
        $book->getProperties()->setCreator('DMF Logistics do Brasil')->setTitle('Categorias de despesa');
        $sheet = $book->getActiveSheet()->setTitle('Categorias');

        foreach (['Categoria', 'Código', 'Conta contábil'] as $x => $title) {
            $sheet->setCellValueExplicit([$x + 1, 1], $title, DataType::TYPE_STRING);
        }

        $sheet->getStyle('A1:C1')->getFont()->setBold(true);

        foreach (CategoriaDespesa::query()->with('account')->orderBy('nome')->get() as $y => $category) {
            // O código é texto (nada de fórmula nem de zero à esquerda perdido), como no legado.
            $sheet->setCellValueExplicit([1, $y + 2], (string) $category->nome, DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([2, $y + 2], (string) $category->account?->codigo, DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([3, $y + 2], (string) $category->account?->nome, DataType::TYPE_STRING);
        }

        foreach (['A' => 42, 'B' => 14, 'C' => 48] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }

        return $book;
    }
}
