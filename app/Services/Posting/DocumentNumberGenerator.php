<?php

namespace App\Services\Posting;

use App\Models\Cheque;
use App\Models\Company;
use App\Models\DeletedTransaction;
use App\Models\Invoice;
use App\Models\InvoiceSetting;
use App\Models\PayrollCheque;
use App\Support\Database\OrganizationTurn;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Generates sequential document numbers per company (INV-000001, REC-000001, etc.).
 * The model and column to inspect, and the prefix, are all caller-supplied —
 * keeps each document type's logic in one line at the call site.
 *
 * Every number handed back is checked against the table first: the per-company
 * unique index on these columns is unforgiving, and "the newest row by id" is
 * not the same thing as "the highest number" once documents have been imported,
 * back-dated or renumbered.
 */
class DocumentNumberGenerator
{
    /** The most characters a document number column holds. */
    public const int MAX_LENGTH = 40;

    /** The longest run of digits that still counts up as an integer. */
    private const int MAX_DIGITS = 18;

    /** Guard against an unbounded search when a whole numeric run is taken. */
    private const MAX_PROBES = 1000;

    /** How far back nextChequeNumber() looks for a number it can count on from. */
    private const RECENT_CHEQUES = 50;

    /**
     * @param  class-string<Model>  $modelClass
     */
    public function next(Company $company, string $modelClass, string $column, string $prefix): string
    {
        return $this->allocate($company, $modelClass, $column, function (bool $lock) use ($company, $modelClass, $column, $prefix): string {
            // Most-recent number overall — captures any custom format the user adopted.
            $lastOverall = $modelClass::query()
                ->withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->whereNotNull($column)
                ->where($column, '!=', '')
                ->orderByDesc('id')
                ->when($lock, fn (Builder $query) => $query->lockForUpdate())
                ->first();

            if ($lastOverall) {
                $value = (string) $lastOverall->{$column};

                // A user-adopted custom format (not our PREFIX-000001 default): continue it.
                if (! $this->isSystemDefault($value)) {
                    $continued = $this->nextInCustomFormat($company, $modelClass, $column, $value);

                    if ($continued !== null && ($free = $this->firstFree($company, $modelClass, $column, $continued)) !== null) {
                        return $free;
                    }
                }
            }

            // Default: per-prefix sequence (keeps BILL vs REIM, etc. separate).
            $candidate = $prefix.'-'.str_pad((string) $this->nextSequenceFor($company, $modelClass, $column, $prefix), 6, '0', STR_PAD_LEFT);

            $free = $this->firstFree($company, $modelClass, $column, $candidate);

            if ($free === null) {
                throw new RuntimeException(
                    __('Could not generate a free :column for this organization — the numbers around :number are all taken. Enter one manually.', ['column' => $column, 'number' => $candidate]),
                );
            }

            return $free;
        });
    }

    /**
     * Find a number, keeping it for the write in progress. Outside one (a form
     * suggesting a number as it opens) there is nothing to keep it for, so
     * nothing is locked: a lock would be gone as soon as it was had, and until
     * then make opening a form wait for whatever save or import holds it.
     *
     * @param  class-string<Model>  $modelClass
     * @param  Closure(bool): string  $find  told whether to lock what it counts on from
     */
    private function allocate(Company $company, string $modelClass, string $column, Closure $find): string
    {
        if (! OrganizationTurn::inWrite()) {
            return $find(false);
        }

        return DB::transaction(function () use ($company, $modelClass, $column, $find): string {
            $suggested = app(SuggestedNumbers::class)->take($modelClass);

            return $suggested !== null
                && ! $this->isTaken($company, $modelClass, $column, $suggested)
                && ! in_array($suggested, $this->deletedNumbers($company, $modelClass), true)
                    ? $suggested
                    : $find(true);
        });
    }

    /**
     * The next invoice number for the company: a counter followed by the fixed
     * suffix set in Settings → Invoices, or, with no suffix set, the default
     * numbering that continues the last invoice number in its own format.
     */
    public function nextInvoiceNumber(Company $company): string
    {
        $suffix = self::invoiceNumberSuffix($company);

        return $suffix === null
            ? $this->next($company, Invoice::class, 'invoice_no', 'INV')
            : $this->nextWithSuffix($company, Invoice::class, 'invoice_no', $suffix);
    }

    /** The company's invoice-number suffix, or null for the default numbering. */
    public static function invoiceNumberSuffix(Company $company): ?string
    {
        $suffix = InvoiceSetting::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->value('number_suffix');

        return filled($suffix) ? (string) $suffix : null;
    }

    /**
     * A counter followed by a fixed suffix the user changes by hand, such as a
     * year: "876/026", then "877/027" once the suffix becomes "/027".
     *
     * The counter continues across suffixes. It counts on from the highest
     * number of the same shape (digits, then the suffix with any digits in it
     * free to differ), so "876/026" carries on into "/027", while numbers in
     * other formats ("INV-000012", "27/001" against a "-26" suffix) are ignored.
     *
     * @param  class-string<Model>  $modelClass
     */
    public function nextWithSuffix(Company $company, string $modelClass, string $column, string $suffix): string
    {
        return $this->allocate($company, $modelClass, $column, function (bool $lock) use ($company, $modelClass, $column, $suffix): string {
            // Same row lock as next().
            $modelClass::query()
                ->withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->orderByDesc('id')
                ->when($lock, fn (Builder $query) => $query->lockForUpdate())
                ->first();

            $counter = $this->highestCounterWithSuffix($company, $modelClass, $column, $suffix);

            $next = $counter === null ? 1 : $counter['value'] + 1;
            $width = $counter === null ? 3 : $counter['width'];

            $deleted = $this->deletedNumbers($company, $modelClass);

            for ($probe = 0; $probe < self::MAX_PROBES; $probe++, $next++) {
                $candidate = str_pad((string) $next, $width, '0', STR_PAD_LEFT).$suffix;

                if (! in_array($candidate, $deleted, true) && ! $this->isTaken($company, $modelClass, $column, $candidate)) {
                    return $candidate;
                }
            }

            throw new RuntimeException(
                __('Could not generate a free :column for this organization — the numbers before :suffix are all taken. Enter one manually.', ['column' => $column, 'suffix' => $suffix]),
            );
        });
    }

    /**
     * The highest counter among numbers shaped like "<digits><suffix>", where any
     * digit run inside the suffix may differ, with the width it was written at.
     * Deleted numbers count too: auto-numbering never hands one out again.
     *
     * @param  class-string<Model>  $modelClass
     * @return array{value: int, width: int}|null
     */
    protected function highestCounterWithSuffix(Company $company, string $modelClass, string $column, string $suffix): ?array
    {
        $pattern = '/^(\d{1,'.self::MAX_DIGITS.'})'.implode('\d+', array_map(
            fn (string $part): string => preg_quote($part, '/'),
            preg_split('/\d+/', $suffix) ?: [$suffix],
        )).'$/';

        $numbers = $modelClass::query()
            ->withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereNotNull($column)
            ->pluck($column)
            ->merge($this->deletedNumbers($company, $modelClass));

        $highest = null;

        foreach ($numbers as $number) {
            if (! preg_match($pattern, (string) $number, $m)) {
                continue;
            }

            $value = (int) $m[1];

            if ($highest === null || $value > $highest['value']) {
                $highest = ['value' => $value, 'width' => strlen($m[1])];
            }
        }

        return $highest;
    }

    /**
     * Is $number already used by another row of this document type?
     *
     * Callers that let the user type their own number use this to fail with a
     * readable message instead of a raw unique-constraint violation.
     *
     * @param  class-string<Model>  $modelClass
     */
    public function isTaken(Company $company, string $modelClass, string $column, string $number, ?int $exceptId = null): bool
    {
        return $modelClass::query()
            ->withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where($column, $number)
            ->when($exceptId !== null, fn ($q) => $q->whereKeyNot($exceptId))
            ->exists();
    }

    /**
     * Continue a user-adopted format such as "INV 27/10019" or "2027-099".
     *
     * The seed row is the newest by id, but the sequence must continue from the
     * *highest* number that shares the same shape — a company that imported its
     * back catalogue out of order (or created one late document with an old
     * number) would otherwise be handed a number that already exists.
     *
     * @param  class-string<Model>  $modelClass
     */
    protected function nextInCustomFormat(Company $company, string $modelClass, string $column, string $value): ?string
    {
        if (! preg_match('/^(.*?)(\d+)(\D*)$/', $value, $m) || strlen($m[2]) > self::MAX_DIGITS) {
            return null;
        }

        [, $stem, $digits, $suffix] = $m;

        $highest = (int) $digits;

        // LIKE may over-match (wildcards in the stem, case-insensitive collations);
        // the exact stem/suffix comparison below filters those out.
        $existing = $modelClass::query()
            ->withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where($column, 'like', $stem.'%')
            ->pluck($column)
            ->merge($this->deletedNumbers($company, $modelClass));

        foreach ($existing as $candidate) {
            if (preg_match('/^(.*?)(\d+)(\D*)$/', (string) $candidate, $c) && $c[1] === $stem && $c[3] === $suffix && strlen($c[2]) <= self::MAX_DIGITS) {
                $highest = max($highest, (int) $c[2]);
            }
        }

        return self::ifItFits($stem.str_pad((string) ($highest + 1), strlen($digits), '0', STR_PAD_LEFT).$suffix);
    }

    /**
     * Highest PREFIX-nnnnnn sequence number in use, plus one.
     *
     * @param  class-string<Model>  $modelClass
     */
    protected function nextSequenceFor(Company $company, string $modelClass, string $column, string $prefix): int
    {
        $numbers = $modelClass::query()
            ->withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where($column, 'like', $prefix.'-%')
            ->pluck($column)
            ->merge($this->deletedNumbers($company, $modelClass));

        $next = 1;

        foreach ($numbers as $number) {
            if (preg_match('/^'.preg_quote($prefix, '/').'-(\d{1,'.self::MAX_DIGITS.'})(?!\d)/', (string) $number, $m)) {
                $next = max($next, ((int) $m[1]) + 1);
            }
        }

        return $next;
    }

    /**
     * Walk forward from $candidate until a number nothing else owns turns up.
     * Returns null when the format cannot be incremented or the run is exhausted.
     *
     * @param  class-string<Model>  $modelClass
     */
    protected function firstFree(Company $company, string $modelClass, string $column, string $candidate): ?string
    {
        $deleted = $this->deletedNumbers($company, $modelClass);

        for ($probe = 0; $probe < self::MAX_PROBES; $probe++) {
            if (! in_array($candidate, $deleted, true) && ! $this->isTaken($company, $modelClass, $column, $candidate)) {
                return $candidate;
            }

            $next = self::incrementFormat($candidate);

            if ($next === null || $next === $candidate) {
                return null;
            }

            $candidate = $next;
        }

        return null;
    }

    /**
     * Numbers deleted transactions of this type held. Auto-numbering never
     * hands one out again, so the audit trail and the Voided/Deleted report
     * never name two documents with the same number. isTaken() ignores them:
     * a user may still type a deleted number back in by hand.
     *
     * @param  class-string<Model>  $modelClass
     * @return list<string>
     */
    protected function deletedNumbers(Company $company, string $modelClass): array
    {
        return DeletedTransaction::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('document_table', (new $modelClass)->getTable())
            ->whereNotNull('document_number')
            ->pluck('document_number')
            ->map(fn ($number): string => (string) $number)
            ->all();
    }

    /**
     * The number for the next cheque on a bank account: the latest cheque on
     * that account that carries a number, incremented in its own format
     * ("1001" → "1002", "CHQ-009" → "CHQ-010"), or 1001 for a fresh chequebook.
     *
     * Labels with no digits to count on ("e-transfer", "EFT", "DD") are skipped,
     * so 10300 followed by an e-transfer still suggests 10301. The suggestion
     * also steps past any number already on this account, payroll cheques
     * included — they draw on the same chequebook. Cheque numbers may repeat on
     * an account, so this is a suggestion the user can overwrite, not a
     * reserved number.
     */
    public function nextChequeNumber(Company $company, ?int $bankAccountId): string
    {
        if (! $bankAccountId) {
            return '1001';
        }

        // withoutGlobalScopes() also drops SoftDeletes: a deleted cheque's
        // paper is spent all the same.
        $recent = Cheque::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('bank_account_id', $bankAccountId)
            ->orderByDesc('id')
            ->limit(self::RECENT_CHEQUES)
            ->pluck('cheque_no');

        // A cheque deleted since the newest one was written still used its
        // number: count on from it, as from any other cheque.
        $deleted = DeletedTransaction::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereIn('document_table', ['cheques', 'payroll_cheques'])
            ->where('bank_account_id', $bankAccountId)
            ->orderByDesc('id')
            ->first(['document_number', 'created_at']);

        $newestLive = Cheque::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('bank_account_id', $bankAccountId)
            ->orderByDesc('id')
            ->value('created_at');

        if ($deleted !== null && $deleted->document_number !== null
            && ($newestLive === null || $deleted->created_at >= CarbonImmutable::parse($newestLive))) {
            $recent->prepend($deleted->document_number);
        }

        $candidate = '1001';

        foreach ($recent as $number) {
            if (($next = self::incrementFormat((string) $number)) !== null) {
                $candidate = $next;

                break;
            }
        }

        for ($probe = 0; $probe < self::MAX_PROBES && $this->chequeNumberTaken($company, $bankAccountId, $candidate); $probe++) {
            $next = self::incrementFormat($candidate);

            if ($next === null || $next === $candidate) {
                break;
            }

            $candidate = $next;
        }

        return $candidate;
    }

    private function chequeNumberTaken(Company $company, int $bankAccountId, string $number): bool
    {
        foreach ([Cheque::class, PayrollCheque::class] as $modelClass) {
            $taken = $modelClass::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('bank_account_id', $bankAccountId)
                ->where('cheque_no', $number)
                ->exists();

            if ($taken) {
                return true;
            }
        }

        // A deleted cheque's paper may already be written: its number stays
        // spent on that bank account.
        return DeletedTransaction::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereIn('document_table', ['cheques', 'payroll_cheques'])
            ->where('bank_account_id', $bankAccountId)
            ->where('document_number', $number)
            ->exists();
    }

    /**
     * Increment the trailing run of digits, preserving surrounding text and zero-pad width.
     * "27/001" → "27/002", "INV-2027-009" → "INV-2027-010", "1001" → "1002".
     * Returns null when there is no trailing digit run (e.g. "VOID"), or none
     * that can count up and still fit the column.
     */
    public static function incrementFormat(string $value): ?string
    {
        if (! preg_match('/^(.*?)(\d+)(\D*)$/', $value, $m) || strlen($m[2]) > self::MAX_DIGITS) {
            return null;
        }

        $next = (string) (((int) $m[2]) + 1);

        return self::ifItFits($m[1].str_pad($next, strlen($m[2]), '0', STR_PAD_LEFT).$m[3]);
    }

    private static function ifItFits(string $number): ?string
    {
        return mb_strlen($number) <= self::MAX_LENGTH ? $number : null;
    }

    /**
     * Recognise our own machine-generated default (PREFIX-000001) so a fresh custom
     * format isn't confused with it — this keeps the per-prefix sequences separate.
     */
    private function isSystemDefault(string $value): bool
    {
        return (bool) preg_match('/^[A-Z]{1,8}-\d{6}$/', $value);
    }
}
