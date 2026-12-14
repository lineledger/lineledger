<?php

namespace App\Actions\Documents;

use App\Enums\InboxItemStatus;
use App\Models\Attachment;
use App\Models\InboxItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Permanently remove an inbox item that was never promoted, with the files it
 * captured. Dismissing only hides an item; this is how its file leaves the
 * attachment index and stops counting against the organization's quota.
 *
 * A promoted item is refused: its file now belongs to the bill or expense it
 * became (deleting that document hands the file back to the item, see
 * DeletionCleanup::removeAttachments()). So is one the OCR job is still reading.
 */
class DeleteInboxItem
{
    public function handle(InboxItem $item): void
    {
        if ($item->status === InboxItemStatus::Promoted || $item->promoted_document_id !== null) {
            throw ValidationException::withMessages([
                'item' => __('This document was turned into a bill or expense. Delete that transaction to remove its file.'),
            ]);
        }

        // The OCR job still holds this item; deleting under it would fail the job.
        if ($item->status->isProcessing()) {
            throw ValidationException::withMessages([
                'item' => __('This document is still being read. Try again in a moment.'),
            ]);
        }

        $attachments = $this->ownAttachments($item);

        DB::transaction(function () use ($item, $attachments) {
            foreach ($attachments as $attachment) {
                $attachment->delete();
            }

            $item->forceDelete();
        });

        // The files go only once the rows are gone for good: a rollback above
        // must not leave rows pointing at deleted files.
        foreach ($attachments as $attachment) {
            $attachment->deleteFile();
        }
    }

    /**
     * The files still attached to the item itself. One that has moved to a
     * document, or that a bank statement import also points at, is left alone.
     *
     * @return Collection<int, Attachment>
     */
    private function ownAttachments(InboxItem $item): Collection
    {
        return Attachment::query()
            ->where('attachable_type', $item->getMorphClass())
            ->where('attachable_id', $item->getKey())
            ->get()
            ->reject(fn (Attachment $attachment): bool => DB::table('bank_statement_imports')
                ->where('attachment_id', $attachment->id)
                ->exists())
            ->values();
    }
}
