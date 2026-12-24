<?php

namespace App\Concerns;

/**
 * A small map an integration keeps on a record over the REST API: its own
 * order id, customer id, a sync marker. String keys, string values, stored as
 * JSON in the nullable `metadata` column; null is the empty map.
 *
 * Only the API reads and writes it (App\Support\Api\RecordMetadata). Nothing
 * else may: the Save actions, the web app, prints, emails, the portals and MCP
 * don't know it, which is what keeps it from being copied to a duplicate or a
 * converted document, or wiped when someone edits the record in the web app.
 *
 * Models don't use this trait themselves. {@see HasRowVersion} brings it, so
 * every record the API serves has it.
 *
 * @property array<array-key, string>|null $metadata
 */
trait HasMetadata
{
    public function initializeHasMetadata(): void
    {
        $this->mergeCasts(['metadata' => 'array']);
    }
}
