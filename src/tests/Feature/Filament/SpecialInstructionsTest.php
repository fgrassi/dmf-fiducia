<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\Relatorios\SpecialInstructions;
use App\Models\Embarque;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class SpecialInstructionsTest extends TestCase
{
    use LegacySchema;

    public function test_the_page_needs_the_legacy_credential(): void
    {
        $this->actingAs($this->user('booking'));

        $this->get(SpecialInstructions::getUrl())->assertForbidden();

        $this->actingAs($this->user('followup', 'outra'));
        $this->get(SpecialInstructions::getUrl())->assertOk();
    }

    private function booking(string $type, string $status): Embarque
    {
        $booking = Embarque::find(DB::table('embarque')->insertGetId(['booking' => 'BK'.random_int(1000, 9999), 'impor_expor' => $type, 'finalizado' => $status, 'saida_prevista' => '2026-11-20']));
        DB::table('instrucao_especial_embarque')->insert(['embarque_id' => $booking->getKey(), 'instrucao' => 'Primeira', 'created_at' => '2026-11-01', 'created_by' => 1]);

        return $booking;
    }

    private function user(string $credentials, string $login = 'ana'): User
    {
        return User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => $login, 'senha' => 'x', 'status' => 1, 'credentials' => $credentials]));
    }
}
