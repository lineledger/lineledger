<?php

namespace App\Console\Commands;

use App\Models\ApiConnectCode;
use Illuminate\Console\Command;

/**
 * Daily sweep of connect codes past their 10 minutes, swapped for a key or
 * not. Across every organization: nothing is bound, so the company scope is
 * inert. Only expired rows go: a swapped code is kept for its 10 minutes,
 * the time in which a second complete exchange still revokes its key.
 */
class PruneConnectCodesCommand extends Command
{
    protected $signature = 'connect:prune';

    protected $description = 'Delete expired connect codes (the one-time codes apps swap for an API key).';

    public function handle(): int
    {
        $deleted = ApiConnectCode::query()->withoutGlobalScopes()
            ->where('expires_at', '<', now())
            ->delete();

        $this->info("Pruned {$deleted} connect code(s).");

        return self::SUCCESS;
    }
}
