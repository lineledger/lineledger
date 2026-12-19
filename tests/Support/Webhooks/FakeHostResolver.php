<?php

namespace Tests\Support\Webhooks;

use App\Contracts\HostResolver;
use Closure;

/**
 * A table of host names for the outbound address guard, so no test resolves a
 * real name. A name that isn't in the table doesn't resolve. Bound for every
 * test by Tests\TestCase; add names with fakeWebhookDns().
 */
final class FakeHostResolver implements HostResolver
{
    /** @var list<string> every name looked up, in order */
    public array $lookups = [];

    /** Runs during each lookup, for a test of what happens while a name server takes its time. */
    public ?Closure $during = null;

    /**
     * @param  array<string, list<string>>  $hosts  name => addresses
     */
    public function __construct(public array $hosts = []) {}

    public function resolve(string $host): array
    {
        $this->lookups[] = $host;

        if ($this->during !== null) {
            ($this->during)($host);
        }

        return $this->hosts[$host] ?? [];
    }
}
