<?php

namespace App\Console\Commands;

use App\Services\Webhooks\WebhookDeliveries;
use Illuminate\Console\Command;

/**
 * Every minute: queue the webhook deliveries that are due, a few for each
 * organization (the rest follow as those finish). A failed delivery
 * is not re-queued with a delay; it is given a time for its next attempt and
 * waits for this command, so retries work the same on every queue driver
 * (the `sync` driver included). It also picks up a delivery whose first job
 * never ran. Across every organization: nothing is bound. Does nothing while the
 * operator has webhooks turned off.
 */
class DispatchDueWebhooksCommand extends Command
{
    protected $signature = 'webhooks:dispatch {--limit=500 : The most deliveries to queue in one run}';

    protected $description = 'Queue the webhook deliveries whose next attempt is due.';

    public function handle(WebhookDeliveries $deliveries): int
    {
        if (! config('webhooks.enabled')) {
            $this->info('Webhooks are turned off (WEBHOOKS_ENABLED=false). Nothing was queued.');

            return self::SUCCESS;
        }

        $dispatched = $deliveries->dispatchDue(max(1, (int) $this->option('limit')));

        $this->info("Queued {$dispatched} webhook delivery(ies).");

        return self::SUCCESS;
    }
}
