<?php

namespace App\Concerns;

use App\Services\Webhooks\WebhookEventRecorder;
use App\Support\Webhooks\WebhookEvents;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\DB;

/**
 * A `row_version` counter that moves whenever the record changes: its own
 * columns on any Eloquent update, and its lines or applications through
 * bumpRowVersion(), which the Save actions call after rewriting them (those
 * rewrites are builder deletes and inserts that fire no events on the parent).
 * The REST API serves it as the record's ETag and checks If-Match against it.
 *
 * The increment is done by the database (`row_version + 1`), so two writers
 * never hand out the same version. Columns in rowVersionIgnores() — cached
 * balances recomputed from the ledger — don't move it on their own.
 *
 * A new record, and every move of the version, is also what webhooks report as
 * `<resource>.created` and `<resource>.updated` (WebhookEventRecorder), so
 * those events fire whoever made the change.
 *
 * A record the API serves also carries an integration's own `metadata`, which
 * comes with this trait ({@see HasMetadata}).
 *
 * @property int $row_version
 */
trait HasRowVersion
{
    use HasMetadata;

    public static function bootHasRowVersion(): void
    {
        // The column defaults to 1; set it so a model just created reports it.
        static::creating(function (self $model): void {
            if ($model->getAttribute('row_version') === null) {
                $model->setAttribute('row_version', 1);
            }
        });

        static::updating(function (self $model): void {
            $changed = array_diff(array_keys($model->getDirty()), ['row_version', ...$model->rowVersionIgnores()]);

            if ($changed !== []) {
                $model->setAttribute('row_version', DB::raw('row_version + 1'));
            }
        });

        static::created(function (self $model): void {
            WebhookEventRecorder::capture($model, WebhookEvents::CREATED);
        });

        static::updated(function (self $model): void {
            if (($model->getAttributes()['row_version'] ?? null) instanceof Expression) {
                $model->refreshRowVersion();

                WebhookEventRecorder::capture($model, WebhookEvents::UPDATED);
            }
        });
    }

    /**
     * Columns whose change alone doesn't move the version.
     *
     * @return list<string>
     */
    public function rowVersionIgnores(): array
    {
        return [];
    }

    /**
     * Move the version (and updated_at) without saving anything else: after a
     * change to the record's lines or other child rows. Fires no model events.
     */
    public function bumpRowVersion(): void
    {
        if (! $this->exists) {
            return;
        }

        $this->newQueryWithoutScopes()->whereKey($this->getKey())->toBase()->update([
            'row_version' => DB::raw('row_version + 1'),
            $this->getUpdatedAtColumn() => $this->fromDateTime($this->freshTimestamp()),
        ]);

        $this->refreshRowVersion(withUpdatedAt: true);

        WebhookEventRecorder::capture($this, WebhookEvents::UPDATED);
    }

    /**
     * Read the stored version (and optionally updated_at) back onto the model.
     */
    public function refreshRowVersion(bool $withUpdatedAt = false): void
    {
        $columns = $withUpdatedAt ? ['row_version', $this->getUpdatedAtColumn()] : ['row_version'];
        $stored = (array) $this->newQueryWithoutScopes()->whereKey($this->getKey())->toBase()->first($columns);

        foreach ($columns as $column) {
            $this->attributes[$column] = $column === 'row_version' ? (int) ($stored[$column] ?? 1) : ($stored[$column] ?? null);
            $this->original[$column] = $this->attributes[$column];

            if (array_key_exists($column, $this->changes)) {
                $this->changes[$column] = $this->attributes[$column];
            }
        }
    }
}
