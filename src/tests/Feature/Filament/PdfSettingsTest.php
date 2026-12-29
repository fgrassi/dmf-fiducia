<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\Configuracoes\PdfSettings;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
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

    public function test_the_browser_line_breaks_are_saved_like_the_legacy_ones(): void
    {
        Livewire::test(PdfSettings::class)
            ->fillForm(['observacao' => "Nova\n<strong>condição</strong><br />\nfim"])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame("Nova\r\n<strong>condição</strong><br />\r\nfim", DB::table('config_pdf')->value('observacao'));
    }

    #[DataProvider('refused')]
    public function test_refuses_what_would_be_dangerous_or_break_the_record(string $text): void
    {
        Livewire::test(PdfSettings::class)
            ->fillForm(['observacao' => $text])
            ->call('save')
            ->assertHasFormErrors(['observacao']);

        $this->assertSame(self::CURRENT, DB::table('config_pdf')->value('observacao'));
    }

    public static function refused(): array
    {
        return [
            'imagem' => ['Veja <img src="/etc/passwd">'],
            'link' => ['<a href="http://interno">aqui</a>'],
            'atributo em tag aceita' => ['<p style="color:red">x</p>'],
            'comando do TCPDF' => ['<tcpdf method="Image" />'],
            'emoji' => ['Atenção 🚢'],
            'em branco' => ["  \n "],
        ];
    }

    public function test_only_administrators_open_the_page(): void
    {
        $this->assertTrue(PdfSettings::canAccess());

        DB::table('usuario')->update(['credentials' => 'booking,financial,manager']);
        $this->actingAs(User::first());

        $this->assertFalse(PdfSettings::canAccess());
    }
}
