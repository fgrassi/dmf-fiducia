<?php

namespace App\Filament\Pages\Configuracoes;

use App\Actions\PdfSettings\SaveBookingConditions;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/** configuracaoPdf/edit (legado): o texto das condições impresso na Confirmação de Reserva. */
class PdfSettings extends Page
{
    protected static ?string $title = 'Configurações PDF';

    protected static ?string $slug = 'configuracoes/pdf';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static string|UnitEnum|null $navigationGroup = 'Configurações';

    protected static ?int $navigationSort = 11;

    public ?array $data = [];

    /** security.yml do módulo (legado): credencial admin. */
    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->hasLegacyCredential('admin');
    }

    public function mount(): void
    {
        $this->form->fill(['observacao' => SaveBookingConditions::current()]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Textarea::make('observacao')
                    ->label('Condições do embarque')
                    ->helperText('Saem na Confirmação de Reserva de exportação, sob "As informações constantes abaixo regerão este embarque". O mesmo texto é usado por PDFs do sistema antigo.')
                    ->required()
                    ->rows(30)
                    ->rule(fn () => function (string $attribute, mixed $value, Closure $fail) {
                        $problem = SaveBookingConditions::problem((string) $value);
                        $problem && $fail($problem);
                    }),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                Form::make([EmbeddedSchema::make('form')])
                    ->id('form')
                    ->livewireSubmitHandler('save')
                    ->footer([
                        Actions::make([
                            Action::make('save')
                                ->label('Salvar')
                                ->submit('save'),
                        ]),
                    ]),
            ]);
    }

    public function save(): void
    {
        app(SaveBookingConditions::class)($this->form->getState()['observacao']);

        Notification::make()->title('Registro alterado com sucesso.')->success()->send();
    }
}
