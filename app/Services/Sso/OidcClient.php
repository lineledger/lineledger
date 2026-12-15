<?php

namespace App\Services\Sso;

use App\Exceptions\Sso\SsoException;
use App\Support\Sso\OidcMetadata;
use App\Support\Sso\OidcUser;
use App\Support\Sso\SsoAttempt;
use App\Support\Sso\SsoProvider;
use App\Support\Sso\SsoPurpose;
use App\Support\Sso\SsoSettings;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use stdClass;
use Throwable;

/**
 * Talks OpenID Connect to the installation's identity provider: the
 * authorization code flow with PKCE, for any provider that publishes a
 * discovery document (Microsoft Entra ID, Keycloak, Authentik, …).
 *
 * Nothing about the person is believed until the ID token passes every check in
 * {@see verifyIdToken()} (OpenID Connect Core 3.1.3.7). Failures are
 * {@see SsoException}s whose message is safe to show the person signing in.
 */
class OidcClient
{
    /**
     * Only signatures made with a key the provider alone holds. "none" proves
     * nothing, and HS256 would let anything that knows the client secret sign.
     */
    private const ALGORITHMS = ['RS256', 'RS384', 'RS512', 'PS256', 'ES256', 'ES384', 'EdDSA'];

    private const CACHE_SECONDS = 3600;

    /** How far the provider's clock may be from ours. */
    private const CLOCK_SKEW_SECONDS = 60;

    private const TIMEOUT_SECONDS = 5;

    /**
     * Where to send the browser to sign in. A confirmation makes the provider
     * ask for credentials again, and say when it did.
     */
    public function authorizationUrl(SsoProvider $provider, SsoAttempt $attempt): string
    {
        $endpoint = $this->discover($provider->issuer)->authorizationEndpoint;

        $query = [
            'response_type' => 'code',
            'client_id' => $provider->clientId,
            'redirect_uri' => SsoSettings::redirectUri(),
            'scope' => $provider->scopes,
            'state' => $attempt->state,
            'nonce' => $attempt->nonce,
            'code_challenge' => $attempt->challenge(),
            'code_challenge_method' => 'S256',
        ];

        if ($attempt->purpose === SsoPurpose::Confirm) {
            $query += [
                'prompt' => 'login',
                'max_age' => 0,
                'claims' => json_encode(['id_token' => ['auth_time' => ['essential' => true]]]),
            ];
        }

        return $endpoint.(str_contains($endpoint, '?') ? '&' : '?').http_build_query($query, encoding_type: PHP_QUERY_RFC3986);
    }

    /**
     * Trade the code the provider sent back for who the person is.
     */
    public function identify(SsoProvider $provider, SsoAttempt $attempt, string $code): OidcUser
    {
        $metadata = $this->discover($provider->issuer);

        $form = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => SsoSettings::redirectUri(),
            'code_verifier' => $attempt->verifier,
        ];

        $tokens = $this->json('token request', fn (): Response => $metadata->secretInBody
            ? $this->http()->asForm()->post($metadata->tokenEndpoint, $form + [
                'client_id' => $provider->clientId,
                'client_secret' => $provider->clientSecret,
            ])
            : $this->http()->asForm()
                ->withBasicAuth(rawurlencode($provider->clientId), rawurlencode($provider->clientSecret))
                ->post($metadata->tokenEndpoint, $form));

        $idToken = $tokens['id_token'] ?? null;

        if (! is_string($idToken)) {
            throw SsoException::provider('The token response has no id_token. Is "openid" among the scopes?');
        }

        $claims = $this->verifyIdToken($idToken, $metadata, $provider->clientId, $attempt->nonce);

        return $this->person($provider, $metadata, $claims, $tokens['access_token'] ?? null);
    }

    /**
     * The provider's discovery document, cached for an hour.
     *
     * @param  bool  $fresh  ask the provider even if it's cached (the admin's connection test)
     */
    public function discover(string $issuer, bool $fresh = false): OidcMetadata
    {
        $key = 'sso.discovery.'.hash('sha256', $issuer);

        if ($fresh) {
            Cache::forget($key);
        }

        $cached = Cache::get($key);
        $document = is_array($cached) ? $cached : $this->fetchDiscovery($issuer);

        $metadata = new OidcMetadata(
            issuer: $document['issuer'],
            authorizationEndpoint: $document['authorization_endpoint'],
            tokenEndpoint: $document['token_endpoint'],
            jwksUri: $document['jwks_uri'],
            userinfoEndpoint: $document['userinfo_endpoint'],
            // The default is the Authorization header, but providers disagree on
            // how to encode a secret there. Use the body wherever it's offered.
            secretInBody: in_array('client_secret_post', $document['token_endpoint_auth_methods_supported'], true),
        );

        if (! is_array($cached)) {
            Cache::put($key, $document, self::CACHE_SECONDS);
        }

        return $metadata;
    }

    /**
     * How many of the provider's published keys could sign an ID token we accept.
     */
    public function usableKeyCount(OidcMetadata $metadata): int
    {
        return count($this->keys($metadata, fresh: true));
    }

    /**
     * @return array{issuer: string, authorization_endpoint: string, token_endpoint: string, jwks_uri: string, userinfo_endpoint: ?string, token_endpoint_auth_methods_supported: list<mixed>}
     */
    private function fetchDiscovery(string $issuer): array
    {
        $url = rtrim($issuer, '/').'/.well-known/openid-configuration';
        $this->ensureSecure($url, 'issuer');

        $document = $this->json('discovery document', fn (): Response => $this->http()->get($url));

        foreach (['issuer', 'authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $name) {
            if (! is_string($document[$name] ?? null) || $document[$name] === '') {
                throw SsoException::provider("The discovery document has no {$name}.");
            }
        }

        // A document naming another issuer isn't this provider's. It's also how
        // Microsoft's multi-tenant addresses (common, organizations) show up:
        // anybody's directory could sign in through those.
        if (rtrim($document['issuer'], '/') !== rtrim($issuer, '/')) {
            throw SsoException::provider("The discovery document is for {$document['issuer']}, not {$issuer}. Use that provider's own issuer address; for Microsoft Entra ID, the one with your tenant ID in it.");
        }

        $userinfo = $document['userinfo_endpoint'] ?? null;
        $userinfo = is_string($userinfo) && $userinfo !== '' ? $userinfo : null;

        foreach (['authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $name) {
            $this->ensureSecure($document[$name], $name);
        }

        if ($userinfo !== null) {
            $this->ensureSecure($userinfo, 'userinfo_endpoint');
        }

        return [
            'issuer' => $document['issuer'],
            'authorization_endpoint' => $document['authorization_endpoint'],
            'token_endpoint' => $document['token_endpoint'],
            'jwks_uri' => $document['jwks_uri'],
            'userinfo_endpoint' => $userinfo,
            'token_endpoint_auth_methods_supported' => array_values((array) ($document['token_endpoint_auth_methods_supported'] ?? [])),
        ];
    }

    /**
     * Check the ID token's signature and that it was issued by this provider,
     * for this application, in answer to this attempt, and is still valid.
     */
    private function verifyIdToken(string $token, OidcMetadata $metadata, string $clientId, string $nonce): stdClass
    {
        $header = json_decode((string) base64_decode(strtr(Str::before($token, '.'), '-_', '+/')), true);
        $algorithm = is_array($header) ? ($header['alg'] ?? null) : null;

        if (! in_array($algorithm, self::ALGORITHMS, true)) {
            throw SsoException::provider('The ID token is signed with '.(is_string($algorithm) ? Str::limit($algorithm, 20) : 'no algorithm').'. Set the provider to sign with a key pair (RS256); in Authentik, choose a Signing Key.');
        }

        $keyId = is_string($header['kid'] ?? null) ? $header['kid'] : null;
        $jwk = $this->findKey($metadata, $keyId);

        $previousLeeway = JWT::$leeway;
        $previousTimestamp = JWT::$timestamp;

        try {
            JWT::$leeway = self::CLOCK_SKEW_SECONDS;
            JWT::$timestamp = (int) now()->timestamp;

            // A key may leave out its algorithm (Microsoft's do); decode() still
            // refuses a token whose algorithm isn't the key's when it has one.
            $key = JWK::parseKey($jwk, $algorithm);
            $claims = $key !== null ? JWT::decode($token, $key) : null;
        } catch (Throwable $e) {
            throw SsoException::provider('The ID token was refused: '.$e->getMessage(), $e);
        } finally {
            JWT::$leeway = $previousLeeway;
            JWT::$timestamp = $previousTimestamp;
        }

        if ($claims === null) {
            throw SsoException::provider('The provider\'s signing key is of a kind that isn\'t supported.');
        }

        $audience = (array) ($claims->aud ?? []);

        $problem = match (true) {
            ($claims->iss ?? null) !== $metadata->issuer => 'it was issued by someone else',
            ! in_array($clientId, $audience, true) => 'it is for another application',
            isset($claims->azp) && $claims->azp !== $clientId => 'it was issued to another application',
            ! isset($claims->azp) && count($audience) > 1 => 'it is for several applications and names none as the one asking',
            ! isset($claims->exp) => 'it never expires',
            ! is_string($claims->nonce ?? null) || ! hash_equals($nonce, $claims->nonce) => 'it doesn\'t answer this sign-in',
            ! is_string($claims->sub ?? null) || $claims->sub === '' || strlen($claims->sub) > 255 => 'it doesn\'t say who the person is',
            default => null,
        };

        if ($problem !== null) {
            throw SsoException::provider("The ID token was refused: {$problem}.");
        }

        return $claims;
    }

    private function person(SsoProvider $provider, OidcMetadata $metadata, stdClass $claims, mixed $accessToken): OidcUser
    {
        $info = new stdClass;

        // The ID token may leave the profile out and expect us to ask for it.
        if ((! isset($claims->{$provider->emailClaim}) || ! isset($claims->{$provider->nameClaim}))
            && $metadata->userinfoEndpoint !== null
            && is_string($accessToken)) {
            $info = $this->userInfo($metadata->userinfoEndpoint, $accessToken, $claims->sub);
        }

        $emailSource = isset($claims->{$provider->emailClaim}) ? $claims : $info;
        $email = $emailSource->{$provider->emailClaim} ?? null;
        $email = is_string($email) ? Str::lower(trim($email)) : null;

        if ($email !== null && (filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 255)) {
            $email = null;
        }

        // email_verified speaks only for the standard claim, and only beside it.
        $saysVerified = $provider->emailClaim === 'email'
            && in_array($emailSource->email_verified ?? null, [true, 'true'], true);

        $name = $claims->{$provider->nameClaim} ?? $info->{$provider->nameClaim} ?? null;
        $name = is_string($name) && trim($name) !== '' ? mb_substr(trim($name), 0, 255) : null;

        return new OidcUser(
            issuer: $metadata->issuer,
            clientId: $provider->clientId,
            subject: $claims->sub,
            email: $email,
            emailTrusted: $email !== null && ($saysVerified || $provider->trustEmail),
            name: $name,
            authTime: is_numeric($claims->auth_time ?? null) ? (int) $claims->auth_time : null,
        );
    }

    /**
     * The profile the provider keeps apart from the ID token. Optional: someone
     * already connected can sign in without it.
     */
    private function userInfo(string $endpoint, string $accessToken, string $subject): stdClass
    {
        try {
            $info = $this->json('user information', fn (): Response => $this->http()->withToken($accessToken)->get($endpoint));
        } catch (SsoException $e) {
            Log::warning('Single sign-on: the provider\'s user information could not be read', ['detail' => $e->detail]);

            return new stdClass;
        }

        // Another person's profile must never be read as this one's.
        if (($info['sub'] ?? null) !== $subject) {
            throw SsoException::provider('The user information is about someone other than the person the ID token names.');
        }

        return (object) $info;
    }

    /**
     * The published key the token says signed it. Providers replace their keys,
     * so one we don't know is looked for once more at the source.
     *
     * @return array<string, mixed>
     */
    private function findKey(OidcMetadata $metadata, ?string $keyId): array
    {
        foreach ([false, true] as $fresh) {
            // Anyone can send a made-up key ID: don't ask the provider each time.
            if ($fresh && ! Cache::add('sso.jwks-refreshed.'.hash('sha256', $metadata->jwksUri), true, 30)) {
                break;
            }

            $keys = $this->keys($metadata, $fresh);

            if ($keyId === null && count($keys) === 1) {
                return $keys[0];
            }

            foreach ($keys as $key) {
                if ($keyId !== null && ($key['kid'] ?? null) === $keyId) {
                    return $key;
                }
            }
        }

        throw SsoException::provider('The ID token is signed with a key the provider doesn\'t publish.');
    }

    /**
     * The provider's public signing keys.
     *
     * @return list<array<string, mixed>>
     */
    private function keys(OidcMetadata $metadata, bool $fresh = false): array
    {
        $key = 'sso.jwks.'.hash('sha256', $metadata->jwksUri);
        $cached = $fresh ? null : Cache::get($key);

        if (is_array($cached)) {
            return $cached;
        }

        $document = $this->json('signing keys', fn (): Response => $this->http()->get($metadata->jwksUri));

        $keys = array_values(array_filter(
            (array) ($document['keys'] ?? []),
            fn (mixed $jwk): bool => is_array($jwk)
                && in_array($jwk['kty'] ?? null, ['RSA', 'EC', 'OKP'], true)
                && ($jwk['use'] ?? 'sig') === 'sig'
                && (! isset($jwk['alg']) || in_array($jwk['alg'], self::ALGORITHMS, true)),
        ));

        Cache::put($key, $keys, self::CACHE_SECONDS);

        return $keys;
    }

    private function http(): PendingRequest
    {
        // No redirects: the secret and tokens go only where discovery said.
        return Http::timeout(self::TIMEOUT_SECONDS)
            ->connectTimeout(self::TIMEOUT_SECONDS)
            ->withOptions(['allow_redirects' => false])
            ->acceptJson();
    }

    /**
     * @param  callable(): Response  $request
     * @return array<string, mixed>
     */
    private function json(string $what, callable $request): array
    {
        try {
            $response = $request();
        } catch (ConnectionException $e) {
            throw SsoException::provider("The provider couldn't be reached for the {$what}: ".$e->getMessage(), $e);
        }

        $body = $response->json();

        if (! $response->successful() || ! is_array($body)) {
            // An OAuth error code (invalid_client, invalid_grant) says what to fix.
            $error = is_array($body) && is_string($body['error'] ?? null) ? ', '.Str::limit($body['error'], 60) : '';

            throw SsoException::provider("The provider's answer to the {$what} wasn't usable (HTTP {$response->status()}{$error}).");
        }

        return $body;
    }

    /**
     * Signing keys fetched over plain HTTP could be anyone's. Allowed only where
     * LineLedger itself is served that way (a LAN or development install).
     */
    private function ensureSecure(string $url, string $name): void
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        if ($scheme === 'https' || ($scheme === 'http' && str_starts_with(strtolower((string) config('app.url')), 'http://'))) {
            return;
        }

        throw SsoException::provider("The {$name} address must start with https://.");
    }
}
