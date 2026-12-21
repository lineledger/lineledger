<?php

namespace App\Services\Tax;

use App\Enums\BillStatus;
use App\Enums\ChequeStatus;
use App\Enums\CreditMemoStatus;
use App\Enums\ExpenseStatus;
use App\Enums\InvoiceStatus;
use App\Enums\SalesReceiptStatus;
use App\Enums\VendorCreditStatus;
use App\Models\Bill;
use App\Models\Cheque;
use App\Models\CreditMemo;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\SalesReceipt;
use App\Models\TaxAgency;
use App\Models\TaxCode;
use App\Models\VendorCredit;
use App\Scopes\CompanyScope;
use App\Support\Currency;
use BackedEnum;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The ex-VAT values of a VAT agency's sales and purchases in a period, read
 * from the posted source documents in the home currency — what Boxes 6 and 7
 * of the VAT return report, and what flat rate turnover is built on.
 *
 * Only lines coded to one of the agency's tax codes count — standard, reduced,
 * zero-rated or exempt. A line with no tax code is outside the scope of VAT
 * (wages, transfers, loan repayments…) and is left out. A void lands where the
 * ledger puts it: the document still counts in its own period, and comes off
 * again in the period of its reversing entry.
 *
 * Documents are named by a "Model\Class:id" key ({@see documentKey()}): a set
 * to leave out, and optionally the only set to count. A document voided in
 * the period it was posted in counts twice there — once as itself and once as
 * its reversal — so what is left out can name either occurrence alone
 * ({@see excludedOccurrences()}).
 *
 * Pure read service: nothing here writes.
 */
class VatDocumentValues
{
    /**
     * The documents whose output VAT is tax collected on a sale.
     *
     * @var list<class-string<Model>>
     */
    public const SALES_DOCUMENTS = [Invoice::class, SalesReceipt::class, CreditMemo::class];

    /**
     * The documents whose input VAT is tax paid on a purchase.
     *
     * @var list<class-string<Model>>
     */
    public const PURCHASE_DOCUMENTS = [Bill::class, Expense::class, Cheque::class, VendorCredit::class];

    /**
     * Documents that can be opening balances — carried in from before the
     * books started, so never part of a period's sales or purchases.
     */
    private const HAS_OPENING_BALANCE_FLAG = [Invoice::class, CreditMemo::class, Bill::class, VendorCredit::class, Cheque::class];

    /**
     * Each document's voided status. A voided document with no reversing entry
     * (voided outside the posting pipeline) is left off every return.
     *
     * @var array<class-string<Model>, BackedEnum>
     */
    private const VOID_STATUS = [
        Invoice::class => InvoiceStatus::Void,
        SalesReceipt::class => SalesReceiptStatus::Void,
        CreditMemo::class => CreditMemoStatus::Void,
        Bill::class => BillStatus::Void,
        Expense::class => ExpenseStatus::Void,
        Cheque::class => ChequeStatus::Void,
        VendorCredit::class => VendorCreditStatus::Void,
    ];

    /**
     * The key a document goes by in the sets this class takes, or null for a
     * line no document stands behind (a manual journal entry).
     */
    public static function documentKey(?string $sourceType, int|string|null $sourceId): ?string
    {
        return $sourceType !== null && $sourceType !== '' && $sourceId !== null
            ? $sourceType.':'.$sourceId
            : null;
    }

    /**
     * The documents behind the lines left off a return, each with the
     * occurrence that was left off: the document itself (`original`), its
     * reversing entry (`reversal`), or both. Leaving a void's reversal off the
     * return leaves the document counting in full, and the other way round —
     * so a document's value always follows the VAT line that carries it.
     *
     * @param  iterable<array<string, mixed>>  $excludedLines  lines flagged as left off the return
     * @return array<string, array{original?: true, reversal?: true}>
     */
    public static function excludedOccurrences(iterable $excludedLines): array
    {
        $excluded = [];

        foreach ($excludedLines as $line) {
            $key = self::documentKey($line['source_type'] ?? null, $line['source_id'] ?? null);

            if ($key !== null) {
                $excluded[$key][($line['is_reversal'] ?? false) ? 'reversal' : 'original'] = true;
            }
        }

        return $excluded;
    }

    /**
     * Ex-VAT value of the sales coded to the agency's tax codes: invoices and
     * sales receipts, less credit memos. An invoice's document-level discount
     * is shared across its lines by value, so only the coded lines' share
     * comes off: exactly the amounts the VAT in Box 1 was charged on
     * ({@see Invoice::taxedAmounts()}). An invoice saved before 1.6.0 charged
     * its VAT before the discount; its share still comes off here, as it always
     * has, so Box 1 stays higher than Box 6 until that invoice is corrected.
     *
     * @param  array<string, true|array{original?: true, reversal?: true}>  $excluded  document keys to leave out: whole (true), or only the occurrences named
     * @param  ?array<string, true>  $only  when given, the only document keys to count
     */
    public function netSalesCents(TaxAgency $agency, CarbonInterface|string $start, CarbonInterface|string $end, array $excluded = [], ?array $only = null): int
    {
        if ($only === []) {
            return 0;
        }

        $codeIds = $this->agencyTaxCodeIds($agency);

        if ($codeIds === []) {
            return 0;
        }

        return $this->sumDocuments(Invoice::class, 'invoice_date', $agency, $start, $end, $codeIds, $excluded, $only, 1, 'line_subtotal_cents', discounted: true)
            + $this->sumDocuments(SalesReceipt::class, 'receipt_date', $agency, $start, $end, $codeIds, $excluded, $only, 1, 'line_subtotal_cents')
            + $this->sumDocuments(CreditMemo::class, 'credit_memo_date', $agency, $start, $end, $codeIds, $excluded, $only, -1, 'line_subtotal_cents');
    }

    /**
     * Ex-VAT value of the purchases coded to the agency's tax codes: bills,
     * expenses and cheques, less vendor credits.
     *
     * @param  array<string, true|array{original?: true, reversal?: true}>  $excluded  document keys to leave out: whole (true), or only the occurrences named
     * @param  ?array<string, true>  $only  when given, the only document keys to count
     */
    public function netPurchasesCents(TaxAgency $agency, CarbonInterface|string $start, CarbonInterface|string $end, array $excluded = [], ?array $only = null): int
    {
        if ($only === []) {
            return 0;
        }

        $codeIds = $this->agencyTaxCodeIds($agency);

        if ($codeIds === []) {
            return 0;
        }

        return $this->sumDocuments(Bill::class, 'bill_date', $agency, $start, $end, $codeIds, $excluded, $only, 1, 'line_subtotal_cents')
            + $this->sumDocuments(Expense::class, 'expense_date', $agency, $start, $end, $codeIds, $excluded, $only, 1, 'amount_cents')
            + $this->sumDocuments(Cheque::class, 'cheque_date', $agency, $start, $end, $codeIds, $excluded, $only, 1, 'amount_cents')
            + $this->sumDocuments(VendorCredit::class, 'vendor_credit_date', $agency, $start, $end, $codeIds, $excluded, $only, -1, 'line_subtotal_cents');
    }

    /**
     * What a purchase document cost including VAT, in the home currency — the
     * figure HMRC's £2,000 test for capital goods under the Flat Rate Scheme
     * looks at (VAT Notice 733 §15:
     * https://www.gov.uk/guidance/flat-rate-scheme-for-small-businesses-vat-notice-733--2).
     * Null when the document is not a purchase or cannot be found.
     */
    public function purchaseGrossCents(TaxAgency $agency, ?string $sourceType, int|string|null $sourceId): ?int
    {
        if ($sourceId === null || ! in_array($sourceType, self::PURCHASE_DOCUMENTS, true)) {
            return null;
        }

        $document = $sourceType::query()
            ->withoutGlobalScope(CompanyScope::class)
            ->where('company_id', $agency->company_id)
            ->whereKey($sourceId)
            ->first();

        if ($document === null) {
            return null;
        }

        [$home, $foreign] = in_array($sourceType, [Expense::class, Cheque::class], true)
            ? ['home_amount_cents', 'amount_cents']
            : ['home_total_cents', 'total_cents'];

        return $document->getAttribute($home) !== null
            ? (int) $document->getAttribute($home)
            : $this->toHome($document, (int) $document->getAttribute($foreign));
    }

    /**
     * @return list<int>
     */
    public function agencyTaxCodeIds(TaxAgency $agency): array
    {
        return TaxCode::query()
            ->withoutGlobalScope(CompanyScope::class)
            ->where('company_id', $agency->company_id)
            ->where('agency_id', $agency->id)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * @param  class-string<Model>  $model
     * @param  list<int>  $codeIds
     * @param  array<string, true|array{original?: true, reversal?: true}>  $excluded
     * @param  ?array<string, true>  $only
     */
    protected function sumDocuments(
        string $model,
        string $dateColumn,
        TaxAgency $agency,
        CarbonInterface|string $start,
        CarbonInterface|string $end,
        array $codeIds,
        array $excluded,
        ?array $only,
        int $sign,
        string $netColumn,
        bool $discounted = false,
    ): int {
        $instance = new $model;
        $table = $instance->getTable();
        $from = CarbonImmutable::parse($start)->toDateString();
        $to = CarbonImmutable::parse($end)->toDateString();
        $void = self::VOID_STATUS[$model]->value;

        // The agency fixes the company, so drop only the tenant scope — soft
        // deletes still apply.
        $query = $model::query()
            ->withoutGlobalScope(CompanyScope::class)
            ->where($table.'.company_id', $agency->company_id)
            ->whereNotNull($table.'.journal_entry_id')
            ->where(fn (Builder $q) => $q
                // Dated in the period (and not voided off the books entirely)…
                ->where(fn (Builder $dated) => $dated
                    ->whereDate($table.'.'.$dateColumn, '>=', $from)
                    ->whereDate($table.'.'.$dateColumn, '<=', $to)
                    ->where(fn (Builder $live) => $live
                        ->where($table.'.status', '!=', $void)
                        ->orWhereHas('journalEntry', fn (Builder $entry) => $entry->whereNotNull('reversed_by_entry_id'))))
                // …or voided by a reversing entry dated in the period.
                ->orWhere(fn (Builder $voided) => $voided
                    ->where($table.'.status', $void)
                    ->whereHas('journalEntry.reversedBy', fn (Builder $reversal) => $reversal
                        ->whereDate('entry_date', '>=', $from)
                        ->whereDate('entry_date', '<=', $to))))
            ->whereHas('lines', fn ($lines) => $lines->where(
                fn ($q) => $q->whereIn('tax_code_id', $codeIds)->orWhereIn('secondary_tax_code_id', $codeIds),
            ))
            ->with(['lines', 'journalEntry.reversedBy']);

        if (in_array($model, self::HAS_OPENING_BALANCE_FLAG, true)) {
            $query->where(fn ($q) => $q->whereNull($table.'.is_opening_balance')->orWhere($table.'.is_opening_balance', false));
        }

        $total = 0;

        foreach ($query->get() as $document) {
            $key = $model.':'.$document->getKey();

            $leftOff = $excluded[$key] ?? [];

            if ($leftOff === true || ($only !== null && ! isset($only[$key]))) {
                continue;
            }

            $occurrences = $this->occurrencesInPeriod($document, $dateColumn, $from, $to, $leftOff);

            if ($occurrences === 0) {
                continue;
            }

            $coded = 0;
            $all = 0;
            $taxed = $document instanceof Invoice && $document->document_discount_reduces_tax ? $document->taxedAmounts() : null;

            foreach ($document->getRelation('lines')->values() as $i => $line) {
                $net = $taxed[$i] ?? (int) $line->{$netColumn};
                $all += $net;

                if (in_array((int) $line->tax_code_id, $codeIds, true) || in_array((int) $line->secondary_tax_code_id, $codeIds, true)) {
                    $coded += $net;
                }
            }

            $discount = $discounted && $taxed === null ? (int) $document->getAttribute('document_discount_cents') : 0;

            if ($discount !== 0 && $all > 0) {
                $coded -= intdiv($discount * $coded, $all);
            }

            $total += $occurrences * $sign * $this->toHome($document, $coded);
        }

        return $total;
    }

    /**
     * How a document counts in the period, mirroring its journal entries: +1
     * for the original dated in it, −1 for a reversing (void) entry dated in
     * it — so a document posted and voided in the same period nets to 0. An
     * occurrence left off the return does not count.
     *
     * @param  array{original?: true, reversal?: true}  $leftOff
     */
    protected function occurrencesInPeriod(Model $document, string $dateColumn, string $from, string $to, array $leftOff = []): int
    {
        $inPeriod = fn (?string $date): bool => $date !== null && $date >= $from && $date <= $to;

        $documentDate = $document->getAttribute($dateColumn);
        $reversal = $document->getRelation('journalEntry')?->getRelation('reversedBy');
        $reversalDate = $reversal?->getAttribute('entry_date');

        $original = ! isset($leftOff['original'])
            && $inPeriod($documentDate ? CarbonImmutable::parse($documentDate)->toDateString() : null);
        $reversed = ! isset($leftOff['reversal'])
            && $inPeriod($reversalDate ? CarbonImmutable::parse($reversalDate)->toDateString() : null);

        return ($original ? 1 : 0) - ($reversed ? 1 : 0);
    }

    protected function toHome(Model $document, int $cents): int
    {
        $rate = (string) ($document->fx_rate ?? '');

        return $rate !== '' && $rate !== '1' && bccomp($rate, '1', 8) !== 0
            ? Currency::toHomeCents($cents, $rate)
            : $cents;
    }
}
