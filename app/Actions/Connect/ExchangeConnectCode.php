<?php

namespace App\Actions\Connect;

use App\Contracts\CompanyAccess;
use App\Enums\Activity;
use App\Enums\PermissionAction;
use App\Enums\SecurityEvent;
use App\Enums\SensitiveFeature;
use App\Exceptions\Connect\ConnectExchangeRefused;
use App\Exceptions\Security\TwoFactorRequiredException;
use App\Models\ApiConnectCode;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\User;
use App\Services\Audit\SecurityLogRecorder;
use App\Support\Api\OrganizationWriteLock;
use App\Support\Api\ProblemType;
use App\Support\Connect\ConnectRequest;
use App\Support\Connect\ConnectRequestValidator;
use App\Support\Security\SensitiveFeatureGate;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Swaps the one-time code from the connect screen for an ordinary API key.
 * The caller holds no key and isn't signed in: the code and the PKCE verifier
 * are what it has.
 *
 *  1. The code is claimed with one compare-and-set UPDATE (unused, unexpired),
 *     so of any number of presentations exactly one gets further. From then on
 *     it is spent, whatever the rest decides; a claim that then fails step 2
 *     is written to the security log.
 *  2. The redirect address must be the approved one, character for character,
 *     and SHA-256 of the verifier must be the approved challenge.
 *  3. The approver must still be an active member who may create API keys, as
 *     if they were creating this key by hand right now: the installation's
 *     two-factor rule for API access and the organization's own included.
 *  4. The key is minted with the approved scopes and the approver as its
 *     creator, so it is capped at their role like any other key.
 *
 * A code that turns up a second time is always refused. The key made from it
 * is revoked only when the second presentation is a complete one, the approved
 * address and the right verifier, made while the code would still have been
 * good: then two parties hold everything, and only one of them should. The
 * code alone proves little. It travels as a GET parameter, so it sits in the
 * browser's history and the app's access log, and whoever reads it there must
 * not be able to switch the key off.
 *
 * Like every write of the API it takes its turn with the organization's others
 * (OrganizationWriteLock). No key names the organization here, so the lock can
 * only be asked for once the code has been found.
 *
 * The claim and the mint, or the revocation, share a transaction. A second
 * presentation waits for it, then finds the key to revoke; it can never slip in
 * between. Refusals after the claim are returned out of the transaction, not
 * thrown through it, so the claim still commits.
 */
final class ExchangeConnectCode
{
    public function __construct(
        private readonly SecurityLogRecorder $recorder,
        private readonly SensitiveFeatureGate $gate,
        private readonly CompanyAccess $access,
    ) {}

    /**
     * @return array{key: CompanyApiKey, plaintext: string, company: Company}
     *
     * @throws ConnectExchangeRefused
     * @throws TwoFactorRequiredException
     */
    public function handle(#[\SensitiveParameter] string $code, #[\SensitiveParameter] string $verifier, string $redirectUri): array
    {
        $pending = ApiConnectCode::query()->withoutGlobalScopes()
            ->where('code_hash', ApiConnectCode::hashFor($code))
            ->first();

        if ($pending === null) {
            throw self::invalid();
        }

        $outcome = OrganizationWriteLock::during((int) $pending->company_id, request(), fn (): array|Throwable => DB::transaction(function () use ($pending, $verifier, $redirectUri): array|Throwable {
            $claimed = ApiConnectCode::query()->withoutGlobalScopes()
                ->whereKey($pending->id)
                ->whereNull('used_at')
                ->where('expires_at', '>', now())
                ->update(['used_at' => now()]);

            if ($claimed !== 1) {
                $this->revokeIfReplayed($pending, $verifier, $redirectUri);

                return self::invalid();
            }

            [$addressMatches, $verifierMatches] = self::proof($pending, $verifier, $redirectUri);

            if (! $addressMatches || ! $verifierMatches) {
                // Somebody had the organization's code and not the rest. It
                // is spent now; say so where the organization can see it,
                // with the address it came from (the recorder adds that).
                $this->recorder->record(SecurityEvent::ApiConnectRefused, metadata: [
                    'company_id' => $pending->company_id,
                    'app_name' => $pending->app_name,
                    'app_host' => ConnectRequest::hostOf($pending->redirect_uri),
                    'approved_by_user_id' => $pending->user_id,
                    'actor' => 'connect',
                    'reason' => $verifierMatches ? 'redirect_uri_mismatch' : 'code_verifier_mismatch',
                ], company: Company::query()->withTrashed()->find($pending->company_id));

                return self::invalid();
            }

            return $this->mint($pending);
        }));

        if ($outcome instanceof Throwable) {
            throw $outcome;
        }

        return $outcome;
    }

    /**
     * The PKCE S256 challenge for a verifier: base64url(SHA-256(verifier)),
     * unpadded (RFC 7636 §4.2).
     */
    public static function challengeFor(#[\SensitiveParameter] string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    /**
     * Whether the presentation names the approved redirect address, and
     * whether its verifier hashes to the approved challenge. Both are always
     * worked out, in constant time.
     *
     * @return array{0: bool, 1: bool}
     */
    private static function proof(ApiConnectCode $pending, #[\SensitiveParameter] string $verifier, string $redirectUri): array
    {
        return [
            hash_equals($pending->redirect_uri, $redirectUri),
            hash_equals($pending->code_challenge, self::challengeFor($verifier)),
        ];
    }

    /**
     * @return array{key: CompanyApiKey, plaintext: string, company: Company}|Throwable
     */
    private function mint(ApiConnectCode $pending): array|Throwable
    {
        $company = Company::query()->find($pending->company_id);
        $approver = User::query()->find($pending->user_id);
        $abilities = array_values((array) $pending->abilities);

        // A deleted organization, or scopes that would make a full-access key:
        // nothing a caller can put right, so nothing more is said.
        if ($company === null || $approver === null
            || $abilities === [] || array_diff($abilities, ConnectRequestValidator::allowedScopes()) !== []) {
            return self::invalid();
        }

        if ($this->access->isReadOnly($company)) {
            return new ConnectExchangeRefused(ProblemType::OrganizationReadOnly, 'This organization is read-only: no API key can be created for it.');
        }

        if ($approver->isDisabled()
            || ! $approver->belongsToCompany($company)
            || ! $approver->permissions($company)->allows(Activity::ApiKeys, PermissionAction::Create)) {
            return new ConnectExchangeRefused(ProblemType::InsufficientPermission, 'The person who approved this connection may no longer create API keys in the organization.');
        }

        $refusal = $this->gate->refusal(SensitiveFeature::Api, $company, $approver);

        if ($refusal !== null) {
            return new TwoFactorRequiredException(SensitiveFeature::Api, $refusal);
        }

        // The organization's own rule (EnforceTwoFactor), which would keep the
        // approver off its pages right now, the API keys page included.
        if ($company->awaitsTwoFactorFrom($approver)) {
            return new TwoFactorRequiredException(SensitiveFeature::Api, 'This organization requires two-factor authentication of the person who approved this connection, and they don\'t have it turned on.');
        }

        $minted = CompanyApiKey::mint($company, $pending->app_name, $approver->id, $abilities);
        $key = $minted['key'];

        $key->forceFill(['connected_app_host' => ConnectRequest::hostOf($pending->redirect_uri)])->save();

        ApiConnectCode::query()->withoutGlobalScopes()->whereKey($pending->id)->update(['company_api_key_id' => $key->id]);

        $this->recorder->record(SecurityEvent::ApiKeyCreated, $approver, metadata: [
            'company_id' => $company->id,
            'api_key_id' => $key->id,
            'label' => $key->label,
            'expires_at' => null,
            'via' => 'connect',
            'app_host' => $key->connected_app_host,
        ], company: $company);

        return ['key' => $key, 'plaintext' => $minted['plaintext'], 'company' => $company];
    }

    /**
     * The claim found the code already used, expired or gone. Revoke the key
     * made from it only for a second complete exchange inside the code's ten
     * minutes (see the class comment); anything less leaves the key alone.
     */
    private function revokeIfReplayed(ApiConnectCode $pending, #[\SensitiveParameter] string $verifier, string $redirectUri): void
    {
        // Null when the row went between the lookup and the claim: pruned, or
        // dropped with its approver's access.
        $current = $pending->fresh();

        if ($current === null || $current->used_at === null || $current->company_api_key_id === null) {
            return;
        }

        [$addressMatches, $verifierMatches] = self::proof($current, $verifier, $redirectUri);

        if (! $addressMatches || ! $verifierMatches || ! $current->expires_at->isFuture()) {
            return;
        }

        $key = CompanyApiKey::query()->withoutGlobalScopes()->whereKey($current->company_api_key_id)->first();

        if ($key === null || $key->revoked_at !== null) {
            return;
        }

        $key->revoke();

        // Nobody signed in did this: the row has no user, and says what did.
        // Filed under the organization even if it has been deleted since.
        $this->recorder->record(SecurityEvent::ApiKeyRevoked, metadata: [
            'company_id' => $key->company_id,
            'api_key_id' => $key->id,
            'label' => $key->label,
            'actor' => 'connect',
            'reason' => 'connect_code_replayed',
        ], company: Company::query()->withTrashed()->find($key->company_id));
    }

    /**
     * One answer for every way a code can be wrong, so a caller learns nothing
     * about a code it shouldn't have.
     */
    private static function invalid(): ConnectExchangeRefused
    {
        return new ConnectExchangeRefused(
            ProblemType::ConnectCodeInvalid,
            'This code can\'t be exchanged: it is unknown, expired or already used, or the redirect_uri or code_verifier doesn\'t match the connection that was approved.',
        );
    }
}
