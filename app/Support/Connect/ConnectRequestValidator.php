<?php

namespace App\Support\Connect;

use App\Enums\ApiAbility;
use App\Enums\ApiResource;
use App\Exceptions\Connect\InvalidConnectRequest;
use App\Support\Http\TrustedHosts;

/**
 * Checks everything an app sends to /connect/authorize before anything is
 * shown or stored. There are no registered apps, so the address is all that
 * says where the key will go: it is held to a strict shape that PHP and a
 * browser read the same way, and a link that fails is answered with a page,
 * never with a redirect.
 *
 * Every pattern ends in \z, not $: $ also matches before a final line break.
 *
 * Scopes are required. A key with no scopes has full access, and that is not
 * something a link should be able to ask for.
 */
final class ConnectRequestValidator
{
    public const int MAX_APP_NAME = 80;

    public const int MAX_STATE = 512;

    public const int MAX_REDIRECT_URI = 2000;

    /** Hosts a plain http:// address may name: the developer's own machine. */
    public const array LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '[::1]'];

    /** Parameters the answer adds to the redirect address, so it may not carry its own. */
    private const array ANSWER_PARAMETERS = ['code', 'state', 'error'];

    /** The longest host name DNS allows. */
    private const int MAX_HOST = 253;

    /** One DNS label: letters, digits and hyphens inside, 63 characters at most. */
    private const string LABEL = '[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?';

    /**
     * @param  array<array-key, mixed>  $query  the request's query parameters
     *
     * @throws InvalidConnectRequest naming every part that is wrong
     */
    public static function validate(array $query): ConnectRequest
    {
        $problems = [];

        $appName = self::appName($query['app_name'] ?? null);
        if ($appName === null) {
            $problems[] = __('app_name is required: the name of the app asking to connect, up to :max characters of plain text.', ['max' => self::MAX_APP_NAME]);
        }

        $scopes = self::scopes($query['scopes'] ?? null);
        $unknown = array_values(array_diff($scopes, self::allowedScopes()));

        if ($scopes === []) {
            $problems[] = __('scopes is required: a comma-separated list such as sales:write,items:read. A key with full access can\'t be requested through a connect link.');
        } elseif ($unknown !== []) {
            $problems[] = __('scopes names something this API doesn\'t have: :scopes.', [
                'scopes' => implode(', ', array_map(fn (string $scope): string => mb_strimwidth($scope, 0, 40, '…'), array_slice($unknown, 0, 5))),
            ]);
        }

        $redirectUri = self::redirectUri($query['redirect_uri'] ?? null);
        if ($redirectUri === null) {
            $problems[] = __('redirect_uri must be a complete https:// address on a host name other than this installation\'s own, with no fragment (#…), no user name or password, no . or .. segment in its path (encoded or not), and no code, state or error parameter of its own. Plain http:// is accepted only for localhost, 127.0.0.1 and [::1].');
        }

        $state = $query['state'] ?? null;
        if ($state === '') {
            $state = null;
        }
        if ($state !== null && (! is_string($state) || preg_match('/^[\x20-\x7E]{1,'.self::MAX_STATE.'}\z/', $state) !== 1)) {
            $problems[] = __('state can be at most :max printable ASCII characters.', ['max' => self::MAX_STATE]);
        }

        $challenge = $query['code_challenge'] ?? null;
        if (! is_string($challenge) || preg_match('/^[A-Za-z0-9_-]{43}\z/', $challenge) !== 1) {
            $problems[] = __('code_challenge must be the base64url-encoded SHA-256 hash of your code_verifier: 43 characters, without padding.');
        }

        // Never assumed: left out, OAuth's default is the unhashed "plain".
        if (($query['code_challenge_method'] ?? null) !== 'S256') {
            $problems[] = __('code_challenge_method must be S256.');
        }

        if ($problems !== []) {
            throw new InvalidConnectRequest($problems);
        }

        return new ConnectRequest((string) $appName, $scopes, (string) $redirectUri, $state, (string) $challenge);
    }

    /**
     * Every scope a connect link may ask for: the domain and resource scopes
     * a key can carry.
     *
     * @return list<string>
     */
    public static function allowedScopes(): array
    {
        return [...ApiAbility::values(), ...ApiResource::scopeValues()];
    }

    /**
     * Short, visible text: no control or formatting characters (which could
     * reorder or hide what the consent screen prints) and no line breaks.
     */
    private static function appName(mixed $value): ?string
    {
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8')) {
            return null;
        }

        $name = trim($value);

        if ($name === '' || mb_strlen($name) > self::MAX_APP_NAME || preg_match('/^[^\p{C}\p{Zl}\p{Zp}]+\z/u', $name) !== 1) {
            return null;
        }

        return $name;
    }

    /**
     * The scopes named, in the order given, each once.
     *
     * @return list<string>
     */
    private static function scopes(mixed $value): array
    {
        if (! is_string($value)) {
            return [];
        }

        return array_values(array_unique(array_filter(
            array_map(trim(...), explode(',', $value)),
            fn (string $scope): bool => $scope !== '',
        )));
    }

    /**
     * The address exactly as sent, or null when it isn't one to send a code
     * to. Only RFC 3986 characters, so nothing a browser would rewrite (a
     * backslash, a space, a raw non-ASCII letter); an authority that is just
     * a host name and an optional port; a path with no dot segments; https,
     * or http for this machine only; and never this installation itself.
     */
    private static function redirectUri(mixed $value): ?string
    {
        if (! is_string($value) || $value === '' || strlen($value) > self::MAX_REDIRECT_URI) {
            return null;
        }

        // No "#": a fragment never reaches the app's server. No "@" before the
        // path either (the authority is checked below), so the host shown is
        // the host reached.
        if (preg_match('/^(https?):\/\/([^\/?]*)([\/?][A-Za-z0-9\-._~:\/?\[\]@!$&\'()*+,;=%]*)?\z/', $value, $parts) !== 1) {
            return null;
        }

        [, $scheme, $authority] = $parts;

        if (preg_match('/^(\[::1\]|[A-Za-z0-9.-]+)(?::([0-9]{1,5}))?\z/', $authority, $hostParts) !== 1) {
            return null;
        }

        $host = strtolower($hostParts[1]);
        $port = $hostParts[2] ?? null;

        if (! self::isHostName($host) || ($port !== null && ((int) $port < 1 || (int) $port > 65535))) {
            return null;
        }

        if ($scheme === 'http' && ! in_array($host, self::LOOPBACK_HOSTS, true)) {
            return null;
        }

        if (self::isOwnAddress($scheme, $host, $port)) {
            return null;
        }

        if (self::hasDotSegment(explode('?', $parts[3] ?? '', 2)[0])) {
            return null;
        }

        // PHP's own reading must agree with the one above.
        $parsed = parse_url($value);

        if (! is_array($parsed)
            || strtolower((string) ($parsed['host'] ?? '')) !== $host
            || isset($parsed['user']) || isset($parsed['pass']) || isset($parsed['fragment'])) {
            return null;
        }

        return self::carriesAnswerParameter((string) ($parsed['query'] ?? '')) ? null : $value;
    }

    /**
     * A DNS name, or one of the loopback literals. The last label must start
     * with a letter, as every real top-level name does: a browser reads a host
     * that ends in a number (2130706433, 0x7f000001, 127.1) as an IPv4
     * address, so the name shown would not be the place reached. A label is
     * 63 characters at most and the whole name 253, which also keeps it within
     * the column the key's host is stored in.
     */
    private static function isHostName(string $host): bool
    {
        if (in_array($host, self::LOOPBACK_HOSTS, true)) {
            return true;
        }

        return strlen($host) <= self::MAX_HOST
            && preg_match('/^'.self::LABEL.'(?:\.'.self::LABEL.')*\z/', $host) === 1
            && preg_match('/(?:^|\.)[A-Za-z][A-Za-z0-9-]*\z/', $host) === 1;
    }

    /**
     * Whether a segment of the path is `.` or `..`. A browser works those out
     * before it goes anywhere, spelled %2e as well as with a dot, so the
     * consent screen would print one path and the code would arrive at
     * another; and on a shared host the path is what says whose it is.
     *
     * Decoded until nothing changes, and split on an encoded slash or
     * backslash too, because the server at the other end may work out what the
     * browser left alone. Some servers also drop what follows a `;` in a
     * segment, which makes `..;x` another `..`.
     */
    private static function hasDotSegment(string $path): bool
    {
        do {
            $encoded = $path;
            $path = rawurldecode($encoded);
        } while ($path !== $encoded);

        return preg_match('/(?:^|[\/\\\\])\.{1,2}(?:[\/\\\\;]|\z)/', $path) === 1;
    }

    /**
     * Whether the address is on this installation itself. The consent screen
     * would show the person a name they trust for reasons that have nothing to
     * do with the app, and the code would arrive at a LineLedger page.
     *
     * A real host name is refused on every port: APP_URL's, any in
     * TRUSTED_HOSTS, and the one this request came in on. A loopback name is
     * refused only on the installation's own port, because a developer runs
     * the app being built on the same machine as a local LineLedger, which is
     * what plain http is allowed for.
     */
    private static function isOwnAddress(string $scheme, string $host, ?string $port): bool
    {
        $request = request();

        if (! in_array($host, self::LOOPBACK_HOSTS, true)) {
            return in_array($host, [...TrustedHosts::hosts(), strtolower($request->getHost())], true);
        }

        $own = [[strtolower($request->getHost()), (int) $request->getPort()]];
        $app = parse_url((string) config('app.url'));

        if (is_array($app) && isset($app['host'])) {
            $own[] = [strtolower($app['host']), (int) ($app['port'] ?? (($app['scheme'] ?? 'http') === 'https' ? 443 : 80))];
        }

        return in_array([$host, (int) ($port ?? ($scheme === 'https' ? 443 : 80))], $own, true);
    }

    /**
     * Whether the address's own query already names `code`, `state` or
     * `error`, however the app's server might read it: split on "&" and on
     * ";" (which some frameworks also treat as a separator), decoded, without
     * regard to case, and with PHP's `code[]` counted as `code`.
     */
    private static function carriesAnswerParameter(string $query): bool
    {
        parse_str($query, $asPhpReadsIt);
        $names = array_map(strval(...), array_keys($asPhpReadsIt));

        foreach (preg_split('/[&;]/', $query) ?: [] as $pair) {
            $names[] = urldecode(explode('=', $pair, 2)[0]);
        }

        foreach ($names as $name) {
            if (in_array(strtolower(trim(explode('[', $name, 2)[0])), self::ANSWER_PARAMETERS, true)) {
                return true;
            }
        }

        return false;
    }
}
