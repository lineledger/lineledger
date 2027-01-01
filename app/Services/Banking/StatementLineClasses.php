<?php

namespace App\Services\Banking;

use App\Exceptions\Posting\PostingValidationException;
use App\Models\BankStatementLine;
use App\Models\Classification;

/**
 * The class a bank statement line, or one part of a split, is posted under. The
 * id arrives from the browser, so it must be a class of the line's own
 * organization. One chosen before the organization stopped tracking classes is
 * left out: nothing on the page shows it any more.
 */
final class StatementLineClasses
{
    /**
     * @throws PostingValidationException when it is not one of the organization's classes
     */
    public function resolve(BankStatementLine $line, ?int $classId): ?int
    {
        if ($classId === null || ! $line->company?->features_classes) {
            return null;
        }

        if (! Classification::query()->where('company_id', $line->company_id)->whereKey($classId)->exists()) {
            throw new PostingValidationException(__('That class no longer exists — choose another.'));
        }

        return $classId;
    }
}
