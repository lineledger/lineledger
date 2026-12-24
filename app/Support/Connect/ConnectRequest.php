<?php

namespace App\Support\Connect;

/**
 * What an app asked for at /connect/authorize, after every part of it passed
 * {@see ConnectRequestValidator}. It is kept in the person's session
 * ({@see PendingConnectRequests}) and read from there by the consent screen:
 * the redirect address and the scopes never come back from the browser.
 */
final readonly class ConnectRequest
{
    /**
     * @param  list<string>  $scopes
     */
    public function __construct(
        public string $appName,
        public array $scopes,
        public string $redirectUri,
        public ?string $state,
        public string $codeChallenge,
    ) {}

    /**
     * The host the code, and so the key, goes to, with its port when the
     * address names one: what the person is shown, since the app's name is
     * only what the app says it is.
     */
    public function redirectHost(): string
    {
        return self::hostOf($this->redirectUri);
    }

    public static function hostOf(string $redirectUri): string
    {
        $parts = parse_url($redirectUri);
        $host = strtolower((string) ($parts['host'] ?? ''));

        return isset($parts['port']) ? $host.':'.$parts['port'] : $host;
    }

    /**
     * Whether the address is on the computer the browser runs on: localhost,
     * a name under it (browsers take those to the same place) or a loopback
     * address. A developer testing an app needs that. Nobody else does, and
     * there is usually nothing there to receive the code, so it would be left
     * in the browser's address bar for someone to ask for.
     */
    public function redirectsToThisComputer(): bool
    {
        $host = strtolower((string) parse_url($this->redirectUri, PHP_URL_HOST));

        return in_array($host, ConnectRequestValidator::LOOPBACK_HOSTS, true) || str_ends_with($host, '.localhost');
    }

    /**
     * The redirect address in three pieces, so the consent screen can print
     * all of it with the host standing out: on a shared service the host says
     * little, and what follows it says whose page receives the code.
     *
     * @return array{scheme: string, host: string, rest: string}
     */
    public function redirectParts(): array
    {
        preg_match('/^(https?:\/\/)([^\/?]*)(.*)\z/s', $this->redirectUri, $parts);

        return [
            'scheme' => $parts[1] ?? '',
            'host' => strtolower($parts[2] ?? $this->redirectUri),
            'rest' => $parts[3] ?? '',
        ];
    }

    /**
     * The redirect address with the answer added to its query: `code` when the
     * person approved, `error` when they didn't, and `state` as the app sent it.
     *
     * @param  array<string, string|null>  $parameters
     */
    public function redirectWith(array $parameters): string
    {
        $query = http_build_query(
            array_filter($parameters, fn (?string $value): bool => $value !== null),
            '',
            '&',
            PHP_QUERY_RFC3986,
        );

        return $this->redirectUri.(str_contains($this->redirectUri, '?') ? '&' : '?').$query;
    }

    /**
     * @return array{app_name: string, scopes: list<string>, redirect_uri: string, state: string|null, code_challenge: string}
     */
    public function toArray(): array
    {
        return [
            'app_name' => $this->appName,
            'scopes' => $this->scopes,
            'redirect_uri' => $this->redirectUri,
            'state' => $this->state,
            'code_challenge' => $this->codeChallenge,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) $data['app_name'],
            array_values(array_map(strval(...), (array) $data['scopes'])),
            (string) $data['redirect_uri'],
            isset($data['state']) ? (string) $data['state'] : null,
            (string) $data['code_challenge'],
        );
    }
}
