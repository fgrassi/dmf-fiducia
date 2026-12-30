<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Embarques\Pages\ViewEmbarque;
use App\Filament\Resources\Embarques\RelationManagers\LogsRelationManager;
use App\Models\Embarque;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class BookingLogsTabTest extends TestCase
{
    use LegacySchema;

    public function test_text_escaped_by_who_wrote_the_log_stays_as_text_and_the_log_html_is_sanitized(): void
    {
        $this->actingAs($this->user('booking'));
        $booking = $this->booking();
        $typed = '<a href="https://phishing.test">clique</a><img src="https://externo.test/pixel.png">';
        $id = DB::table('rastreamento')->insertGetId([
            'assunto' => 'Instrução Especial removida', 'ref_embarque' => $booking->getKey(), 'created_at' => '2026-01-02', 'created_time' => '10:00:00', 'created_by' => 1,
            'historico' => '<p>A Instrução Especial "'.e($typed).'" foi removida.</p><script>alert(1)</script>',
        ]);

        Livewire::test(LogsRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => ViewEmbarque::class])
            ->mountTableAction('view', $id)
            ->assertMountedActionModalSeeHtml('&lt;a href&#61;')
            ->assertMountedActionModalDontSeeHtml(['<a href="https://phishing.test"', '<img src="https://externo.test', '<script>alert(1)']);
    }

    private function booking(): Embarque
    {
        return Embarque::find(DB::table('embarque')->insertGetId(['booking' => 'EXP'.random_int(1000, 9999), 'impor_expor' => 'e', 'tipo_embarque' => 'm', 'pessoa_id_representante' => 55]));
    }

    private function user(string $credentials): User
    {
        return User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana'.random_int(1, 99999), 'senha' => 'x', 'status' => 1, 'credentials' => $credentials]));
    }
}
