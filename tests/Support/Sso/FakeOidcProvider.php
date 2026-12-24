<?php

namespace Tests\Support\Sso;

use App\Support\Sso\SsoProvider;
use App\Support\Sso\SsoSettings;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use stdClass;

/**
 * An identity provider for tests. It answers over a faked HTTP client with a
 * real discovery document, real key set and really signed ID tokens, and holds
 * LineLedger to its side of the bargain (PKCE, client secret, redirect address).
 */
class FakeOidcProvider
{
    public const ISSUER = 'https://id.example.test/realms/main';

    public const CLIENT_ID = 'lineledger';

    public const SECRET = 'client-secret';

    /** @var array<string, mixed> changes to the discovery document */
    public array $discovery = [];

    /** @var array<string, mixed> claims for the next ID token; null removes one */
    public array $claims = [];

    /** @var array<string, mixed>|null the user information answer, or null to fail */
    public ?array $userInfo = null;

    public string $algorithm = 'RS256';

    public string $keyId = 'key-1';

    /** The key ID the key set publishes, when it isn't the one tokens are signed with. */
    public ?string $publishedKeyId = null;

    public bool $publishAlgorithm = true;

    /** Sign with a key the provider never published. */
    public bool $forged = false;

    public bool $down = false;

    /** @var array<string, string> the last authorization request's query */
    public array $authorization = [];

    /** @var array<string, string> */
    private static array $keys = [];

    /**
     * Switch single sign-on on, set this provider up, and answer for it.
     *
     * @param  array<string, mixed>  $settings  SsoProvider constructor arguments
     */
    public static function install(array $settings = []): self
    {
        config(['sso.enabled' => true]);
        Cache::flush();

        SsoSettings::save(new SsoProvider(...[
            'issuer' => self::ISSUER,
            'clientId' => self::CLIENT_ID,
            'clientSecret' => self::SECRET,
            'label' => 'Example ID',
            ...$settings,
        ]));

        $provider = new self;
        Http::preventStrayRequests();
        Http::fake(fn (Request $request) => $provider->answer($request));

        return $provider;
    }

    /** Follow a redirect to the provider and come back as someone with these claims. */
    public function return(TestResponse $leaving, array $claims = []): TestResponse
    {
        $this->follow((string) $leaving->headers->get('Location'));
        $this->claims = $claims;

        return $this->callback();
    }

    /** Sign in from the log-in page as someone with these claims. */
    public function signIn(array $claims = []): TestResponse
    {
        return $this->return(test()->get(route('sso.redirect')), $claims);
    }

    /** Read what LineLedger asked the provider for. */
    public function follow(string $url): void
    {
        expect($url)->toStartWith(self::ISSUER.'/authorize?');

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->authorization = $query;
    }

    /** @param  array<string, mixed>  $query */
    public function callback(array $query = []): TestResponse
    {
        return test()->get(route('sso.callback', [
            'code' => 'the-code',
            'state' => $this->authorization['state'] ?? '',
            ...$query,
        ]));
    }

    private function answer(Request $request): mixed
    {
        if ($this->down) {
            return Http::failedConnection();
        }

        return match ((string) strtok($request->url(), '?')) {
            self::ISSUER.'/.well-known/openid-configuration' => Http::response([
                'issuer' => self::ISSUER,
                'authorization_endpoint' => self::ISSUER.'/authorize',
                'token_endpoint' => self::ISSUER.'/token',
                'jwks_uri' => self::ISSUER.'/keys',
                'userinfo_endpoint' => self::ISSUER.'/userinfo',
                'end_session_endpoint' => self::ISSUER.'/logout',
                'token_endpoint_auth_methods_supported' => ['client_secret_post', 'client_secret_basic'],
                ...$this->discovery,
            ]),
            self::ISSUER.'/keys' => Http::response(['keys' => [$this->jwk()]]),
            self::ISSUER.'/token' => $this->token($request),
            self::ISSUER.'/userinfo' => $this->userInfo === null ? Http::response([], 500) : Http::response($this->userInfo),
            default => Http::response('unexpected '.$request->url(), 404),
        };
    }

    private function token(Request $request): mixed
    {
        $challenge = rtrim(strtr(base64_encode(hash('sha256', (string) $request['code_verifier'], true)), '+/', '-_'), '=');

        $basic = 'Basic '.base64_encode(self::CLIENT_ID.':'.self::SECRET);
        $authenticated = ($request['client_id'] ?? null) === self::CLIENT_ID && ($request['client_secret'] ?? null) === self::SECRET
            || $request->header('Authorization') === [$basic];

        if (! $authenticated) {
            return Http::response(['error' => 'invalid_client'], 401);
        }

        if ($challenge !== ($this->authorization['code_challenge'] ?? null)
            || $request['redirect_uri'] !== ($this->authorization['redirect_uri'] ?? null)
            || $request['code'] !== 'the-code') {
            return Http::response(['error' => 'invalid_grant'], 400);
        }

        return Http::response(['access_token' => 'access', 'token_type' => 'Bearer', 'id_token' => $this->idToken()]);
    }

    private function idToken(): string
    {
        $claims = array_filter([
            'iss' => self::ISSUER,
            'aud' => self::CLIENT_ID,
            'sub' => 'subject-1',
            'iat' => now()->timestamp,
            'exp' => now()->addMinutes(5)->timestamp,
            'nonce' => $this->authorization['nonce'] ?? null,
            'name' => 'Sam Example',
            'email' => 'sam@example.com',
            'email_verified' => true,
            'sid' => 'session-1',
            ...$this->claims,
        ], fn (mixed $value): bool => $value !== null);

        if ($this->algorithm === 'none') {
            return JWT::urlsafeB64Encode('{"alg":"none","typ":"JWT"}').'.'.JWT::urlsafeB64Encode((string) json_encode($claims)).'.';
        }

        $key = $this->algorithm === 'HS256' ? str_pad(self::SECRET, 64, 'x') : self::privateKey($this->forged ? 'forged' : 'real');

        return JWT::encode($claims, $key, $this->algorithm, $this->keyId);
    }

    /**
     * A logout token, as the provider posts to the back-channel logout address.
     *
     * @param  array<string, mixed>  $claims  changes; null removes one
     */
    public function logoutToken(array $claims = [], ?string $algorithm = null, bool $forged = false, ?string $type = 'logout+jwt'): string
    {
        $claims = array_filter([
            'iss' => self::ISSUER,
            'aud' => self::CLIENT_ID,
            'iat' => now()->timestamp,
            'exp' => now()->addMinutes(2)->timestamp,
            'jti' => (string) Str::uuid(),
            'events' => ['http://schemas.openid.net/event/backchannel-logout' => new stdClass],
            'sub' => 'subject-1',
            'sid' => 'session-1',
            ...$claims,
        ], fn (mixed $value): bool => $value !== null);

        $algorithm ??= $this->algorithm;

        if ($algorithm === 'none') {
            return JWT::urlsafeB64Encode('{"alg":"none","typ":"logout+jwt"}').'.'.JWT::urlsafeB64Encode((string) json_encode($claims)).'.';
        }

        $key = $algorithm === 'HS256' ? str_pad(self::SECRET, 64, 'x') : self::privateKey($forged ? 'forged' : 'real');

        $token = JWT::encode($claims, $key, $algorithm, $this->keyId, $type !== null ? ['typ' => $type] : null);

        if ($type === null) {
            // php-jwt always writes "typ": "JWT"; take it out, and sign again.
            [, $payload] = explode('.', $token);
            $header = JWT::urlsafeB64Encode((string) json_encode(['alg' => $algorithm, 'kid' => $this->keyId]));
            openssl_sign($header.'.'.$payload, $signature, self::privateKey($forged ? 'forged' : 'real'), OPENSSL_ALGO_SHA256);
            $token = $header.'.'.$payload.'.'.JWT::urlsafeB64Encode($signature);
        }

        return $token;
    }

    /**
     * Post a logout token to LineLedger, as the provider's server does.
     *
     * @param  array<string, mixed>  $claims
     */
    public function logOutAtProvider(array $claims = []): TestResponse
    {
        return test()->post(route('sso.backchannel-logout'), ['logout_token' => $this->logoutToken($claims)]);
    }

    /** @return array<string, string> */
    private function jwk(): array
    {
        $rsa = openssl_pkey_get_details(openssl_pkey_get_private(self::privateKey('real')))['rsa'];

        return array_filter([
            'kty' => 'RSA',
            'use' => 'sig',
            'kid' => $this->publishedKeyId ?? $this->keyId,
            'alg' => $this->publishAlgorithm ? 'RS256' : null,
            'n' => JWT::urlsafeB64Encode($rsa['n']),
            'e' => JWT::urlsafeB64Encode($rsa['e']),
        ]);
    }

    private static function privateKey(string $name): string
    {
        if (! isset(self::$keys[$name])) {
            openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]), $pem);
            self::$keys[$name] = $pem;
        }

        return self::$keys[$name];
    }
}
