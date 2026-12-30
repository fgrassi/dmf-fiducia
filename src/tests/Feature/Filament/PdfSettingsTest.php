<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\Configuracoes\PdfSettings;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class PdfSettingsTest extends TestCase
{
    use LegacySchema;

    private const CURRENT = "Primeira condição\r\n\r\nSegunda condição (valor < USD 10)";

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana', 'senha' => 'x', 'status' => 1, 'credentials' => 'admin'])));
        DB::table('config_pdf')->insert(['config_pdf_id' => 1, 'observacao' => self::CURRENT, 'descricao' => 'fica']);
    }

    public function test_saving_without_editing_keeps_the_text_as_it_was(): void
    {
        Livewire::test(PdfSettings::class)
            ->assertSchemaStateSet(['observacao' => self::CURRENT])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(self::CURRENT, DB::table('config_pdf')->value('observacao'));
        $this->assertSame('fica', DB::table('config_pdf')->value('descricao'));
    }
}
