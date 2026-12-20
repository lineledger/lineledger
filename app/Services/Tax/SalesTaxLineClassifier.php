<?php

namespace App\Services\Tax;

use App\Enums\AccountSubtype;
use App\Enums\SalesTaxBucket;
use App\Enums\TaxReturnStatus;
use App\Models\BankStatementImport;
use App\Models\Bill;
use App\Models\Cheque;
use App\Models\CreditMemo;
use App\Models\Deposit;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\OpeningBalanceState;
use App\Models\SalesReceipt;
use App\Models\TaxAgency;
use App\Models\TaxCode;
use App\Models\TaxReturn;
use App\Models\TaxReturnLine;
use App\Models\TaxReturnPayment;
use App\Models\VendorCredit;
use App\Scopes\CompanyScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Str;
use stdClass;

/**
 * Says what each journal line on a tax agency's payable account is: tax
 * collected, an input tax credit, a payment to (or refund from) the agency, a
 * filed return's own adjustment, or an opening balance. The one place that
 * decides, for the Sales Tax report, the returns and the filed-period guard.
 *
 * A line is judged by the document that made it. The hard case is one typed
 * straight onto the account, on a cheque, an expense, a deposit, a bank line or
 * a journal entry: it is either tax or money paid to the agency, and nothing
 * on the line says which. It is read as tax unless it clearly can't be, because
 * tax read as a payment drops off the return without anybody seeing it. It is a
 * payment, or a refund, when the entry
 *
 *  1. does nothing but move money to or from the account; or
 *  2. does that beside payroll and tax accounts, or a rounding difference; or
 *  3. has something else on it, the amount is more than tax on it could be,
 *     and, for money going out, it says it is with the agency: what is beside
 *     it is interest or a penalty, the agency is the payee, or a second agency
 *     is paid with it. GST on imports is also larger than what is beside it
 *     (the broker's fee, the duty), so the amount alone settles nothing there.
 *
 * Only the first applies to a transaction imported from QuickBooks, which
 * carries all its tax as ordinary lines on the account.
 *
 * A reversal is whatever the line it reverses was, and a line a filed return
 * counted stays what that return said it was.
 */
class SalesTaxLineClassifier
{
    /** The memo ChequePoster and ExpensePoster give the leg their tax codes made. */
    protected const TAX_LEG_MEMO = 'Input tax credit';

    /** The sources whose line on the payable account can be a payment. */
    protected const PAYMENT_SOURCES = [null, 'qbd_import', BankStatementImport::class, Cheque::class, Expense::class, Deposit::class];

    protected const MONEY = [AccountSubtype::Bank->value, AccountSubtype::CreditCard->value, AccountSubtype::UndepositedFunds->value];

    /**
     * The most tax could be of what it is charged on, in basis points: well
     * above any sales tax in the countries supported. Not the agency's own
     * rates, which may be unset or have been edited since the entry was posted.
     */
    protected const HIGHEST_TAX = 2500;

    /** A line smaller than this, in cents, is a rounding difference. */
    protected const ROUNDING = 100;

    protected const INTEREST = '/\b(interest|interets?|penalty|penalties|penalites?)\b/';

    /** An account named for these holds more than interest: a wire fee, say. */
    protected const CHARGES = '/\b(bank|charges?|fees?|frais|bancaires?|loans?)\b/';

    protected const IMPORTS = '/\b(customs?|dut(y|ies)|imports?|importations?|brokers?|brokerage|freight|cbsa|asfc|douan\w*|droits|courtage|courtier)\b/';

    /** Accounts that hold payroll or another tax, which no sales tax is charged on. */
    protected const PAYROLL_OR_TAX = '/\b(payroll|paye|withholdings?|source deductions?|cpp|ei|qpp|qpip|qhsf|cnesst|wcb|wsib|income tax(es)?|corporat\w+ tax(es)?|workers.? compensation|national insurance|fica|futa|suta|medicare|paie|retenues|impots?|rpc|rrq|rqap)\b/';

    /**
     * Each line's bucket and its amount signed for that bucket: positive on a
     * normal sale for "collected", on a normal purchase or remittance for
     * "paid"/"payment". A line carrying both a debit and a credit that no
     * document explains is left out.
     *
     * @param  Collection<int, JournalLine>  $lines  lines on $payableAccountId
     * @return array<int, array{0: SalesTaxBucket, 1: int}> keyed by journal line id
     */
    public function classify(Collection $lines, int $payableAccountId): array
    {
        $lines->loadMissing(['journalEntry.source', 'journalEntry.reverses.source']);

        $filed = $this->filedBuckets($lines);
        $payments = $this->payments($lines->reject(fn (JournalLine $line): bool => isset($filed[(int) $line->id]))->map(fn (JournalLine $line) => self::origin($line)), $payableAccountId);
        $buckets = [];

        foreach ($lines as $line) {
            $bucket = isset($filed[(int) $line->id])
                ? [$filed[(int) $line->id], ((int) $line->debit_cents - (int) $line->credit_cents) * ($filed[(int) $line->id] === SalesTaxBucket::Paid ? 1 : -1)]
                : $this->bucketOf($line, $payments);

            if ($bucket !== null) {
                $buckets[(int) $line->id] = $bucket;
            }
        }

        return $buckets;
    }

    /**
     * The bucket of each line a filed return counted, and of each that reverses
     * one. A reversal has no pointer to the line it undoes, so it is matched on
     * the entry it reverses and the amount the return gave that line.
     *
     * @param  Collection<int, JournalLine>  $lines
     * @return array<int, SalesTaxBucket> keyed by journal line id
     */
    private function filedBuckets(Collection $lines): array
    {
        $reversed = $lines->map(fn (JournalLine $line) => $line->journalEntry->reverses_entry_id)->filter()->map(fn ($id): int => (int) $id)->unique();

        $counted = TaxReturnLine::query()
            ->where(fn (Builder $rows) => $rows
                ->whereIntegerInRaw('journal_line_id', $lines->modelKeys())
                ->orWhereIntegerInRaw('journal_entry_id', $reversed->values()->all()))
            ->whereHas('taxReturn', fn ($returns) => $returns
                ->withoutGlobalScope(CompanyScope::class)
                ->where('status', TaxReturnStatus::Filed->value))
            ->orderBy('id')
            ->toBase()
            ->get(['id', 'journal_line_id', 'journal_entry_id', 'bucket', 'amount_cents']);

        if ($counted->isEmpty()) {
            return [];
        }

        $byLine = $counted->whereNotNull('journal_line_id')->keyBy('journal_line_id');
        $byEntry = $counted->groupBy('journal_entry_id');
        $buckets = [];

        foreach ($lines as $line) {
            $row = $byLine->get($line->id);

            if ($row === null && $line->journalEntry->reverses_entry_id !== null) {
                $paid = (int) $line->credit_cents - (int) $line->debit_cents;   // what it undoes, as an input tax credit
                $rows = $byEntry->get((int) $line->journalEntry->reverses_entry_id) ?? collect();
                $index = $rows->search(fn (stdClass $row): bool => (int) $row->amount_cents === ($row->bucket === SalesTaxBucket::Paid->value ? $paid : -$paid));

                // Two lines of one entry can be for the same amount.
                $row = $index === false ? null : $rows->pull($index);
            }

            if ($row !== null) {
                $buckets[(int) $line->id] = SalesTaxBucket::from($row->bucket);
            }
        }

        return $buckets;
    }

    /**
     * The entry a line speaks for: the one it belongs to or, on a reversal, the
     * one reversed.
     */
    public static function origin(JournalLine $line): JournalEntry
    {
        return $line->journalEntry->reverses ?: $line->journalEntry;
    }

    /**
     * @param  array<int, array{debit: ?string, credit: ?string}>  $payments
     * @return array{0: SalesTaxBucket, 1: int}|null
     */
    private function bucketOf(JournalLine $line, array $payments): ?array
    {
        $credit = (int) $line->credit_cents;
        $debit = (int) $line->debit_cents;
        $salesContribution = $credit - $debit;   // positive on a normal sale
        $itcContribution = $debit - $credit;     // positive on a normal purchase or remittance

        $origin = self::origin($line);
        $isReversal = $line->journalEntry->reverses_entry_id !== null;
        $sourceType = $origin->source_type;

        if ($sourceType === TaxReturnPayment::class || $this->isPayment($line, $payments[(int) $origin->id] ?? null, $isReversal)) {
            return [SalesTaxBucket::Payment, $itcContribution];
        }

        if ($sourceType === TaxReturn::class) {
            return [SalesTaxBucket::Adjustment, $salesContribution];
        }

        if ($sourceType === OpeningBalanceState::class) {
            return [SalesTaxBucket::Opening, $salesContribution];
        }

        if (in_array($sourceType, [Invoice::class, SalesReceipt::class, CreditMemo::class], true)) {
            return [SalesTaxBucket::Collected, $salesContribution];
        }

        if (in_array($sourceType, [Bill::class, Cheque::class, Expense::class, VendorCredit::class], true)) {
            return [SalesTaxBucket::Paid, $itcContribution];
        }

        // Manual JE or unknown source: classify by polarity — a credit is tax
        // collected, a debit an input tax credit. The reversal of one lands on
        // the other side, so it takes the bucket of the line it reverses with
        // the amount negative: voiding a manual credit lowers "collected"
        // rather than posing as an input tax credit, and the two cancel out.
        if ($credit > 0 && $debit === 0) {
            return $isReversal
                ? [SalesTaxBucket::Paid, -$credit]
                : [SalesTaxBucket::Collected, $credit];
        }
        if ($debit > 0 && $credit === 0) {
            return $isReversal
                ? [SalesTaxBucket::Collected, -$debit]
                : [SalesTaxBucket::Paid, $debit];
        }

        return null;
    }

    /**
     * @param  array{debit: ?string, credit: ?string}|null  $payment  what {@see payments()} found on the entry
     */
    private function isPayment(JournalLine $line, ?array $payment, bool $isReversal): bool
    {
        // A reversal's line is on the other side from the one it reverses.
        $side = ((int) $line->debit_cents > 0) !== $isReversal ? 'debit' : 'credit';

        return match ($payment[$side] ?? null) {
            'all' => true,
            'typed' => $this->isTyped($line->tax_code_id, $line->memo, self::origin($line)),
            default => false,
        };
    }

    /**
     * Which of these entries pay the agency, or are refunds from it, by id: on
     * each side of the entry, whether all its lines on the payable account are,
     * those typed straight onto it, or none.
     *
     * @param  SupportCollection<int, JournalEntry>  $origins
     * @return array<int, array{debit: ?string, credit: ?string}>
     */
    private function payments(SupportCollection $origins, int $payableAccountId): array
    {
        $origins = $origins
            ->filter(fn (JournalEntry $origin) => in_array($origin->source_type, self::PAYMENT_SOURCES, true))
            ->unique('id')
            ->keyBy(fn (JournalEntry $origin) => (int) $origin->id);

        if ($origins->isEmpty()) {
            return [];
        }

        $legs = JournalLine::query()
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->leftJoin('contacts', 'contacts.id', '=', 'journal_lines.contact_id')
            ->whereIntegerInRaw('journal_lines.journal_entry_id', $origins->keys()->all())
            ->toBase()
            ->get([
                'journal_lines.journal_entry_id', 'journal_lines.account_id', 'journal_lines.debit_cents', 'journal_lines.credit_cents',
                'journal_lines.tax_code_id', 'journal_lines.memo', 'accounts.subtype', 'accounts.name as account_name', 'contacts.display_name as contact_name',
            ])
            ->groupBy('journal_entry_id');

        $payments = [];
        $limit = null;
        $agencies = null;

        foreach ($legs as $entryId => $entryLegs) {
            $origin = $origins->get((int) $entryId);
            [$onAccount, $beside] = $entryLegs->partition(fn (stdClass $leg): bool => (int) $leg->account_id === $payableAccountId);

            if ($this->onlyMovesMoney($beside)) {
                $payments[(int) $entryId] = ['debit' => 'all', 'credit' => 'all'];

                continue;
            }

            if ($origin === null || $this->isImported($origin)) {
                continue;
            }

            $limit ??= $this->highestTax($payableAccountId);
            $agencies ??= $this->agencyNames($payableAccountId);
            $typed = $onAccount->filter(fn (stdClass $leg): bool => $this->isTyped($leg->tax_code_id, $leg->memo, $origin));

            $payments[(int) $entryId] = [
                'debit' => $this->paysTheAgency($typed, $beside, $origin, $limit, $agencies) ? 'typed' : null,
                'credit' => $this->refundsFromTheAgency($typed, $beside, $limit) ? 'typed' : null,
            ];
        }

        return $payments;
    }

    /**
     * Whether everything beside the payable account is money — a bank, credit
     * card or undeposited-funds account — or another agency's payable, when one
     * payment covers two agencies.
     *
     * @param  SupportCollection<int, stdClass>  $beside
     */
    private function onlyMovesMoney(SupportCollection $beside): bool
    {
        $subtypes = $beside->pluck('subtype');

        return $subtypes->intersect(self::MONEY)->isNotEmpty()
            && $subtypes->diff([...self::MONEY, AccountSubtype::TaxPayable->value])->isEmpty();
    }

    /**
     * Whether the lines debited to the payable account are a payment to the
     * agency rather than input tax credits.
     *
     * @param  SupportCollection<int, stdClass>  $typed
     * @param  SupportCollection<int, stdClass>  $beside
     * @param  list<string>  $agencies
     */
    private function paysTheAgency(SupportCollection $typed, SupportCollection $beside, JournalEntry $origin, float $limit, array $agencies): bool
    {
        // Money moved, another tax or payroll can't have this tax on it.
        $taxable = $beside->reject(fn (stdClass $leg): bool => in_array($leg->subtype, [...self::MONEY, AccountSubtype::TaxPayable->value], true)
            || (in_array($leg->subtype, [AccountSubtype::CurrentLiability->value, AccountSubtype::OtherLiability->value], true) && $this->says(self::PAYROLL_OR_TAX, $leg->account_name)));

        if (! $this->isMoreThanTax($typed, $taxable, $beside, 'debit_cents', 'credit_cents', $limit)) {
            return false;
        }

        $extras = $taxable->filter(fn (stdClass $leg): bool => (int) $leg->debit_cents >= self::ROUNDING);

        return $extras->isEmpty() || $this->isWithTheAgency($typed, $beside, $extras, (int) $taxable->sum('debit_cents'), $origin, $limit, $agencies);
    }

    /**
     * Whether the lines credited to the payable account are a refund from the
     * agency rather than tax collected. Anything credited beside them could be
     * the sale, whatever account it is on.
     *
     * @param  SupportCollection<int, stdClass>  $typed
     * @param  SupportCollection<int, stdClass>  $beside
     */
    private function refundsFromTheAgency(SupportCollection $typed, SupportCollection $beside, float $limit): bool
    {
        return $this->isMoreThanTax($typed, $beside, $beside, 'credit_cents', 'debit_cents', $limit);
    }

    /**
     * Whether the typed lines on one side of the entry are more than tax on the
     * taxable ones beside them could be, with money alone on the other side.
     *
     * @param  SupportCollection<int, stdClass>  $typed
     * @param  SupportCollection<int, stdClass>  $taxable
     * @param  SupportCollection<int, stdClass>  $beside
     */
    private function isMoreThanTax(SupportCollection $typed, SupportCollection $taxable, SupportCollection $beside, string $side, string $otherSide, float $limit): bool
    {
        $typed = $typed->filter(fn (stdClass $leg): bool => (int) $leg->{$side} > 0);
        [$money, $else] = $beside
            ->filter(fn (stdClass $leg): bool => (int) $leg->{$otherSide} > 0)
            ->partition(fn (stdClass $leg): bool => in_array($leg->subtype, self::MONEY, true));

        if ($typed->isEmpty() || $money->isEmpty() || $else->contains(fn (stdClass $leg): bool => (int) $leg->{$otherSide} >= self::ROUNDING)) {
            return false;
        }

        // A cent a line for rounding.
        return (int) $typed->sum($side) > (int) ceil((int) $taxable->sum($side) * $limit / 10000) + $typed->count();
    }

    /**
     * Whether an entry that pays more than tax on $extras could be says the
     * money went to the agency. Anything about imports says it didn't, or not
     * only.
     *
     * @param  SupportCollection<int, stdClass>  $typed
     * @param  SupportCollection<int, stdClass>  $beside
     * @param  SupportCollection<int, stdClass>  $extras
     * @param  list<string>  $agencies
     */
    private function isWithTheAgency(SupportCollection $typed, SupportCollection $beside, SupportCollection $extras, int $taxableCents, JournalEntry $origin, float $limit, array $agencies): bool
    {
        $payees = $beside->pluck('contact_name')
            ->push($this->isTaxedDocument($origin) ? $origin->source?->getAttribute('payee_name') : null)
            ->filter()
            ->unique();
        $toAgency = $payees->filter(fn (string $payee): bool => $this->isOneOf($payee, $agencies));

        $words = $extras->pluck('account_name')
            ->merge($extras->pluck('memo'))
            ->merge($typed->pluck('memo'))
            ->merge($payees->diff($toAgency));

        if ($words->contains(fn (?string $text): bool => $this->says(self::IMPORTS, $text))) {
            return false;
        }

        $isInterest = fn (stdClass $leg): bool => $this->says(self::INTEREST, $leg->memo)
            || ($this->says(self::INTEREST, $leg->account_name) && ! $this->says(self::CHARGES, $leg->account_name));

        if ($extras->every($isInterest)) {
            return true;
        }

        $otherAgencies = (int) $beside->where('subtype', AccountSubtype::TaxPayable->value)->sum('debit_cents');

        if ($otherAgencies > (int) ceil($taxableCents * $limit / 10000)) {
            return true;
        }

        // An agency that also runs customs is paid the tax on imports too.
        return $toAgency->isNotEmpty() && ! collect($agencies)->contains(fn (string $name): bool => str_contains($name, 'customs'));
    }

    /**
     * The most the tax on an amount could be, in basis points: more than usual
     * only when the agency has a code for it.
     */
    private function highestTax(int $payableAccountId): float
    {
        return max(self::HIGHEST_TAX, (float) TaxCode::withoutGlobalScopes()
            ->whereHas('agency', fn ($agencies) => $agencies->withoutGlobalScopes()->where('payable_account_id', $payableAccountId))
            ->max('rate_basis_points'));
    }

    /**
     * What a payee that is the agency may be called, as {@see plain()} gives it.
     *
     * @return list<string>
     */
    private function agencyNames(int $payableAccountId): array
    {
        $names = TaxAgency::withoutGlobalScopes()->where('payable_account_id', $payableAccountId)->pluck('name')
            ->map(fn (string $name): string => $this->plain($name))
            ->filter();

        // Payments to the CRA are made out to the Receiver General.
        return $names->contains('canada revenue agency')
            ? [...$names->values()->all(), 'cra', 'agence du revenu du canada', 'receiver general', 'receveur general']
            : $names->values()->all();
    }

    /**
     * Whether the payee is called one of these, alone or with more after it
     * ("Receiver General for Canada").
     *
     * @param  list<string>  $names
     */
    private function isOneOf(string $payee, array $names): bool
    {
        $payee = $this->plain($payee);

        return collect($names)->contains(fn (string $name): bool => preg_match('/^'.preg_quote($name, '/').'(?!\w)/', $payee) === 1);
    }

    private function says(string $pattern, ?string $text): bool
    {
        // "HM Revenue & Customs" in a description says nothing about imports.
        return $text !== null && preg_match($pattern, str_replace(['revenue & customs', 'revenue and customs'], '', $this->plain($text))) === 1;
    }

    private function plain(string $text): string
    {
        return Str::squish(Str::lower(Str::ascii($text)));
    }

    /**
     * Whether a line was typed straight onto the payable account. A journal
     * line tagged with a tax code says itself that it is tax, and the leg a
     * cheque's or expense's own tax codes made is.
     */
    private function isTyped(mixed $taxCodeId, ?string $memo, JournalEntry $origin): bool
    {
        return $taxCodeId === null && ! ($memo === self::TAX_LEG_MEMO && $this->isTaxedDocument($origin));
    }

    private function isTaxedDocument(JournalEntry $origin): bool
    {
        return in_array($origin->source_type, [Cheque::class, Expense::class], true);
    }

    /**
     * Whether the entry came from a QuickBooks history, which keeps its mark
     * when the import makes a cheque or deposit of it.
     */
    private function isImported(JournalEntry $origin): bool
    {
        return $origin->source_type === 'qbd_import' || $origin->source_external_id !== null;
    }
}
