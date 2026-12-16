<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Charges\Pages\ViewCharge;
use App\Filament\Resources\Charges\RelationManagers\NfFilesRelationManager;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\BuildsCharges;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class ChargeNfFilesTabTest extends TestCase
{
    use BuildsCharges;
    use LegacySchema;

    public function test_the_tab_lists_the_invoice_files_of_the_charge_only(): void
    {
        $this->actingAs($this->user('financial'));
        $charge = $this->charge();
        $this->nfFile($charge->id, 'nota 1.pdf', '12345');
        $this->nfFile($this->charge()->id, 'outra.pdf', '999');

        $this->assertTrue(NfFilesRelationManager::canViewForRecord($charge, ViewCharge::class));

        Livewire::test(NfFilesRelationManager::class, ['ownerRecord' => $charge, 'pageClass' => ViewCharge::class])
            ->assertCanSeeTableRecords($charge->nfFiles)
            ->assertCountTableRecords(1)
            ->assertSee(['12345', 'nota 1.pdf'])
            ->assertSeeHtml('/uploads/nfcobranca/nota%201.pdf');
    }

    public function test_the_tab_is_hidden_when_the_charge_has_no_file(): void
    {
        $this->actingAs($this->user('financial'));

        $this->assertFalse(NfFilesRelationManager::canViewForRecord($this->charge(), ViewCharge::class));
    }

    private function nfFile(int $chargeId, string $name, string $number): void
    {
        DB::table('fin_charges_arquivo_nota')->insert([
            'cobranca_id' => $chargeId,
            'arquivo' => $name,
            'numero_nota_fiscal' => $number,
            'created_at' => '2022-05-05 11:35:25',
        ]);
    }
}
