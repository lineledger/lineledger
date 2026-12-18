<?php

namespace Tests\Support\Connect;

use App\Actions\Connect\ApproveConnectRequest;
use App\Models\Company;
use App\Models\User;
use App\Support\Connect\ConnectRequestValidator;
use App\Support\Connect\PendingConnectRequests;

/**
 * The app's side of the connect link, for tests: a PKCE pair, the query it
 * sends to /connect/authorize, and shortcuts past the screens when a test is
 * about what comes after them.
 */
final class ConnectLink
{
    /** RFC 7636 Appendix B's verifier; its challenge is E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM. */
    public const string VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';

    public const string REDIRECT_URI = 'https://shop.example/lineledger/callback';

    /**
     * The S256 challenge for a verifier, worked out here rather than with the
     * application's own function, so the two check each other.
     */
    public static function challenge(string $verifier = self::VERIFIER): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    /**
     * What an app sends to /connect/authorize: valid unless overridden. A null
     * override leaves the parameter out.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function query(array $overrides = []): array
    {
        return array_filter($overrides + [
            'app_name' => 'Maple Street Shop',
            'scopes' => 'sales:write,items:read',
            'redirect_uri' => self::REDIRECT_URI,
            'state' => 'xyz-123',
            'code_challenge' => self::challenge(),
            'code_challenge_method' => 'S256',
        ], fn (mixed $value): bool => $value !== null);
    }

    public static function authorizeUrl(array $overrides = []): string
    {
        return '/connect/authorize?'.http_build_query(self::query($overrides));
    }

    /**
     * Put a validated request in the current session, as /connect/authorize
     * does, and return its id.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function pending(array $overrides = []): string
    {
        return PendingConnectRequests::put(session()->driver(), ConnectRequestValidator::validate(self::query($overrides)));
    }

    /**
     * Approve a request as $approver in $company, as the consent screen does,
     * and return the one-time code.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function approve(Company $company, User $approver, array $overrides = []): string
    {
        return app(ApproveConnectRequest::class)->handle($company, $approver, ConnectRequestValidator::validate(self::query($overrides)));
    }

    /**
     * The body an app posts to /api/v1/connect/token for $code.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function exchange(string $code, array $overrides = []): array
    {
        return $overrides + [
            'code' => $code,
            'code_verifier' => self::VERIFIER,
            'redirect_uri' => self::REDIRECT_URI,
        ];
    }
}
