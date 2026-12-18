<?php

namespace App\Console\Commands;

use App\Services\Sso\SsoSessions;
use Illuminate\Console\Command;

/**
 * Daily sweep of single sign-on logins whose browser session has surely
 * expired, and of ones abandoned at the two-factor code. Only what logging out
 * at either end needs is in them, so nothing else is lost.
 */
class PruneSsoSessionsCommand extends Command
{
    protected $signature = 'sso:prune-sessions';

    protected $description = 'Delete single sign-on logins whose session has expired.';

    public function handle(SsoSessions $sessions): int
    {
        $deleted = $sessions->prune();

        $this->info("Pruned {$deleted} single sign-on login(s).");

        return self::SUCCESS;
    }
}
