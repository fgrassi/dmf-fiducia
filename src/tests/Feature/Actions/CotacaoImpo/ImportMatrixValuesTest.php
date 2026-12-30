<?php

namespace Tests\Feature\Actions\CotacaoImpo;

use App\Actions\CotacaoImpo\ImportMatrixValues;
use App\Models\CotacaoImpo;
use Tests\Concerns\ImportQuotationFixture;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class ImportMatrixValuesTest extends TestCase
{
    use ImportQuotationFixture, LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedQuotationRegisters();
    }

    public function test_leaves_out_broker_expenses_that_an_open_ended_client_line_covers(): void
    {
        $open = $this->expense('OPEN');
        $this->brokerMatrix($open);
        $this->personMatrix($this->client, $open, ['billing' => 'p']);
        $dated = $this->expense('DATED');
        $this->brokerMatrix($dated);
        $this->personMatrix($this->client, $dated, ['billing' => 'p', 'due_to' => '2026-12-31']);

        $this->assertSame(
            [
                ['despesa_id' => $open, 'tipo_cobranca' => 'p'],
                ['despesa_id' => $dated, 'tipo_cobranca' => 'c'],
                ['despesa_id' => $dated, 'tipo_cobranca' => 'p'],
            ],
            $this->items($this->import(), 'despesa_id', 'tipo_cobranca'),
        );
    }

    private function import(): CotacaoImpo
    {
        $quotation = $this->quotation();
        app(ImportMatrixValues::class)($quotation, $this->equipment);

        return $quotation;
    }
}
