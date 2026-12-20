<?php

namespace App\Support\Database;

use App\Exceptions\Posting\PostingValidationException;
use Illuminate\Database\Eloquent\Model;

/**
 * A record as it is now, inside a transaction that does something to it only
 * once: converts it, invoices it, receives it. The caller read it before the
 * transaction began, and saves take turns ({@see OrganizationTurn}), so whoever
 * was ahead may have done that very thing in the meantime.
 */
final class LockedRecord
{
    /**
     * Lock the record's row and load the record from it. Its relations are read
     * afresh when they are next used, and unsaved changes on it are dropped.
     *
     * @throws PostingValidationException when it has been deleted since
     */
    public static function reload(Model $record): void
    {
        $row = $record->newQueryWithoutScopes()->whereKey($record->getKey())->lockForUpdate()->first();

        if ($row === null || $row->getAttribute('deleted_at') !== null) {
            throw new PostingValidationException(__('This has already been deleted.'));
        }

        $record->setRawAttributes($row->getAttributes(), sync: true);
        $record->unsetRelations();
    }
}
