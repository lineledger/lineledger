<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Connect\ExchangeConnectCode;
use App\Exceptions\Api\ProblemException;
use App\Exceptions\Connect\ConnectExchangeRefused;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ExchangeConnectCodeRequest;
use App\Http\Resources\Api\V1\ConnectTokenResource;
use Illuminate\Http\JsonResponse;

/**
 * POST /api/v1/connect/token: the last step of the connect link. An app's
 * server sends the code its redirect address received, with the PKCE verifier
 * it kept, and gets the API key back, once. No API key on this call.
 */
class ConnectTokenController extends Controller
{
    public function __invoke(ExchangeConnectCodeRequest $request, ExchangeConnectCode $exchange): JsonResponse
    {
        try {
            $result = $exchange->handle(
                $request->string('code')->toString(),
                $request->string('code_verifier')->toString(),
                $request->string('redirect_uri')->toString(),
            );
        } catch (ConnectExchangeRefused $e) {
            throw new ProblemException($e->problemType, $e->getMessage());
        }

        // The body holds a credential: nothing between here and the app keeps it.
        return (new ConnectTokenResource($result))->response()
            ->setStatusCode(201)
            ->header('Cache-Control', 'no-store')
            ->header('Pragma', 'no-cache');
    }
}
