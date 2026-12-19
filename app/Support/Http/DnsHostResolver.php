<?php

namespace App\Support\Http;

use App\Contracts\HostResolver;
use Closure;

/**
 * The system's resolver: A and AAAA records, then the hosts file and any
 * other source the operating system consults.
 *
 * Whoever types an address chooses the name server that answers for it, and one
 * can be made never to answer. PHP gives a lookup no timeout, so the bound is
 * put around it: the lookups are made one at a time, and no other is started
 * once BUDGET_SECONDS have gone by. What is left is a single lookup, which ends
 * when the system's own resolver gives up (with glibc's defaults, ten seconds
 * for each name server in /etc/resolv.conf). An operator who wants that shorter
 * sets RES_OPTIONS="timeout:2 attempts:2" in the environment.
 *
 * Stopping early can return some of a name's addresses and not others. That is
 * safe: only the addresses returned here are checked, and only those are ever
 * connected to ({@see OutboundTarget::pinnedOptions()}).
 */
final class DnsHostResolver implements HostResolver
{
    public const float BUDGET_SECONDS = 5.0;

    /**
     * @param  (Closure(string, int): (list<array<string, mixed>>|false))|null  $records  looks up one type of record; dns_get_record() when null
     * @param  (Closure(string): (list<string>|false))|null  $system  asks the operating system; gethostbynamel() when null
     * @param  (Closure(): float)|null  $clock  seconds, from any starting point; the system's when null
     */
    public function __construct(
        private readonly ?Closure $records = null,
        private readonly ?Closure $system = null,
        private readonly ?Closure $clock = null,
    ) {}

    public function resolve(string $host): array
    {
        $clock = $this->clock ?? fn (): float => hrtime(true) / 1e9;
        $deadline = $clock() + self::BUDGET_SECONDS;
        $addresses = [];

        foreach ([DNS_A, DNS_AAAA] as $type) {
            if ($clock() >= $deadline) {
                break;
            }

            // Written as a full name (the dot at the end), so the resolver
            // doesn't go on to try it under each of the server's search domains.
            $records = $this->records !== null
                ? ($this->records)($host.'.', $type)
                : @dns_get_record($host.'.', $type);

            foreach ($records ?: [] as $record) {
                $address = $record['ip'] ?? $record['ipv6'] ?? null;

                if (is_string($address)) {
                    $addresses[] = $address;
                }
            }
        }

        if ($addresses === [] && $clock() < $deadline) {
            $addresses = ($this->system !== null ? ($this->system)($host) : @gethostbynamel($host)) ?: [];
        }

        return array_values(array_unique($addresses));
    }
}
