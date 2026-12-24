<?php

namespace App\Services\Inventory;

use App\Models\Bill;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\SalesReceipt;

/**
 * The items a posted document had on its lines before an edit. Saving writes
 * all of its lines anew, and only then is the document posted again, so the
 * Action notes them here first. An item that was already there, and has no
 * stock movement on the entry, wasn't tracked when the document was posted:
 * editing the document must not start moving its stock now. Scoped, so that the
 * poster asks the same instance.
 */
class LinesBeforeEdit
{
    /** @var array<string, list<int>> */
    private array $itemIds = [];

    public function note(Bill|Invoice|SalesReceipt $document): void
    {
        if ($document->journal_entry_id !== null) {
            $this->itemIds[$document::class.':'.$document->getKey()] = $this->posted($document);
        }
    }

    /**
     * The items on the lines the entry was posted from. A document posted again
     * without having been saved still has those lines.
     *
     * @return list<int>
     */
    public function itemIds(JournalEntry $entry): array
    {
        $noted = $this->itemIds[$entry->source_type.':'.$entry->source_id] ?? null;

        if ($noted !== null || ! in_array($entry->source_type, [Bill::class, Invoice::class, SalesReceipt::class], true)) {
            return $noted ?? [];
        }

        $document = $entry->source_type::query()->find($entry->source_id);

        return $document === null ? [] : $this->posted($document);
    }

    /**
     * @return list<int>
     */
    private function posted(Bill|Invoice|SalesReceipt $document): array
    {
        $savedAt = $document->lines()->reorder()->max('created_at');
        $postedAt = JournalLine::query()->where('journal_entry_id', $document->journal_entry_id)->max('created_at');

        // Saved, but refused when it was posted again: the entry isn't of these lines.
        if ($savedAt !== null && $postedAt !== null && $savedAt > $postedAt) {
            return [];
        }

        return array_values($document->lines()->reorder()
            ->whereNotNull('item_id')
            ->where('quantity', '>', 0)
            ->pluck('item_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->all());
    }
}
