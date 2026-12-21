<?php

namespace App\Livewire;

use App\Exceptions\Posting\AlreadyPostedException;
use App\Http\Controllers\Api\V1\ApiController;
use App\Livewire\Concerns\HandlesPeriodLockOverride;
use App\Models\Company;
use App\Models\DepositLine;
use App\Models\JournalEntry;
use App\Services\Posting\ReceiptRowLocks;
use App\Support\Database\OrganizationTurn;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Livewire\Component;
use Livewire\Features\SupportComputed\BaseComputed;
use Throwable;

/**
 * How a form saves a document and posts it, or reposts the one it edits: what
 * {@see ApiController::posting()} is to the API. The Action that builds the
 * document and the poster each commit by themselves, so calling them one after
 * the other leaves an edit in place that the poster then refused (a closed
 * period, a filed return, not enough stock), and the document no longer agrees
 * with its journal entry.
 *
 *     try {
 *         DocumentSave::andPost($this, $this->invoice,
 *             save: fn () => $this->persist(),
 *             post: fn () => $wasPosted ? $poster->repost($this->invoice) : $poster->post($this->invoice),
 *         );
 *     } catch (PeriodLockedException $e) {
 *
 * A refusal is thrown to the form as before, which shows it (and offers the
 * override of {@see HandlesPeriodLockOverride}, whose retry then saves it all).
 * The form itself is put back as the person filled it in: a new customer typed
 * on it, whose record went with the rest, is there to be saved again.
 *
 * The transaction is the first thing a save opens, so it has the organization's
 * turn ({@see OrganizationTurn}) before the form validates or looks anything up.
 * What must not happen unless the save is committed, such as storing uploaded
 * files, goes in DB::afterCommit(). Edit locks and TransactionDeleter never
 * belong inside.
 *
 * FormSavesWholeTest fails for a page that saves and posts any other way.
 */
final class DocumentSave
{
    /**
     * Save a document and post it. An edit to a posted document is saved and
     * reposted in one transaction, or not at all. One that isn't posted yet is
     * saved as a draft first, and the draft stays when it can't be posted: the
     * form goes on from it.
     *
     * @param  Model|null  $document  the document the form edits, null for a new one
     * @param  Closure(): mixed  $save
     * @param  Closure(): mixed  $post
     */
    public static function andPost(Component $form, ?Model $document, Closure $save, Closure $post): void
    {
        if (self::postedEntry($document) !== null) {
            self::whole($form, function () use ($save, $post): void {
                $save();
                $post();
            }, $document);

            return;
        }

        self::whole($form, function () use ($document, $save): void {
            self::ensureStillDraft($document);
            $save();
        }, $document);

        try {
            $post();
        } catch (Throwable $e) {
            self::reloadRecords($form->all());

            throw $e;
        }
    }

    /**
     * Run everything a form writes in one transaction. When it fails nothing is
     * saved, and the form's properties are what they were before it.
     *
     * @template T
     *
     * @param  Closure(): T  $save
     * @param  Model|null  $document  the document it edits, whose row (and those ahead of it) is locked first (ReceiptRowLocks)
     * @param  iterable<DepositLine|array<string, mixed>>  $lines  the lines a deposit is to have, whose receipts are locked with them
     * @return T
     */
    public static function whole(Component $form, Closure $save, ?Model $document = null, iterable $lines = []): mixed
    {
        $before = $form->all();
        $committed = false;

        try {
            return app(ReceiptRowLocks::class)->transaction($document, function () use ($save, &$committed): mixed {
                DB::afterCommit(function () use (&$committed): void {
                    $committed = true;
                });

                return $save();
            }, $lines);
        } catch (Throwable $e) {
            // What fails after the commit (storing a file) undoes nothing.
            if (! $committed) {
                self::putBack($form, $before);
            }

            throw $e;
        }
    }

    /**
     * @param  array<string, mixed>  $before
     */
    private static function putBack(Component $form, array $before): void
    {
        foreach ($before as $property => $value) {
            $form->{$property} = $value;
        }

        self::reloadRecords($before);

        // Names and lists worked out along the way may be of what is gone.
        foreach ($form->getAttributes()->whereInstanceOf(BaseComputed::class) as $computed) {
            $computed->handleMagicUnset();
        }
    }

    /**
     * A rollback undoes rows, not the models that were saved to them.
     *
     * @param  array<string, mixed>  $properties
     */
    private static function reloadRecords(array $properties): void
    {
        foreach ($properties as $record) {
            if (! $record instanceof Model || $record instanceof Company || ! $record->exists) {
                continue;
            }

            $row = $record->newQueryWithoutScopes()->whereKey($record->getKey())->first();

            if ($row !== null) {
                $record->setRawAttributes($row->getAttributes(), sync: true);
                $record->unsetRelations();
            }
        }
    }

    /**
     * The form read the document before its save had its turn. Posted since (a
     * double click), it must not be rewritten as if it were still a draft.
     */
    private static function ensureStillDraft(?Model $document): void
    {
        $now = $document?->exists ? $document->newQueryWithoutScopes()->whereKey($document->getKey())->first() : null;
        $entryId = self::postedEntry($now);

        if ($entryId !== null) {
            throw AlreadyPostedException::for($entryId);
        }
    }

    /** The journal entry a document is posted with, or null for a draft or a new one. */
    private static function postedEntry(?Model $document): ?int
    {
        if ($document instanceof JournalEntry) {
            return $document->isPosted() ? (int) $document->getKey() : null;
        }

        $entryId = $document?->getAttribute('journal_entry_id');

        return $entryId === null ? null : (int) $entryId;
    }
}
