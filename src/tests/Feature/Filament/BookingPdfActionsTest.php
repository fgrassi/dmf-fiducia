<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Embarques\Pages\ViewEmbarque;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class BookingPdfActionsTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana', 'senha' => 'x', 'status' => 1, 'credentials' => 'booking'])));
    }

    public function test_downloads_the_three_pdfs_even_with_a_slash_in_the_booking_number(): void
    {
        $booking = DB::table('embarque')->insertGetId(['booking' => 'AB/12', 'impor_expor' => 'i', 'tipo_embarque' => 'm', 'cliente_id' => 1]);

        Livewire::test(ViewEmbarque::class, ['record' => $booking])
            ->callAction('confirmacaoReserva', ['tipo' => 'alteracao'])
            ->assertFileDownloaded('AB-12.pdf')
            ->callAction('capaProcesso')
            ->assertFileDownloaded('capa_AB-12.pdf')
            ->callAction('shippingInstruction')
            ->assertFileDownloaded('si_AB-12.pdf');
    }

    public function test_the_air_export_has_no_confirmation(): void
    {
        $booking = DB::table('embarque')->insertGetId(['booking' => 'AIR', 'impor_expor' => 'e', 'tipo_embarque' => 'a', 'cliente_id' => 1]);

        Livewire::test(ViewEmbarque::class, ['record' => $booking])
            ->assertActionHidden('confirmacaoReserva')
            ->assertActionVisible('capaProcesso');
    }
}
