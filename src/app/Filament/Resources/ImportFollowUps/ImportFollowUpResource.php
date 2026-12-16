<?php

namespace App\Filament\Resources\ImportFollowUps;

use App\Actions\Followup\FollowUpsQuery;
use App\Filament\Resources\ExportFollowUps\ExportFollowUpResource;
use App\Filament\Resources\ImportFollowUps\Pages\ManageImportFollowUps;
use App\Filament\Support\FollowUpResource;

/** followup (legado): Follow Up IMPO. */
class ImportFollowUpResource extends FollowUpResource
{
    protected static ?string $navigationLabel = 'Follow Up';

    protected static ?string $slug = 'follow-up-impo';

    protected static ?int $navigationSort = 1;

    protected static string $area = FollowUpsQuery::IMPORT;

    protected static array $types = ['i', 'f'];

    /** O item do menu fica marcado também na outra aba. */
    public static function getNavigationItemActiveRoutePattern(): string|array
    {
        return [static::getRouteBaseName().'.*', ExportFollowUpResource::getRouteBaseName().'.*'];
    }

    public static function getPages(): array
    {
        return ['index' => ManageImportFollowUps::route('/')];
    }
}
