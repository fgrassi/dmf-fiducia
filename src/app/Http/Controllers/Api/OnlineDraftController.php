<?php

namespace App\Http\Controllers\Api;

use App\Actions\Booking\Bls\ReceiveOnlineDraft;
use App\Http\Controllers\Controller;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** POST /api/drafts/create (api/drafts/create do legado): o draft online que a intranet envia ao cliente "enviar". */
class OnlineDraftController extends Controller
{
    public function __invoke(Request $request, ReceiveOnlineDraft $receive): JsonResponse
    {
        // diferente do legado (endpoint aberto): exige o token Bearer, e sem token configurado recusa
        $token = (string) config('services.draft_token.receive_token');

        if ($token === '') {
            return response()->json(['error' => 'Draft receiving not configured'], 503);
        }

        if (! hash_equals($token, (string) $request->bearerToken())) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $data = $request->json()->all();

        if ($data === []) {
            return response()->json(['error' => 'Invalid JSON or empty data'], 400);
        }

        try {
            $id = $receive($data);
        } catch (DomainException $e) {
            return response()->json(['error' => $e->getMessage()], $e->getMessage() === 'Booking not found' ? 404 : 400);
        } catch (QueryException $e) {
            logger()->error('{API Draft} ERRO: '.$e->getMessage());

            return response()->json(['error' => 'Could not save the draft'], 500);
        }

        return response()->json(['status' => 'success', 'message' => 'Draft e equipamentos processados.', 'bl_id' => $id]);
    }
}
