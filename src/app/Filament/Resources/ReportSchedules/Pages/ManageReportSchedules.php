<?php

namespace App\Filament\Resources\ReportSchedules\Pages;

use App\Filament\Resources\ReportSchedules\ReportScheduleResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;
use Illuminate\Support\Arr;

class ManageReportSchedules extends ManageRecords
{
    protected static string $resource = ReportScheduleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Agendar Envio')
                ->createAnother(false)
                // relEnvioRelatorio/save (legado): o cron só lê a hora de horario_envio; a data é a do agendamento.
                ->mutateDataUsing(fn (array $data) => [
                    ...Arr::except($data, 'hora_envio'),
                    'horario_gravou' => now()->format('Y-m-d H:i:s'),
                    'horario_envio' => today()->setTime((int) $data['hora_envio'], 0)->format('Y-m-d H:i:s'),
                ]),
        ];
    }
}
