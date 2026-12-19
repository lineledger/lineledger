<?php

namespace App\Jobs;

use App\Services\Webhooks\WebhookSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Queue\Queueable;

/**
 * One attempt at one webhook delivery. The delivery row holds everything, so
 * the job carries only its id and which attempt it is for: how many attempts
 * had been made when it was queued. A job that finds the count has moved on
 * does nothing, so however many jobs pile up for a delivery (the dispatcher
 * queues another every few minutes while no worker is running), each attempt
 * is sent once and the retry schedule holds.
 *
 * It never retries itself: a failed attempt is recorded with the time of the
 * next one, and `webhooks:dispatch` queues that when it comes. It is queued
 * only once the transaction that wrote its delivery has committed, so a worker
 * can't pick it up before the row exists, and the sync queue can't send from
 * inside someone's open transaction.
 *
 * It calls an address that may never answer, so it runs on a queue of its own
 * where the install has one (queue.webhooks), which a worker takes last.
 */
class DeliverWebhook implements ShouldQueue, ShouldQueueAfterCommit
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public int $deliveryId, public int $attemptsMade)
    {
        $this->onQueue(config('queue.webhooks'));
    }

    public function handle(WebhookSender $sender): void
    {
        $sender->attempt($this->deliveryId, $this->attemptsMade);
    }
}
