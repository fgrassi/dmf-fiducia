<?php

namespace Tests\Feature\Actions\Financeiro;

use App\Filament\Resources\CompanyRates\Pages\ManageCompanyRates;
use Livewire\Livewire;
use Tests\Concerns\BuildsCharges;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class CompanyRatesPdfTest extends TestCase
{
    use BuildsCharges;
    use LegacySchema;

    public function test_print_action_downloads_the_pdf(): void
    {
        $this->actingAs($this->user('financial'));

        Livewire::test(ManageCompanyRates::class)
            ->callAction('print')
            ->assertFileDownloaded('taxas-negociadas.pdf');
    }
}
