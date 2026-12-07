<?php

namespace App\Filament\Resources\Agents\Pages;

use App\Actions\AgentDirectory\SaveAgent;
use App\Actions\Companies\DeleteCompany;
use App\Filament\Resources\AgentDirectory\AgentDirectoryResource;
use App\Filament\Resources\Agents\AgentResource;
use App\Models\Pessoa;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

/** agente/edit e agente/delete (legado). */
class EditAgent extends EditRecord
{
    protected static string $resource = AgentResource::class;

    protected static ?string $navigationLabel = 'Editar';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-pencil-square';

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->using(fn (Pessoa $record) => app(DeleteCompany::class)($record))
                ->failureNotificationTitle('Agente em uso por outros registros: não pode ser excluído')
                ->successRedirectUrl(AgentDirectoryResource::getUrl()),
        ];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return app(SaveAgent::class)($record, $data, (int) auth()->id());
    }

    protected function getRedirectUrl(): string
    {
        return AgentResource::getUrl('view', ['record' => $this->getRecord()]);
    }
}
