<?php

namespace Tests\Concerns;

use App\Models\Embarque;
use Illuminate\Support\Facades\DB;

/** Reserva com armador integrado ao Portal Integrador no banco legado em memória (usar junto com LegacySchema). */
trait BuildsPortalBookings
{
    /** @param  array<string, mixed>  $carrier */
    protected function portalBooking(array $carrier = [], array $booking = []): Embarque
    {
        $carrierId = DB::table('armador')->insertGetId([
            'nome' => 'Armador', 'scac' => 'MAEU', 'integracao_portal' => 1, 'integracao_portal_refs_impo' => null, 'integracao_portal_refs_expo' => null, ...$carrier,
        ]);

        return Embarque::find(DB::table('embarque')->insertGetId([
            'booking' => 'BK'.random_int(10000, 99999), 'impor_expor' => 'i', 'armador_id' => $carrierId, 'master_bl' => 'MBL1', 'house_bl' => 'HBL1', ...$booking,
        ]));
    }

    protected function containers(Embarque $booking, string ...$numbers): void
    {
        $blId = DB::table('bl')->insertGetId(['embarque_id' => $booking->getKey()]);

        foreach ($numbers as $number) {
            DB::table('container')->insert(['bl_id' => $blId, 'numero' => $number]);
        }
    }

    protected function integrator(): void
    {
        config(['services.integrator' => ['url' => 'https://integrator.test', 'client_id' => 'id1', 'client_secret' => 'sec1', 'webhook_url' => 'https://app.test/api/integracao/webhook', 'webhook_secret' => 'whsec']]);
    }
}
