<?php

namespace App\Actions\Connect;

use App\Enums\SecurityEvent;
use App\Models\ApiConnectCode;
use App\Models\Company;
use App\Models\User;
use App\Services\Audit\SecurityLogRecorder;
use App\Support\Connect\ConnectRequest;
use App\Support\Connect\ConnectRequestValidator;
use Illuminate\Support\Str;
use LogicException;

/**
 * A member approved an app on the connect screen: store what they approved
 * under a one-time code and hand the code back for the redirect. No key exists
 * yet; {@see ExchangeConnectCode} makes it when the app proves it is the one
 * that started the request.
 *
 * The caller has already checked that the member may create API keys here and
 * confirmed who they are.
 */
final class ApproveConnectRequest
{
    public function __construct(private readonly SecurityLogRecorder $recorder) {}

    /**
     * @return string the code, shown to nobody and stored only as its hash
     */
    public function handle(Company $company, User $approver, ConnectRequest $request): string
    {
        // A key with no scopes has full access, so an approval without scopes
        // must be impossible here too, not only at the door.
        if ($request->scopes === [] || array_diff($request->scopes, ConnectRequestValidator::allowedScopes()) !== []) {
            throw new LogicException('A connect request must name scopes the API has.');
        }

        $code = Str::random(64);

        ApiConnectCode::query()->create([
            'company_id' => $company->id,
            'user_id' => $approver->id,
            'code_hash' => ApiConnectCode::hashFor($code),
            'code_challenge' => $request->codeChallenge,
            'redirect_uri' => $request->redirectUri,
            'app_name' => $request->appName,
            'abilities' => $request->scopes,
            'expires_at' => now()->addMinutes(ApiConnectCode::TTL_MINUTES),
        ]);

        $this->recorder->record(SecurityEvent::ApiConnectApproved, $approver, metadata: [
            'company_id' => $company->id,
            'app_name' => $request->appName,
            'app_host' => $request->redirectHost(),
            'abilities' => $request->scopes,
        ], company: $company);

        return $code;
    }
}
