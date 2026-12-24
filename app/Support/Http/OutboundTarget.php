<?php

namespace App\Support\Http;

/**
 * An address {@see OutboundUrlGuard} has checked: the address to call, in the
 * one form the guard and curl both read the same way, and the IP addresses the
 * connection must be made to.
 */
final readonly class OutboundTarget
{
    /**
     * @param  string  $url  the address as it must be called: scheme and host in lower case, no credentials, no fragment
     * @param  list<string>  $addresses
     */
    public function __construct(
        public string $url,
        public string $scheme,
        public string $host,
        public int $port,
        public array $addresses,
    ) {}

    /**
     * Guzzle options that hold the connection to the checked addresses, twice
     * over:
     *
     *  - CURLOPT_RESOLVE tells curl what the host resolves to, so it never looks
     *    the name up itself and the name can't point somewhere else between the
     *    check and the connect. TLS still verifies the certificate against the
     *    host name. (An IP address needs no entry: there is nothing to look up.)
     *  - CURLOPT_PREREQFUNCTION runs once the connection is made and before a
     *    byte of the request is sent, and aborts unless the address curl really
     *    connected to is one of the checked ones. That holds whatever curl did
     *    to get there, including a host it read differently from the entry
     *    above.
     *
     * And no proxy, whatever HTTPS_PROXY, ALL_PROXY or curl's own defaults name:
     * a proxy is handed the host name and looks it up itself, so neither of the
     * above would hold, and the address it reached would be its own choice. An
     * empty string tells curl to ignore the environment; leaving the option out
     * would not.
     *
     * @return array<string, mixed>
     */
    public function pinnedOptions(): array
    {
        $curl = [];

        if (filter_var($this->host, FILTER_VALIDATE_IP) === false) {
            $addresses = array_map(
                fn (string $address): string => str_contains($address, ':') ? "[{$address}]" : $address,
                $this->addresses,
            );

            $curl[CURLOPT_RESOLVE] = ["{$this->host}:{$this->port}:".implode(',', $addresses)];
        }

        if (defined('CURLOPT_PREREQFUNCTION')) {
            $curl[CURLOPT_PREREQFUNCTION] = fn (mixed $handle, string $connectedTo): int => $this->allowsConnectionTo($connectedTo)
                ? CURL_PREREQFUNC_OK
                : CURL_PREREQFUNC_ABORT;
        }

        return ['curl' => $curl, 'proxy' => ''];
    }

    /**
     * Whether an address curl connected to is one of the checked ones, however
     * either is written.
     */
    public function allowsConnectionTo(string $address): bool
    {
        $connected = @inet_pton($address);

        if ($connected === false) {
            return false;
        }

        foreach ($this->addresses as $allowed) {
            if (@inet_pton($allowed) === $connected) {
                return true;
            }
        }

        return false;
    }
}
