<?php

namespace App\Services\Deletion;

use Illuminate\Support\Facades\DB;

/**
 * Ids a bank-feed line keeps inside a JSON list, where no foreign key can clear
 * them: the bills or invoices it is offered to settle, and the entries someone
 * said it is not. Called when one of those records is deleted.
 */
final class BankFeedReferences
{
    /**
     * Take the ids out of the column's lists. An emptied list becomes null.
     *
     * @param  list<int>  $ids
     * @param  string|null  $key  the element's id key, or null for a list of bare ids
     */
    public static function forget(int $companyId, string $column, ?string $key, array $ids): void
    {
        $lines = DB::table('bank_statement_lines')
            ->where('company_id', $companyId)
            ->whereNotNull($column)
            ->get(['id', $column]);

        foreach ($lines as $line) {
            $list = json_decode((string) $line->{$column}, true);

            if (! is_array($list)) {
                continue;
            }

            $kept = array_values(array_filter($list, fn ($item): bool => ! in_array((int) ($key === null ? $item : ($item[$key] ?? 0)), $ids, true)));

            if (count($kept) !== count($list)) {
                DB::table('bank_statement_lines')->where('id', $line->id)->update([$column => $kept === [] ? null : json_encode($kept)]);
            }
        }
    }
}
