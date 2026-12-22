<?php

namespace Modules\CreateMyWebsite\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\CreateMyWebsite\Jobs\EbayAccountDeletionJob;
use Modules\CreateMyWebsite\Services\Ebay\EbayAccountDeletionService;
use Modules\CreateMyWebsite\Services\Ebay\EbayConfig;

/**
 * Point d'entrée eBay « Marketplace Account Deletion » : `/api/ebay/account-deletion` (routes/ebay-api.php, groupe
 * `api` : ni session, ni CSRF, ni langue). Sans lui, les clés Production d'une application eBay restent
 * « Non Compliant ».
 *
 *  - GET `?challenge_code=X` : validation de l'adresse par eBay. 200, JSON
 *    `{"challengeResponse": hex(sha256(X + jeton + adresse))}` ({@see EbayConfig::challengeResponse()}).
 *  - POST : une notification. Réponse 204 immédiate. Pseudo inconnu de CMW (presque toujours) : rien d'autre ;
 *    sinon {@see EbayAccountDeletionJob} vérifie la signature et efface.
 */
class EbayAccountDeletionController extends Controller
{
    public function challenge(Request $request): JsonResponse
    {
        $code = (string) $request->query('challenge_code', '');
        if ($code === '' || strlen($code) > 512) {
            return response()->json(['error' => 'challenge_code manquant'], 400);
        }

        return response()->json(['challengeResponse' => EbayConfig::challengeResponse($code)], 200);
    }

    public function notify(Request $request, EbayAccountDeletionService $service): Response|JsonResponse
    {
        $raw = (string) $request->getContent();
        if ($raw === '' || strlen($raw) > EbayAccountDeletionService::MAX_BODY || ! is_array(json_decode($raw, true))) {
            return response()->json(['ok' => false], 400);
        }
        $username = EbayAccountDeletionService::usernameOf($raw);
        if ($username !== null && $service->hasData($username)) {
            EbayAccountDeletionJob::dispatch($raw, (string) $request->header('X-EBAY-SIGNATURE', ''));
        }

        return response()->noContent();
    }
}
