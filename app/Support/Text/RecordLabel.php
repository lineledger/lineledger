<?php

namespace App\Support\Text;

use App\Enums\DeletableDocumentType;
use App\Models\BankReconciliation;
use App\Models\Cheque;
use App\Models\Company;
use App\Support\Reporting\SourceLinkResolver;
use Illuminate\Database\Eloquent\Model;

/**
 * What a page calls a transaction it points at: its type and the number people
 * know it by, never the database id. One with no number (an expense without a
 * reference, a bank reconciliation) goes by its date.
 */
final class RecordLabel
{
    /**
     * "Bill BILL-000012", or just "Bill" once the record is gone.
     *
     * @param  class-string  $type
     */
    public static function for(string $type, ?Model $record, Company $company): string
    {
        return trim(self::type($type, $company).' '.self::number($record));
    }

    /** @param  class-string  $type */
    public static function type(string $type, Company $company): string
    {
        return $type === Cheque::class
            ? $company->jurisdiction->cheque('singular')
            : (DeletableDocumentType::forClass($type)?->label() ?? SourceLinkResolver::typeLabel($type));
    }

    /**
     * The document's own number, or its date when it has none. Null for a
     * record that is gone or isn't a transaction.
     */
    public static function number(?Model $record): ?string
    {
        if ($record instanceof BankReconciliation) {
            return $record->accountAndStatementDate();
        }

        $type = $record === null ? null : DeletableDocumentType::forModel($record);

        if ($type === null) {
            return null;
        }

        $number = trim((string) $record->getAttribute($type->numberColumn()));

        return $number !== '' ? $number : $record->getAttribute($type->dateColumn())?->toDateString();
    }

    /**
     * Whether number() can name records of this type.
     */
    public static function covers(?string $type): bool
    {
        return $type === BankReconciliation::class || DeletableDocumentType::forClass($type) !== null;
    }
}
