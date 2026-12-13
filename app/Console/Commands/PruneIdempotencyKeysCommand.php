<?php

namespace App\Console\Commands;

use App\Models\ApiIdempotencyKey;
use Illuminate\Console\Command;

/**
 * Daily sweep of expired Idempotency-Key claims (24 hours after their
 * request). Across every organization: nothing is bound, so the company scope
 * is inert, and the claims are only retry state.
 */
class PruneIdempotencyKeysCommand extends Command
{
    protected $signature = 'idempotency:prune';

    protected $description = 'Delete expired API Idempotency-Key claims and their stored responses.';

    public function handle(): int
    {
        $deleted = ApiIdempotencyKey::query()->withoutGlobalScopes()
            ->where('expires_at', '<', now())
            ->delete();

        $this->info("Pruned {$deleted} idempotency key(s).");

        return self::SUCCESS;
    }
}
