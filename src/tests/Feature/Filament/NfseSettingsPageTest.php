<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\Configuracoes\NfseSettings;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

/**
 * No legado o security.yml pedia `[[admin, financial]]`, que o hasCredential antigo só deixava passar para admin;
 * o novo segue a intenção (admin ou financial). Este teste fixa essa decisão por credencial.
 */
class NfseSettingsPageTest extends TestCase
{
    use LegacySchema;

    #[DataProvider('allowed')]
    public function test_opens_the_page_for_admin_and_financial(string $credentials): void
    {
        $this->actingAs($this->user($credentials))->get(NfseSettings::getUrl())->assertOk();
    }

    #[DataProvider('refused')]
    public function test_forbids_the_page_for_every_other_credential(string $credentials): void
    {
        $this->actingAs($this->user($credentials))->get(NfseSettings::getUrl())->assertForbidden();
    }

    /** @return array<string, array{string}> */
    public static function allowed(): array
    {
        return ['admin' => ['admin'], 'financial' => ['financial']];
    }

    /** @return array<string, array{string}> */
    public static function refused(): array
    {
        return ['manager' => ['manager'], 'director' => ['director'], 'booking' => ['booking'], 'it' => ['it'], 'none' => ['']];
    }

    private function user(string $credentials): User
    {
        return User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana'.uniqid(), 'senha' => 'x', 'status' => 1, 'credentials' => $credentials]));
    }
}
