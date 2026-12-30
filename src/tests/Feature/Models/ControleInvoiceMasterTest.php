<?php

namespace Tests\Feature\Models;

use App\Enums\Cobranca\InvoiceControlStatus;
use App\Models\ControleInvoiceMaster;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class ControleInvoiceMasterTest extends TestCase
{
    use LegacySchema;

    public function test_release_without_invoice_marks_ok_without_file_unless_already_ok(): void
    {
        $released = $this->control(InvoiceControlStatus::ReleasedAwaitingFile);
        $ok = $this->control(InvoiceControlStatus::Ok, 'MBL2');

        $this->assertTrue($released->releaseWithoutInvoice(7));
        $this->assertFalse($ok->releaseWithoutInvoice(7));

        $this->assertTrue($released->fresh()->releasedWithoutFile());
        $this->assertSame(0, $ok->logs()->count());
    }

    private function control(InvoiceControlStatus $status, string $mbl = 'MBL1'): ControleInvoiceMaster
    {
        return ControleInvoiceMaster::forceCreate([
            'embarque_id' => 10,
            'armador_id' => 19,
            'mbl_number' => $mbl,
            'status' => $status,
            'created_at' => now(),
            'created_by' => 1,
        ]);
    }
}
