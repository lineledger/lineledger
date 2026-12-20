<?php

namespace App\Services\Tax;

use App\Enums\AccountSubtype;
use App\Enums\SalesTaxBucket;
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
use App\Models\TaxCode;
use App\Models\TaxReturn;
use App\Models\TaxReturnPayment;
use App\Models\VendorCredit;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use stdClass;

/**
 * Says what each journal line on a tax agency's payable account is: tax
 * collected, an input tax credit, a payment to (or refund from) the agency, a
 * filed return's own adjustment, or an opening balance. The one place that
 * decides, for the Sales Tax report, the returns and the filed-period guard.
 *
 * A line is judged by the document that made it. Its tax codes made it, or
 * somebody coded it straight to the payable account:
 *
 *  - Cheques and expenses have tax codes, so a line coded straight to the
 *    account is money sent to the agency, whatever else is on the document
 *    (interest, a penalty, the courier), and only the leg their tax codes
 *    made is an input tax credit.
 *  - Deposits and journal entries have no tax codes to work out tax with, so
 *    a line typed straight onto the account can be either. It is a payment
 *    when the entry does nothing but move money to or from the account, or
 *    when it is more than the agency's tax on everything beside it could be:
 *    a 300.00 refund with 5.67 of interest. 5.00 beside 100.00 of sales stays
 *    tax collected.
 *  - A transaction imported from QuickBooks carries its tax as an ordinary
 *    line on the account, so only an entry that does nothing but move money
 *    is a payment.
 *
 * A reversal is whatever the line it reverses was.
 */
class SalesTaxLineClassifier
{
    /** The memo ChequePoster and ExpensePoster give the leg their tax codes made. */
    protected const TAX_LEG_MEMO = 'Input tax credit';

    /** The sources whose line on the payable account can be a payment. */
    protected const PAYMENT_SOURCES = [null, 'qbd_import', BankStatementImport::class, Cheque::class, Expense::class, Deposit::class];

    protected const MONEY = [AccountSubtype::Bank->value, AccountSubtype::CreditCard->value, AccountSubtype::UndepositedFunds->value];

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

        $payments = $this->payments($lines->map(fn (JournalLine $line) => self::origin($line)), $payableAccountId);
        $buckets = [];

        foreach ($lines as $line) {
            $bucket = $this->bucketOf($line, $payments);

            if ($bucket !== null) {
                $buckets[(int) $line->id] = $bucket;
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
     * @param  array<int, array{debit: ?string, credit: ?string, coded: bool}>  $payments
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
     * @param  array{debit: ?string, credit: ?string, coded: bool}|null  $payment  what {@see payments()} found on the entry
     */
    private function isPayment(JournalLine $line, ?array $payment, bool $isReversal): bool
    {
        if ($payment === null) {
            return false;
        }

        // The leg a cheque's or expense's own tax codes made is never a payment.
        if ($line->memo === self::TAX_LEG_MEMO && $this->isTaxedDocument(self::origin($line))) {
            return false;
        }

        if ($payment['coded']) {
            return true;
        }

        // A reversal's line is on the other side from the one it reverses.
        $side = ((int) $line->debit_cents > 0) !== $isReversal ? 'debit' : 'credit';

        return match ($payment[$side]) {
            'all' => true,
            // Tagged with a tax code, a journal line says itself that it is tax.
            'untagged' => $line->tax_code_id === null,
            default => false,
        };
    }

    /**
     * Which of these entries pay the agency, or are refunds from it, by id:
     * `coded` for a cheque or expense (every leg but the one its tax codes made
     * was coded straight to the account, so it is a payment), else the lines on
     * each side of the entry that are: all, the untagged or none.
     *
     * @param  SupportCollection<int, JournalEntry>  $origins
     * @return array<int, array{debit: ?string, credit: ?string, coded: bool}>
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

        $payments = $this->codedByHand($origins);
        $rest = $origins->diffKeys($payments);

        if ($rest->isEmpty()) {
            return $payments;
        }

        $legs = JournalLine::query()
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->whereIntegerInRaw('journal_lines.journal_entry_id', $rest->keys()->all())
            ->toBase()
            ->get(['journal_lines.journal_entry_id', 'journal_lines.account_id', 'journal_lines.debit_cents', 'journal_lines.credit_cents', 'journal_lines.tax_code_id', 'accounts.subtype'])
            ->groupBy('journal_entry_id');

        $rate = null;

        foreach ($legs as $entryId => $entryLegs) {
            [$onAccount, $beside] = $entryLegs->partition(fn (stdClass $leg): bool => (int) $leg->account_id === $payableAccountId);

            if ($this->onlyMovesMoney($beside)) {
                $payments[(int) $entryId] = ['debit' => 'all', 'credit' => 'all', 'coded' => false];

                continue;
            }

            if (! $this->isTypedByHand($rest->get((int) $entryId))) {
                continue;
            }

            $rate ??= $this->highestRate($payableAccountId);

            $payments[(int) $entryId] = [
                'debit' => $this->tooMuchToBeTax('debit_cents', 'credit_cents', $onAccount, $beside, $rate) ? 'untagged' : null,
                'credit' => $this->tooMuchToBeTax('credit_cents', 'debit_cents', $onAccount, $beside, $rate) ? 'untagged' : null,
                'coded' => false,
            ];
        }

        return $payments;
    }

    /**
     * The cheques and expenses entered here. Goes by the entry, not by the
     * document's lines: while one is edited its lines are already the new ones.
     *
     * @param  SupportCollection<int, JournalEntry>  $origins
     * @return array<int, array{debit: ?string, credit: ?string, coded: bool}>
     */
    private function codedByHand(SupportCollection $origins): array
    {
        $coded = [];

        foreach ([Cheque::class, Expense::class] as $type) {
            $entries = $origins->filter(fn (JournalEntry $origin) => $origin->source_type === $type && $this->isTaxedDocument($origin));

            if ($entries->isEmpty()) {
                continue;
            }

            $documents = $type::withoutGlobalScopes()
                ->whereIntegerInRaw('id', $entries->pluck('source_id')->filter()->map(fn ($id): int => (int) $id)->unique()->values()->all())
                ->pluck('id')
                ->flip();

            foreach ($entries as $id => $entry) {
                if ($documents->has((int) $entry->source_id)) {
                    $coded[(int) $id] = ['debit' => null, 'credit' => null, 'coded' => true];
                }
            }
        }

        return $coded;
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
     * Whether the lines on one side of the entry are more than tax on the rest
     * of that side could be, with money alone on the other side. A tax return
     * payment entered as one journal entry with its interest looks like this;
     * a purchase or a sale with its tax typed in doesn't.
     *
     * @param  SupportCollection<int, stdClass>  $onAccount
     * @param  SupportCollection<int, stdClass>  $beside
     */
    private function tooMuchToBeTax(string $side, string $otherSide, SupportCollection $onAccount, SupportCollection $beside, ?float $rate): bool
    {
        $typed = $onAccount->filter(fn (stdClass $leg): bool => (int) $leg->{$side} > 0 && $leg->tax_code_id === null);
        $money = $beside->filter(fn (stdClass $leg): bool => (int) $leg->{$otherSide} > 0);

        if ($rate === null || $typed->isEmpty() || $money->isEmpty() || $money->pluck('subtype')->diff(self::MONEY)->isNotEmpty()) {
            return false;
        }

        $taxable = (int) $beside->reject(fn (stdClass $leg): bool => in_array($leg->subtype, self::MONEY, true))->sum($side);

        // A cent a line for rounding.
        return (int) $typed->sum($side) > (int) ceil($taxable * $rate / 10000) + $typed->count();
    }

    /**
     * The most this agency can charge on a line, in basis points: its two
     * highest rates together, since a line can carry two codes. Null when it
     * has no codes to tell by.
     */
    private function highestRate(int $payableAccountId): ?float
    {
        $rates = TaxCode::withoutGlobalScopes()
            ->whereHas('agency', fn ($agencies) => $agencies->withoutGlobalScopes()->where('payable_account_id', $payableAccountId))
            ->orderByDesc('rate_basis_points')
            ->limit(2)
            ->pluck('rate_basis_points');

        return $rates->isEmpty() ? null : (float) $rates->sum();
    }

    /**
     * Whether the entry is a cheque's or expense's, entered here, so its tax
     * codes made the tax on it.
     */
    private function isTaxedDocument(JournalEntry $origin): bool
    {
        return ! $this->isImported($origin) && in_array($origin->source_type, [Cheque::class, Expense::class], true);
    }

    /**
     * Whether a person typed the entry's lines, as a journal entry's or a
     * deposit's, with nowhere to pick the tax.
     */
    private function isTypedByHand(?JournalEntry $origin): bool
    {
        return $origin !== null && ! $this->isImported($origin) && in_array($origin->source_type, [null, Deposit::class], true);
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
