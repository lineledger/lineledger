<?php

namespace App\Support\Accounting;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The contacts, classes, items and other records a document's lines name all
 * belong to its organization. Checked where the rows are written, so a form
 * that forgot a rule can't save another organization's id: a report that joins
 * the line to the record would show that organization's name.
 */
final class CompanyReferences
{
    /** @var array<string, string> line column => the table it points at */
    private const TABLES = [
        'account_id' => 'accounts',
        'contact_id' => 'contacts',
        'customer_id' => 'contacts',
        'item_id' => 'items',
        'tax_code_id' => 'tax_codes',
        'secondary_tax_code_id' => 'tax_codes',
        'class_id' => 'classifications',
        'location_id' => 'locations',
        'fund_id' => 'funds',
    ];

    /**
     * @param  iterable<array<string, mixed>>  $rows
     *
     * @throws ValidationException keyed to `$errorKey`
     */
    public static function ensure(int $companyId, iterable $rows, string $errorKey = 'lines'): void
    {
        $ids = [];

        foreach ($rows as $row) {
            foreach (self::TABLES as $column => $table) {
                if (! empty($row[$column])) {
                    $ids[$table][(int) $row[$column]] = true;
                }
            }
        }

        foreach ($ids as $table => $set) {
            $found = DB::table($table)->where('company_id', $companyId)->whereIn('id', array_keys($set))->count();

            if ($found !== count($set)) {
                throw ValidationException::withMessages([
                    $errorKey => __('A line uses a record that belongs to another organization.'),
                ]);
            }
        }
    }
}
