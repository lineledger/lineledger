<?php

namespace App\Console\Commands;

use App\Models\WebhookDelivery;
use Illuminate\Console\Command;

/**
 * Daily sweep of the webhook delivery log: rows older than
 * webhooks.retention_days (30). A delivery is finished within a day of being
 * made, so nothing still pending is that old. Across every organization:
 * nothing is bound, so the company scope is inert.
 */
class PruneWebhookDeliveriesCommand extends Command
{
    protected $signature = 'webhooks:prune';

    protected $description = 'Delete webhook deliveries older than the retention period.';

    public function handle(): int
    {
        $days = max(1, (int) config('webhooks.retention_days', 30));

        $deleted = WebhookDelivery::query()->withoutGlobalScopes()
            ->where('created_at', '<', now()->subDays($days))
            ->delete();

        $this->info("Pruned {$deleted} webhook delivery(ies) older than {$days} day(s).");

        return self::SUCCESS;
    }
}
