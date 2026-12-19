<?php

namespace App\Services\Webhooks;

use App\Concerns\HasRowVersion;
use App\Concerns\RecordsApiTombstones;
use App\Enums\WebhookEndpointStatus;
use App\Models\Contact;
use App\Models\WebhookEndpoint;
use App\Support\Api\ApiTombstones;
use App\Support\Webhooks\WebhookEvents;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Notices that a record the REST API serves was created, changed or deleted,
 * and hands the event to {@see WebhookDeliveries} once the change is safely
 * committed. Called from the models themselves ({@see HasRowVersion} for
 * creates and updates, {@see RecordsApiTombstones} through
 * {@see ApiTombstones} for deletes and restores), so it sees every change
 * whoever made it: the web app, the API, an import, a scheduled job.
 *
 * This runs on every write in the application, so it is built to cost nothing
 * when nobody is listening:
 *
 *  - Whether an organization has an active endpoint is asked once (one indexed
 *    EXISTS query) and remembered for the rest of the request or job. With no
 *    active endpoint, that is all that ever happens.
 *  - An event is only held in memory. It is released by DB::afterCommit(), so
 *    a rolled-back transaction takes its events with it.
 *  - Committed events wait for the end of the unit of work (the request, the
 *    queued job, the console command) and are merged per record on the way:
 *    created beats updated, deleted beats both. Deliveries are then written
 *    and queued in one go, after the response has been sent.
 *  - Nothing here may break the write that triggered it: every failure is
 *    reported and swallowed.
 *
 * The record's own company_id is used throughout, never the bound
 * current_company, which a job or command may not have (or may have moved on
 * from by the time the events are flushed).
 */
final class WebhookEventRecorder
{
    /** Seconds the "is anyone listening" answer is trusted in a long-running process. */
    private const float LISTENING_MEMO_SECONDS = 30.0;

    /** Committed events held before they are flushed early, so a long import can't grow without bound. */
    private const int FLUSH_AT = 500;

    /**
     * Committed events awaiting delivery, keyed "company|resource|id".
     *
     * @var array<string, array{company_id: int, resource: string, id: int, kind: string, row_version: int|null, document_number: string|null}>
     */
    private array $committed = [];

    /** @var array<int, array{0: bool, 1: float}> company id => [has an active endpoint, when asked] */
    private array $listening = [];

    /** When the "is anyone listening" query last failed; nobody is asked again for a while. */
    private ?float $unavailableSince = null;

    private bool $flushing = false;

    /**
     * A model was created, updated or deleted. The entry point for the model
     * traits: anything that isn't an event-emitting API model returns at once.
     *
     * @param  bool  $revive  the record is back after a delete (a restore), so this beats a pending "deleted"
     */
    public static function capture(Model $model, string $kind, bool $revive = false): void
    {
        $mapped = ApiTombstones::MODELS[$model::class] ?? null;

        if ($mapped === null || in_array($mapped[0], WebhookEvents::SILENT, true)) {
            return;
        }

        try {
            app(self::class)->record($model, $kind, $revive);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * A record was deleted without a model in hand (journal entries removed
     * with a builder delete by TransactionDeleter).
     */
    public static function captureDeleted(int $companyId, string $resource, int $id, ?string $documentNumber, ?int $rowVersion): void
    {
        try {
            $recorder = app(self::class);

            if ($recorder->isListening($companyId)) {
                $recorder->hold([self::entry($companyId, $resource, $id, WebhookEvents::DELETED, $rowVersion, $documentNumber)]);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * A record's version was moved with a plain query, which fires no model
     * events (DeletionCleanup taking deleted lines off a reconciliation or a
     * draft tax return): report it as updated. The record is read back only
     * when someone is listening.
     *
     * @param  class-string<Model>  $model
     */
    public static function captureUpdatedById(string $model, int $companyId, int $id): void
    {
        try {
            $recorder = app(self::class);

            if (! isset(ApiTombstones::MODELS[$model]) || ! $recorder->isListening($companyId)) {
                return;
            }

            $record = $model::query()->withoutGlobalScopes()->where('company_id', $companyId)->find($id);

            if ($record !== null) {
                $recorder->record($record, WebhookEvents::UPDATED);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * An organization's endpoints changed: ask again whether anyone is listening.
     */
    public static function forget(int $companyId): void
    {
        try {
            if (app()->resolved(self::class)) {
                unset(app(self::class)->listening[$companyId]);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Hand every committed event to delivery, if this request or job recorded
     * any. Called at the end of each unit of work (AppServiceProvider).
     */
    public static function flushPending(): void
    {
        try {
            if (app()->resolved(self::class)) {
                app(self::class)->flush();
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    public function record(Model $model, string $kind, bool $revive = false): void
    {
        // Read raw: this runs on every write, and neither column has a cast.
        $attributes = $model->getAttributes();
        $companyId = $attributes['company_id'] ?? null;

        if ($companyId === null || ! $this->isListening((int) $companyId)) {
            return;
        }

        $rowVersion = $attributes['row_version'] ?? null;
        $entries = [];

        foreach ($this->kindsByResource($model, $kind) as $resource => $resourceKind) {
            $entries[] = self::entry(
                (int) $companyId,
                $resource,
                (int) $model->getKey(),
                $resourceKind,
                is_numeric($rowVersion) ? (int) $rowVersion : null,
                ApiTombstones::documentNumber($model),
                $revive || $resourceKind === WebhookEvents::CREATED,
            );
        }

        $this->hold($entries);
    }

    /**
     * Whether the organization has an endpoint to send to: one cheap query,
     * remembered. Never when the operator has turned webhooks off. When the query itself fails (the table isn't there yet: new
     * code running before its migration) the answer is no, reported once and
     * remembered like any other, so every later write doesn't fail and report
     * again.
     */
    public function isListening(int $companyId): bool
    {
        if (! config('webhooks.enabled')) {
            return false;
        }

        $known = $this->listening[$companyId] ?? null;
        $now = microtime(true);

        if ($known !== null && $now - $known[1] < self::LISTENING_MEMO_SECONDS) {
            return $known[0];
        }

        if ($this->unavailableSince !== null && $now - $this->unavailableSince < self::LISTENING_MEMO_SECONDS) {
            return false;
        }

        try {
            $listening = WebhookEndpoint::query()->withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('status', WebhookEndpointStatus::Active->value)
                ->exists();
        } catch (Throwable $e) {
            report($e);
            $this->unavailableSince = $now;

            return false;
        }

        $this->unavailableSince = null;
        $this->listening[$companyId] = [$listening, $now];

        return $listening;
    }

    /**
     * Write and queue a delivery for every committed event. Not while a
     * transaction is open (a queued job run in step, inside someone else's
     * transaction, can ask): the deliveries would be written, and on the sync
     * queue sent, inside it. The events stay held until the next call.
     */
    public function flush(): void
    {
        if ($this->flushing || $this->committed === [] || $this->insideTransaction()) {
            return;
        }

        $this->flushing = true;

        try {
            while ($this->committed !== []) {
                $events = array_values($this->committed);
                $this->committed = [];

                app(WebhookDeliveries::class)->queueEvents($events);
            }
        } catch (Throwable $e) {
            report($e);
        } finally {
            $this->flushing = false;
        }
    }

    /**
     * Whether a transaction is open, as DB::afterCommit() sees it (a test's
     * wrapping transaction doesn't count).
     */
    private function insideTransaction(): bool
    {
        return app('db.transactions')->callbackApplicableTransactions()->isNotEmpty();
    }

    /**
     * The events waiting to be flushed, for tests.
     *
     * @return list<array{company_id: int, resource: string, id: int, kind: string, row_version: int|null, document_number: string|null}>
     */
    public function pending(): array
    {
        return array_values($this->committed);
    }

    /**
     * Keep the events until the surrounding transaction commits; at once when
     * there is none. A rollback discards the callback, and the events with it.
     *
     * @param  list<array<string, mixed>>  $entries
     */
    private function hold(array $entries): void
    {
        if ($entries === []) {
            return;
        }

        DB::afterCommit(function () use ($entries): void {
            try {
                foreach ($entries as $entry) {
                    $this->commit($entry);
                }

                if (count($this->committed) >= self::FLUSH_AT) {
                    $this->flush();
                }
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    /**
     * Merge a committed event into what this unit of work already holds for
     * the record: at most one event per record, the strongest kind winning.
     *
     * @param  array<string, mixed>  $entry
     */
    private function commit(array $entry): void
    {
        $revive = (bool) $entry['revive'];
        unset($entry['revive']);

        $key = $entry['company_id'].'|'.$entry['resource'].'|'.$entry['id'];
        $held = $this->committed[$key] ?? null;

        if ($held === null) {
            $this->committed[$key] = $entry;

            return;
        }

        $kind = match (true) {
            // Deleted, then back again in the same unit of work: it still exists.
            $held['kind'] === WebhookEvents::DELETED && $revive => WebhookEvents::UPDATED,
            $held['kind'] === WebhookEvents::DELETED, $entry['kind'] === WebhookEvents::DELETED => WebhookEvents::DELETED,
            $held['kind'] === WebhookEvents::CREATED, $entry['kind'] === WebhookEvents::CREATED => WebhookEvents::CREATED,
            default => WebhookEvents::UPDATED,
        };

        $this->committed[$key] = [
            ...$entry,
            'kind' => $kind,
            'row_version' => max($held['row_version'] ?? 0, $entry['row_version'] ?? 0) ?: null,
            'document_number' => $entry['document_number'] ?? $held['document_number'],
        ];
    }

    /**
     * The event each of the model's resources gets. One resource for every
     * model but a contact, which is served once per role: gaining a role is
     * "created" for that resource and losing one is "deleted", since that is
     * when GET /vendors/{id} starts and stops answering.
     *
     * @return array<string, string> resource => kind
     */
    private function kindsByResource(Model $model, string $kind): array
    {
        if (! $model instanceof Contact) {
            return [(string) ApiTombstones::MODELS[$model::class][0] => $kind];
        }

        $kinds = [];

        foreach (ApiTombstones::CONTACT_ROLES as $flag => $resource) {
            $has = (bool) $model->getAttribute($flag);
            $had = match (true) {
                $kind === WebhookEvents::CREATED => false,
                $kind === WebhookEvents::UPDATED && $model->wasChanged($flag) => (bool) $model->getOriginal($flag),
                default => $has,
            };

            if ($has) {
                $kinds[$resource] = $had ? $kind : WebhookEvents::CREATED;
            } elseif ($had && $kind !== WebhookEvents::DELETED) {
                $kinds[$resource] = WebhookEvents::DELETED;
            }
        }

        return $kinds;
    }

    /**
     * @return array{company_id: int, resource: string, id: int, kind: string, row_version: int|null, document_number: string|null, revive: bool}
     */
    private static function entry(int $companyId, string $resource, int $id, string $kind, ?int $rowVersion, ?string $documentNumber, bool $revive = false): array
    {
        return [
            'company_id' => $companyId,
            'resource' => $resource,
            'id' => $id,
            'kind' => $kind,
            'row_version' => $rowVersion,
            'document_number' => $documentNumber,
            'revive' => $revive,
        ];
    }
}
