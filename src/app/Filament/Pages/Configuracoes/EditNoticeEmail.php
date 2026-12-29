<?php

namespace App\Filament\Pages\Configuracoes;

use App\Actions\Notices\NoticeFields;
use App\Actions\Notices\NoticeTable;
use App\Actions\Notices\NoticeTexts;
use App\Actions\Notices\RenderNoticeEmail;
use App\Actions\Notices\UpdateNoticeSetting;
use App\Enums\Alert;
use App\Enums\Notice;
use App\Models\NoticeSetting;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;

/**
 * Montagem do e-mail de um aviso (abre pelo botão "E-mail" da tela Avisos por e-mail): assunto, texto em HTML com as variáveis,
 * os campos da tabela {{lista}} e, ao lado, a pré-visualização com dados de exemplo. Em branco ou igual ao padrão vale NoticeTexts.
 */
class EditNoticeEmail extends Page
{
    protected static ?string $slug = 'configuracoes/avisos-por-email/{notice}';

    protected static bool $shouldRegisterNavigation = false;

    public string $notice = '';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return NoticeSettings::canAccess();
    }

    public function mount(string $notice): void
    {
        abort_unless(Notice::tryFrom($notice) ?? Alert::tryFrom($notice), 404);

        $this->notice = $notice;
        $this->form->fill($this->saved());
    }

    public function getTitle(): string|Htmlable
    {
        return 'E-mail: '.$this->case()->label();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('back')
                ->label('Voltar')
                ->icon(Heroicon::ArrowLeft)
                ->color('gray')
                ->url(NoticeSettings::getUrl()),
            Action::make('restoreDefault')
                ->label('Restaurar o padrão')
                ->icon(Heroicon::ArrowUturnLeft)
                ->color('gray')
                ->requiresConfirmation()
                ->modalDescription('O assunto, o texto e as colunas voltam ao padrão (só vale depois de salvar).')
                ->action(fn () => $this->form->fill($this->defaults())),
        ];
    }

    public function form(Schema $schema): Schema
    {
        $default = NoticeTexts::for($this->case());
        $fields = $this->fields();
        $list = NoticeFields::isList($this->case());

        return $schema
            ->statePath('data')
            ->components([
                Grid::make(['default' => 1, 'xl' => 2])
                    ->schema([
                        Group::make([
                            Section::make('Assunto e texto')
                                ->schema([
                                    TextInput::make('subject')
                                        ->label('Assunto')
                                        ->placeholder($default['subject'])
                                        ->helperText('Variáveis no formato {{variavel}}.')
                                        ->maxLength(255)
                                        ->live(onBlur: true),
                                    Select::make('insert_body_tag')
                                        ->label('Inserir variável no texto')
                                        ->options(array_map(fn (array $tag): string => $tag['label'], $default['tags']))
                                        ->searchable()
                                        ->live()
                                        ->dehydrated(false)
                                        ->afterStateUpdated(function (?string $state, Get $get, Set $set): void {
                                            if (blank($state)) {
                                                return;
                                            }

                                            $set('body', $get('body').'{{'.$state.'}}');
                                            $set('insert_body_tag', null);
                                        }),
                                    // HTML editado direto, como nos Textos de E-mail (IC): o editor rico apaga o <font> e os estilos
                                    Textarea::make('body')
                                        ->label('Corpo (HTML)')
                                        ->helperText('Marcadores: '.collect($default['tags'])->keys()->map(fn (string $tag) => '{{'.$tag.'}}')->implode(' ').'. O {{lista}} e os outros marcadores de tabela entram com o HTML que a rotina calcula.')
                                        ->rows(22)
                                        ->extraInputAttributes(['class' => 'font-mono text-sm'])
                                        ->live(onBlur: true),
                                ]),
                            ...($fields === [] ? [] : [
                                Section::make($list ? 'Campos de cada item da lista {{lista}}' : 'Colunas da tabela {{lista}}')
                                    ->description($list ? 'Escolha os campos de cada item, na ordem que quiser; eles saem separados por " - ".' : 'Escolha os campos da tabela, na ordem que quiser. O título em branco usa o nome do campo.')
                                    ->schema([
                                        Repeater::make('columns')
                                            ->hiddenLabel()
                                            ->addActionLabel('Adicionar coluna')
                                            ->minItems(1)
                                            ->live()
                                            ->schema([
                                                Select::make('field')
                                                    ->label('Campo')
                                                    ->options($fields)
                                                    ->required()
                                                    ->live(),
                                                TextInput::make('label')
                                                    ->label('Título')
                                                    ->visible(! $list)
                                                    ->placeholder(fn (Get $get): string => $fields[$get('field')] ?? '')
                                                    ->live(onBlur: true),
                                            ])
                                            ->columns(2),
                                    ]),
                            ]),
                        ]),
                        Section::make('Pré-visualização (dados de exemplo)')
                            ->schema([Text::make(fn (): HtmlString => $this->preview())]),
                    ]),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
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
        $data = $this->form->getState();
        $default = NoticeTexts::for($this->case());
        $body = str_replace("\r\n", "\n", (string) ($data['body'] ?? ''));
        $changes = [
            'subject' => filled($data['subject'] ?? null) && $data['subject'] !== $default['subject'] ? $data['subject'] : null,
            'body' => filled($body) && $body !== $default['body'] ? $body : null,
        ];

        if ($this->fields() !== []) {
            $columns = collect($data['columns'])
                ->map(fn (array $column): array => ['field' => $column['field'], 'label' => ! NoticeFields::isList($this->case()) && filled($column['label'] ?? null) && $column['label'] !== $this->fields()[$column['field']] ? $column['label'] : null])
                ->values();
            $defaults = collect(NoticeFields::defaults($this->case()))->map(fn (array $column): array => ['field' => $column[0], 'label' => $column[1]]);
            $title = fn (array $column): array => [$column['field'], $column['label'] ?? $this->fields()[$column['field']]];
            $changes['columns'] = $columns->map($title)->all() === $defaults->map($title)->all() ? null : $columns->all();
        }

        app(UpdateNoticeSetting::class)($this->case(), $changes);

        Notification::make()->title('E-mail salvo')->success()->send();
    }

    private function case(): Notice|Alert
    {
        return Notice::tryFrom($this->notice) ?? Alert::from($this->notice);
    }

    /** @return array<string, string> campo => rótulo da tabela; vazio nos avisos sem tabela editável */
    private function fields(): array
    {
        return array_map(fn (array $field): string => $field[0], NoticeFields::catalog($this->case()));
    }

    /** @return array{subject: string, body: string, columns: list<array{field: string, label: string}>} o que está salvo, ou o padrão */
    private function saved(): array
    {
        $setting = NoticeSetting::for($this->notice);
        $default = NoticeTexts::for($this->case());
        $fields = $this->fields();

        return [
            'subject' => $setting?->subject ?? $default['subject'],
            'body' => $setting?->body ?? $default['body'],
            'columns' => array_map(
                fn (array $column): array => ['field' => $column['field'], 'label' => $column['title'] === $fields[$column['field']] ? '' : $column['title']],
                NoticeFields::columns($this->case()),
            ),
        ];
    }

    /** @return array{subject: string, body: string, columns: list<array{field: string, label: string}>} */
    private function defaults(): array
    {
        $default = NoticeTexts::for($this->case());
        $fields = $this->fields();

        return [
            'subject' => $default['subject'],
            'body' => $default['body'],
            'columns' => array_map(fn (array $column): array => ['field' => $column[0], 'label' => $column[1] !== null && $column[1] !== $fields[$column[0]] ? $column[1] : ''], NoticeFields::defaults($this->case())),
        ];
    }

    private function preview(): HtmlString
    {
        $notice = $this->case();
        $samples = array_map(fn (array $tag): string => $tag['sample'], NoticeTexts::for($notice)['tags']);
        $fields = $this->fields();

        if ($fields !== []) {
            $titles = collect($this->data['columns'] ?? [])
                ->filter(fn (array $column): bool => filled($column['field'] ?? null))
                ->map(fn (array $column): string => filled($column['label'] ?? null) ? $column['label'] : ($fields[$column['field']] ?? ''));
            $samples['lista'] = NoticeFields::isList($notice)
                ? NoticeTable::items([$titles->map(fn () => '...')->all(), $titles->map(fn () => '...')->all()])
                : NoticeTable::html($titles->all(), [$titles->map(fn () => '...')->all(), $titles->map(fn () => '...')->all()]);
        }

        [$subject, $html] = app(RenderNoticeEmail::class)->render($notice, $this->data['subject'] ?? null, $this->data['body'] ?? null, $samples);

        // iframe sem scripts: o corpo é HTML livre da tela
        return new HtmlString('<p class="mb-2 font-semibold">'.e($subject).'</p><iframe sandbox="" class="w-full rounded border border-gray-300" style="height: 36rem; background: #fff" srcdoc="'.e('<body style="font-family: sans-serif; font-size: 14px">'.$html.'</body>').'"></iframe>');
    }
}
