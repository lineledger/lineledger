<?php

namespace App\Contracts;

use App\Support\Http\OutboundUrlGuard;

/**
 * Looks a host name up for {@see OutboundUrlGuard}. An interface so tests
 * answer from a table and never touch the network.
 */
interface HostResolver
{
    /**
     * Every IPv4 and IPv6 address the name resolves to; none when it doesn't.
     *
     * @return list<string>
     */
    public function resolve(string $host): array;
}
