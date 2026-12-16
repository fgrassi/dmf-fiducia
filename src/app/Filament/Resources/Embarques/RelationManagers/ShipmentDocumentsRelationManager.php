<?php

namespace App\Filament\Resources\Embarques\RelationManagers;

use App\Actions\Booking\ShipmentDocuments\AddShipmentDocument;
use App\Actions\Booking\ShipmentDocuments\SendBlCopies;
use App\Actions\Booking\ShipmentDocuments\SendPreAdvise;
use App\Actions\Booking\ShipmentDocuments\ShipmentDocuments;
use App\Actions\Booking\ShipmentDocuments\ToggleMblApproval;
use App\Actions\Booking\ShippingInstruction\AddInstructionFile;
use App\Filament\Resources\PaymentOrders\PaymentOrderResource;
use App\Models\Embarque;
use App\Models\EmbEmbarqueFile;
use Closure;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Throwable;

/** Aba Documentos de Embarque (booking/documentosEmbarque do legado): arquivos, aprovação do MBL, pré-aviso e envio dos BLs. */
class ShipmentDocumentsRelationManager extends RelationManager
{
    protected static string $relationship = 'shipmentFiles';

    protected static ?string $title = 'Documentos de Embarque';

    public function isReadOnly(): bool
    {
        return false;
    }

    /** Nas reservas canceladas e suspensas o legado só mostra a aba à diretoria e ao financeiro. */
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        if (! in_array($ownerRecord->tipo_embarque, ['m', 'a'], true)) {
            return false;
        }

        return ! in_array($ownerRecord->finalizado, ['c', 'p'], true)
            || auth()->user()->hasLegacyCredential('director')
            || auth()->user()->hasLegacyCredential('financial');
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => ShipmentDocuments::listing($query, $this->booking())->with('file'))
            ->defaultSort('id')
            ->paginated(false)
            ->description(fn () => $this->summary())
            ->emptyStateHeading('Nenhum documento adicionado')
            ->columns([
                TextColumn::make('file.name')
                    ->label('Arquivo')
                    ->url(fn (EmbEmbarqueFile $record) => $record->file ? Storage::disk('tracking_uploads')->url('docs_emb/'.rawurlencode($record->file->name)) : null, true),
                TextColumn::make('ref_file_type')
                    ->label('Tipo')
                    ->formatStateUsing(fn ($state) => DB::table('emb_embarque_files_types')->where('id', $state)->value('name')),
                TextColumn::make('file.created_at')
                    ->label('Data')
                    ->date('d/m/Y'),
                TextColumn::make('mbl')
                    ->label('MBL')
                    ->badge()
                    ->state(fn (EmbEmbarqueFile $record) => $this->booking()->impor_expor === 'i' && (int) $record->ref_file_type === ShipmentDocuments::MASTER_BL
                        ? ($record->file?->status === ShipmentDocuments::APPROVED ? 'Aprovado' : 'Não Aprovado')
                        : null)
                    ->color(fn (string $state) => $state === 'Aprovado' ? 'success' : 'warning'),
            ])
            ->headerActions([
                $this->addAction(),
                $this->preAdviseAction(),
                $this->blCopiesAction(),
            ])
            ->recordActions([
                Action::make('aprovarMbl')
                    ->label(fn (EmbEmbarqueFile $record) => $record->file?->status === ShipmentDocuments::APPROVED ? 'Desaprovar MBL' : 'Aprovar MBL')
                    ->icon('heroicon-o-check-badge')
                    ->requiresConfirmation()
                    ->visible(fn (EmbEmbarqueFile $record) => $record->file && ToggleMblApproval::allows($this->booking(), $record, auth()->user()))
                    ->action(fn (EmbEmbarqueFile $record) => $this->run(
                        fn () => app(ToggleMblApproval::class)($this->booking(), $record, auth()->user()),
                        'Aprovação do MBL atualizada',
                    )),
                DeleteAction::make()
                    ->visible(fn () => $this->canChange())
                    ->modalHeading('Excluir documento?'),
            ]);
    }

    private function addAction(): Action
    {
        return Action::make('adicionar')
            ->label('Adicionar documento')
            ->visible(fn () => $this->canChange())
            ->icon('heroicon-o-paper-clip')
            ->schema([
                Select::make('type')
                    ->label('Tipo de arquivo')
                    ->options(fn () => DB::table('emb_embarque_files_types')->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable()
                    ->required()
                    ->live()
                    ->createOptionForm([TextInput::make('name')->label('Nome do tipo')->required()->maxLength(255)])
                    ->createOptionUsing(fn (array $data) => DB::table('emb_embarque_files_types')->insertGetId(['name' => $data['name']])),
                PaymentOrderResource::payerBankSelect()
                    ->visible(fn (Get $get) => (int) $get('type') === EmbEmbarqueFile::PAYMENT_RECEIPT),
                // A extensão é conferida no servidor: .msg chega do navegador sem tipo MIME confiável.
                FileUpload::make('file')
                    ->label('Arquivo')
                    ->required()
                    ->storeFiles(false)
                    ->rule(fn () => function (string $attribute, mixed $value, Closure $fail) {
                        in_array(strtolower($value->getClientOriginalExtension()), AddInstructionFile::DOCUMENT_EXTENSIONS, true)
                            || $fail('Tipo de arquivo não aceito.');
                    })
                    ->maxSize(20480),
            ])
            ->action(fn (array $data) => $this->run(
                fn () => app(AddShipmentDocument::class)($this->booking(), (int) $data['type'], $data['file'], auth()->user(), isset($data['payer_bank']) ? (int) $data['payer_bank'] : null),
                'Documento adicionado',
            ));
    }

    private function preAdviseAction(): Action
    {
        return Action::make('preAviso')
            ->label('Enviar Pré-Aviso')
            ->icon('heroicon-o-paper-airplane')
            ->color('gray')
            ->visible(fn () => $this->canChange() && SendPreAdvise::allows($this->booking()))
            ->modalHeading('Enviar Pré-Aviso')
            ->modalDescription(function () {
                $contacts = SendPreAdvise::recipients($this->booking());

                return $contacts === []
                    ? 'Nenhum contato associado ao Agente: só a caixa do pré-aviso vai receber. Inclua os contatos antes de enviar.'
                    : 'Contatos do agente: '.implode(', ', $contacts);
            })
            ->modalSubmitActionLabel('Enviar')
            ->schema([Textarea::make('obs')->label('Observação')->rows(5)->maxLength(2000)])
            ->action(fn (array $data) => $this->run(
                fn () => app(SendPreAdvise::class)($this->booking(), auth()->user(), (string) ($data['obs'] ?? '')),
                'Pré-aviso enviado',
            ));
    }

    private function blCopiesAction(): Action
    {
        $label = fn () => $this->booking()->impor_expor === 'e' ? 'Enviar cópia HBL/MBL' : 'Enviar HBL/MBL para desconsolidação';

        return Action::make('enviarBls')
            ->label($label)
            ->icon('heroicon-o-envelope')
            ->color('gray')
            ->visible(fn () => $this->canChange() && SendBlCopies::sentAt($this->booking()) === null)
            ->modalHeading($label)
            ->modalDescription(function () {
                $contacts = SendBlCopies::recipients($this->booking());

                return $contacts === []
                    ? 'Nenhum contato para receber os documentos foi encontrado. Gentileza revisar os contatos do Despachante.'
                    : 'Contatos do despachante: '.implode(', ', $contacts);
            })
            ->modalSubmitActionLabel('Enviar')
            ->schema([Textarea::make('obs')->label('Observação')->rows(5)->maxLength(2000)])
            ->action(fn (array $data) => $this->run(
                fn () => app(SendBlCopies::class)($this->booking(), auth()->user(), (string) ($data['obs'] ?? '')),
                'Documentos enviados',
            ));
    }

    private function run(Closure $action, string $success): void
    {
        try {
            $action();
        } catch (DomainException $e) {
            Notification::make()->title($e->getMessage())->danger()->persistent()->send();

            return;
        } catch (Throwable $e) {
            report($e);
            Notification::make()->title('Não foi possível concluir a operação.')->danger()->send();

            return;
        }

        Notification::make()->title($success)->success()->send();
    }

    private function canChange(): bool
    {
        return ShipmentDocuments::allowsChanges($this->booking(), auth()->user());
    }

    private function booking(): Embarque
    {
        /** @var Embarque */
        return $this->getOwnerRecord();
    }

    /** Quando o pré-aviso e os BLs já foram. */
    private function summary(): ?HtmlString
    {
        $sent = array_filter([
            'Pré-Aviso enviado em ' => SendPreAdvise::sentAt($this->booking()),
            'HBL/MBL enviado em ' => SendBlCopies::sentAt($this->booking()),
        ]);

        return $sent ? new HtmlString(collect($sent)->map(fn (string $date, string $label) => e($label.Carbon::parse($date)->format('d/m/Y')))->implode('<br>')) : null;
    }
}
