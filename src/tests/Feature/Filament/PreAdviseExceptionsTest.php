<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\Relatorios\PreAdviseExceptionsPage;
use App\Models\Embarque;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class PreAdviseExceptionsTest extends TestCase
{
    use LegacySchema;

    public function test_dismissing_saves_the_justification_and_takes_the_booking_off_the_list(): void
    {
        $this->actingAs($user = $this->user('followup'));
        $booking = $this->booking();

        Livewire::test(PreAdviseExceptionsPage::class)
            ->callTableAction('baixar', $booking, ['justificativa' => 'Carga consolidada'])
            ->assertCountTableRecords(0);

        $this->assertDatabaseHas('excecao_pre_alerta', ['embarque_id' => $booking->getKey(), 'justificativa' => 'Carga consolidada', 'created_by' => $user->getKey()]);
    }

    public function test_the_page_needs_the_legacy_credential(): void
    {
        $this->actingAs($this->user('booking'));
        $this->get(PreAdviseExceptionsPage::getUrl())->assertForbidden();

        $this->actingAs($this->user('followup', 'outra'));
        $this->get(PreAdviseExceptionsPage::getUrl())->assertOk();
    }

    private function booking(array $attributes = [], bool $departure = true): Embarque
    {
        $id = DB::table('embarque')->insertGetId([
            'booking' => 'BK'.random_int(1000, 99999), 'impor_expor' => 'e', 'tipo_embarque' => 'm', 'finalizado' => 'n',
            'house_bl' => 'HBL1', 'saida_efetiva' => '2026-11-20', ...$attributes,
        ]);
        $departure && DB::table('departure_confirmation')->insert(['ref_embarque' => $id, 'created_by' => 1]);

        return Embarque::find($id);
    }

    private function user(string $credentials, string $login = 'ana'): User
    {
        return User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => $login, 'senha' => 'x', 'status' => 1, 'credentials' => $credentials]));
    }
}
