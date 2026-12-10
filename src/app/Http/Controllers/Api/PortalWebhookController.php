<?php

namespace App\Http\Controllers\Api;

use App\Actions\Portal\ReceivePortalWebhook;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Throwable;

/**
 * POST /api/integracao/webhook (api/integracao/webhook do legado): callback tracking.events.created do Portal Integrador, assinado com
 * HMAC-SHA256 do corpo (X-Webhook-Signature: sha256=...).
 *
 * Diferente do legado, que aceitava qualquer chamada quando o segredo estava vazio: sem INTEGRATOR_WEBHOOK_SECRET a rota responde 503.
 */
class PortalWebhookController extends Controller
{
    public function __invoke(Request $request, ReceivePortalWebhook $receive): JsonResponse
    {
        $secret = trim((string) config('services.integrator.webhook_secret'));

        if ($secret === '') {
            logger()->error('{Integracao Webhook} INTEGRATOR_WEBHOOK_SECRET não configurado');

            return response()->json(['message' => 'Webhook not configured'], 503);
        }

        $raw = $request->getContent();

        if (! hash_equals('sha256='.hash_hmac('sha256', $raw, $secret), trim((string) $request->header('X-Webhook-Signature')))) {
            logger()->error('{Integracao Webhook} Assinatura inválida');

            return response()->json(['message' => 'Invalid signature'], 401);
        }

        $payload = json_decode($raw, true);

        if (! is_array($payload)) {
            return response()->json(['message' => 'Invalid JSON'], 400);
        }

        $event = $request->header('X-Webhook-Event');

        if ($event && $event !== 'tracking.events.created') {
            return response()->json(['message' => 'Unsupported event'], 400);
        }

        try {
            $result = $receive($payload);
        } catch (InvalidArgumentException $e) {
            logger()->error('{Integracao Webhook} '.$e->getMessage());

            return response()->json(['message' => $e->getMessage()], 422);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['message' => 'Internal error'], 500);
        }

        if (! $result) {
            logger()->error('{Integracao Webhook} Embarque não encontrado para booking='.($payload['referenceValue'] ?? '').' scac='.($payload['carrierCode'] ?? ''));

            return response()->json(['message' => 'Embarque não encontrado para este booking e SCAC.'], 404);
        }

        logger()->info('{Integracao Webhook} embarque_id='.$result['embarque_id'].' created='.$result['created']);

        return response()->json(['ok' => true, ...$result]);
    }
}
