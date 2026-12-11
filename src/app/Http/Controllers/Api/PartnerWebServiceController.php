<?php

namespace App\Http\Controllers\Api;

use App\Actions\Partners\PowerTradeEvents;
use App\Actions\Partners\RepresentativeShipments;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * cron/wsBeeLogistics, wsMcLogistics e wsPowerTrade (legado): JSON de reservas e eventos que os parceiros consultam. O token (?token= ou
 * Bearer) vem do .env (o legado o trazia fixo no código); sem token configurado o endpoint recusa (503) e com token errado responde 401
 * (o legado respondia uma lista vazia).
 */
class PartnerWebServiceController extends Controller
{
    private const BEE_LOGISTICS = 12440;

    private const MC_LOGISTICS = 43;

    public function beeLogistics(Request $request, RepresentativeShipments $shipments): JsonResponse
    {
        return $this->guarded($request, 'bee_logistics_token', fn () => $shipments(self::BEE_LOGISTICS));
    }

    public function mcLogistics(Request $request, RepresentativeShipments $shipments): JsonResponse
    {
        return $this->guarded($request, 'mc_logistics_token', fn () => $shipments(self::MC_LOGISTICS, digitsOnlyRnc: true));
    }

    public function powerTrade(Request $request, PowerTradeEvents $events): JsonResponse
    {
        return $this->guarded($request, 'power_trade_token', fn () => $events($request->query('data')));
    }

    private function guarded(Request $request, string $config, callable $payload): JsonResponse
    {
        $token = (string) config("services.partners.{$config}");

        if ($token === '') {
            return response()->json(['message' => 'Web service not configured'], 503);
        }

        if (! hash_equals($token, (string) ($request->query('token') ?? $request->bearerToken()))) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        return response()->json($payload());
    }
}
