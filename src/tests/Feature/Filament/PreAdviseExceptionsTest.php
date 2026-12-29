<?php

namespace Tests\Feature\Filament;

use App\Actions\Reports\PreAdviseExceptions;
use App\Filament\Pages\Relatorios\PreAdviseExceptionsPage;
use App\Models\Embarque;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class PreAdviseExceptionsTest extends TestCase
{
    use LegacySchema;

    public function test_lists_only_departed_maritime_exports_without_pre_advise_or_exception(): void
    {
        $this->travelTo('2026-12-10');
        $this->actingAs($this->user('followup'));
        $listed = $this->booking();
        $others = [
            $this->booking(['impor_expor' => 'i']),
            $this->booking(['tipo_embarque' => 'a']),
            $this->booking(['finalizado' => 'c']),
            $this->booking(['house_bl' => 'BL DIRETO 1']),
            $this->booking(['saida_efetiva' => '2026-12-06']),
            $this->booking(['saida_efetiva' => '2015-09-29']),
            $this->booking([], departure: false),
            $withAdvise = $this->booking(),
            $dismissed = $this->booking(),
        ];
        DB::table('emb_pre_advise')->insert(['ref_embarque' => $withAdvise->getKey(), 'obs' => '', 'created_at' => '2026-12-01']);
        DB::table('excecao_pre_alerta')->insert(['embarque_id' => $dismissed->getKey(), 'created_by' => 1]);

        Livewire::test(PreAdviseExceptionsPage::class)
            ->assertCanSeeTableRecords([$listed])
            ->assertCanNotSeeTableRecords($others)
            ->assertCountTableRecords(1);
    }

    public function test_dismissing_saves_the_justification_and_takes_the_booking_off_the_list(): void
    {
        $this->actingAs($user = $this->user('followup'));
        $booking = $this->booking();

        Livewire::test(PreAdviseExceptionsPage::class)
            ->callTableAction('baixar', $booking, ['justificativa' => 'Carga consolidada'])
            ->assertCountTableRecords(0);

        $this->assertDatabaseHas('excecao_pre_alerta', ['embarque_id' => $booking->getKey(), 'justificativa' => 'Carga consolidada', 'created_by' => $user->getKey()]);
    }

    public function test_a_booking_off_the_list_cannot_be_dismissed(): void
    {
        $booking = $this->booking(['impor_expor' => 'i']);

        $this->expectException(DomainException::class);
        try {
            app(PreAdviseExceptions::class)->dismiss($booking->getKey(), 'x', $this->user('followup'));
        } finally {
            $this->assertDatabaseCount('excecao_pre_alerta', 0);
        }
    }

    public function test_the_page_needs_the_legacy_credential(): void
    {
        $this->actingAs($this->user('booking'));
        $this->get(PreAdviseExceptionsPage::getUrl())->assertForbidden();

        $this->actingAs($this->user('followup', 'outra'));
        $this->get(PreAdviseExceptionsPage::getUrl())->assertOk();
    }

    public function test_a_user_restricted_to_imports_cannot_open_or_dismiss(): void
    {
        $restricted = $this->user('followup,import');
        $booking = $this->booking();

        $this->actingAs($restricted);
        $this->get(PreAdviseExceptionsPage::getUrl())->assertForbidden();

        $this->expectException(DomainException::class);
        try {
            app(PreAdviseExceptions::class)->dismiss($booking->getKey(), 'x', $restricted);
        } finally {
            $this->assertDatabaseCount('excecao_pre_alerta', 0);
        }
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
