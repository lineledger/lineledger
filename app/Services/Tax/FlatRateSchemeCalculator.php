<?php

namespace App\Services\Tax;

use App\Enums\FlatRateTreatment;
use App\Enums\SalesTaxBucket;
use App\Enums\TaxReturnStatus;
use App\Models\JournalEntry;
use App\Models\TaxAgency;
use App\Models\TaxReturnLine;
use App\Scopes\CompanyScope;
use App\Support\Tax\FlatRateScheme;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Works out a VAT return under HMRC's Flat Rate Scheme: the business still
 * charges VAT on its invoices, but owes HMRC a flat percentage of its
 * VAT-inclusive turnover and reclaims no input VAT.
 *
 * The rules, from VAT Notice 733
 * (https://www.gov.uk/guidance/flat-rate-scheme-for-small-businesses-vat-notice-733--2)
 * and VAT Notice 700/12 §4.1
 * (https://www.gov.uk/guidance/how-to-fill-in-and-submit-your-vat-return-vat-notice-70012):
 *
 *  - Flat rate turnover is the VAT-inclusive value of standard, reduced,
 *    zero-rated and exempt sales (§§6.2–6.3). Income outside the scope of VAT —
 *    a line with no tax code — is left out. Turnover is counted on the invoice
 *    date (the basic turnover method).
 *  - The flat rate VAT is that turnover × the flat rate. A change of rate
 *    inside a period means one calculation each side of the date (§4.12); the
 *    same split covers joining or leaving part-way through (§12).
 *  - Input VAT is not reclaimed, except on a single purchase of capital goods
 *    of £2,000 or more including VAT (§15). The sale of such goods is outside
 *    the scheme: its VAT is due in full.
 *
 * Each day of the period is on the scheme at one rate or off it. On a day on
 * the scheme, every line on the VAT payable account gets a
 * {@see FlatRateTreatment}:
 *
 *   output VAT from an invoice, sales receipt or credit memo
 *       in the scheme, unless ticked outside (then due in full)
 *   any other output VAT (a manual journal entry)
 *       always outside, due in full
 *   input VAT, whatever it came from
 *       in the scheme (not reclaimed), unless ticked outside (then reclaimed)
 *
 * Both defaults are the cautious ones — nothing is under-declared or
 * over-claimed unless the reviewer ticks it. A tick covers the whole document:
 * a document is never split between in and out of the scheme. That holds
 * across periods too: the void of a transaction an earlier, filed return
 * accounted for outside the scheme is outside it as well, so the VAT that was
 * reclaimed is repaid, and the VAT that was paid in full comes back in full.
 *
 * A line is treated by its own date. So a void dated across a change of rate,
 * or across the day the business joined or left, comes off at the rules of
 * the void's date, not of the transaction's — the difference is for the
 * reviewer to correct with an adjustment.
 *
 * Per segment, in integer pence:
 *
 *   C_in  output VAT on the sales in the scheme
 *   P_in  input VAT on the purchases in the scheme
 *   T     ex-VAT value of the sales documents in the scheme + C_in
 *   F     T × rate, rounded half-up to the penny
 *
 * and the scheme changes the net owing by (F − C_in) + P_in.
 *
 * Pure read service: nothing here writes.
 */
class FlatRateSchemeCalculator
{
    public function __construct(protected VatDocumentValues $documents) {}

    /**
     * Turnover × the flat rate, rounded half-up to the penny in integer maths.
     * A negative turnover (a period of credit notes) rounds the same distance
     * from zero, so a sale and the credit note that cancels it always net out.
     */
    public static function flatRateVat(int $turnoverCents, int $basisPoints): int
    {
        $vat = intdiv(abs($turnoverCents) * $basisPoints + 5000, 10000);

        return $turnoverCents < 0 ? -$vat : $vat;
    }

    /**
     * Stamp each line with its `scheme` treatment (a {@see FlatRateTreatment}
     * value), or null for a line that is not on the return or is dated on a
     * day off the scheme.
     *
     * @param  Collection<int, covariant array<string, mixed>>  $lines  classified lines, each flagged `excluded`
     * @param  int[]  $outsideSchemeLineIds  journal lines ticked "outside the scheme"
     * @return Collection<int, covariant array<string, mixed>>
     */
    public function classify(TaxAgency $agency, FlatRateScheme $scheme, Collection $lines, array $outsideSchemeLineIds): Collection
    {
        $ticked = array_fill_keys(array_map('intval', $outsideSchemeLineIds), true);

        $onScheme = fn (array $line): bool => SalesTaxBucket::from($line['bucket'])->isOnReturn()
            && $scheme->isActiveOn($line['entry_date']);

        $withOriginal = $this->voidsOfOutsideTransactions($agency, $lines, $lines->filter($onScheme));

        // A tick takes the whole document outside the scheme, so its other
        // lines in the period — the reversal of a void, say — go with it.
        $tickedDocuments = [];

        foreach ($lines as $line) {
            $key = VatDocumentValues::documentKey($line['source_type'] ?? null, $line['source_id'] ?? null);

            if ($key !== null && isset($ticked[(int) $line['journal_line_id']]) && $onScheme($line)) {
                $tickedDocuments[$key] = true;
            }
        }

        return $lines->map(function (array $line) use ($ticked, $tickedDocuments, $withOriginal, $onScheme): array {
            if (! $onScheme($line)) {
                return $line + ['scheme' => null];
            }

            $isSale = $line['bucket'] === SalesTaxBucket::Collected->value;

            if ($isSale && ! in_array($line['source_type'] ?? null, VatDocumentValues::SALES_DOCUMENTS, true)) {
                return $line + ['scheme' => FlatRateTreatment::AlwaysOutside->value];
            }

            if (isset($withOriginal[(int) $line['journal_line_id']])) {
                return $line + ['scheme' => FlatRateTreatment::OutsideWithOriginal->value];
            }

            $key = VatDocumentValues::documentKey($line['source_type'] ?? null, $line['source_id'] ?? null);
            $outside = isset($ticked[(int) $line['journal_line_id']]) || ($key !== null && isset($tickedDocuments[$key]));

            return $line + ['scheme' => ($outside ? FlatRateTreatment::Outside : FlatRateTreatment::InScheme)->value];
        })->values();
    }

    /**
     * The reversal lines that undo a transaction an earlier, filed return of
     * this agency accounted for outside the scheme, as a set of journal line
     * ids. Left in the scheme, the void of a purchase whose VAT was reclaimed
     * would only be credited to Irrecoverable VAT — the VAT reclaimed would
     * never be repaid — and the void of a sale whose VAT was paid in full
     * would bring back only the flat rate share.
     *
     * A filed return records how it treated each line
     * (`tax_return_lines.flat_rate_treatment`), and a void names the entry it
     * reverses, so the two are matched on that entry. A document moves whole;
     * a manual journal line is matched to the line it reverses by its bucket
     * and amount. A void whose transaction is dated in this same period is
     * left alone: there the tick on the return covers both lines.
     *
     * @param  Collection<int, covariant array<string, mixed>>  $lines  every line of the period
     * @param  Collection<int, covariant array<string, mixed>>  $onScheme  the lines on the return dated on a day on the scheme
     * @return array<int, true>
     */
    protected function voidsOfOutsideTransactions(TaxAgency $agency, Collection $lines, Collection $onScheme): array
    {
        $reversals = $onScheme->filter(fn (array $line) => (bool) $line['is_reversal']);

        if ($reversals->isEmpty()) {
            return [];
        }

        // The entry each reversal undoes. The agency fixes the company.
        $origins = JournalEntry::query()
            ->withoutGlobalScope(CompanyScope::class)
            ->where('company_id', $agency->company_id)
            ->whereIn('id', $reversals->pluck('entry_id')->unique()->values()->all())
            ->whereNotNull('reverses_entry_id')
            ->pluck('reverses_entry_id', 'id')
            ->map(fn ($id) => (int) $id);

        // Entries with a line of their own in this period are covered by the
        // return's own ticks.
        $inPeriod = $lines
            ->reject(fn (array $line) => (bool) $line['is_reversal'])
            ->pluck('entry_id')
            ->map(fn ($id) => (int) $id)
            ->flip();

        $earlier = $origins->reject(fn (int $originId) => $inPeriod->has($originId));

        if ($earlier->isEmpty()) {
            return [];
        }

        $filed = TaxReturnLine::query()
            ->whereIn('journal_entry_id', $earlier->unique()->values()->all())
            ->where('is_reversal', false)
            ->where('flat_rate_treatment', FlatRateTreatment::Outside->value)
            ->whereHas('taxReturn', fn ($returns) => $returns
                ->withoutGlobalScope(CompanyScope::class)
                ->where('company_id', $agency->company_id)
                ->where('tax_agency_id', $agency->id)
                ->where('status', TaxReturnStatus::Filed->value))
            ->toBase()
            ->get(['journal_entry_id', 'bucket', 'amount_cents']);

        /** @var array<int, array<string, true>> $outside  entry id => "bucket:amount" of each line filed outside the scheme */
        $outside = [];

        foreach ($filed as $row) {
            $outside[(int) $row->journal_entry_id][$row->bucket.':'.(int) $row->amount_cents] = true;
        }

        $voids = [];

        foreach ($reversals as $line) {
            $filedOutside = $outside[$earlier[$line['entry_id']] ?? 0] ?? null;

            if ($filedOutside === null) {
                continue;
            }

            $isDocument = VatDocumentValues::documentKey($line['source_type'] ?? null, $line['source_id'] ?? null) !== null;

            if ($isDocument || isset($filedOutside[$line['bucket'].':'.(-1 * (int) $line['amount_cents'])])) {
                $voids[(int) $line['journal_line_id']] = true;
            }
        }

        return $voids;
    }

    /**
     * @param  Collection<int, covariant array<string, mixed>>  $lines  as {@see classify()} returns them
     */
    public function figures(TaxAgency $agency, FlatRateScheme $scheme, CarbonInterface $start, CarbonInterface $end, Collection $lines): FlatRateFigures
    {
        $returnLines = $lines->filter(fn (array $line) => SalesTaxBucket::from($line['bucket'])->isOnReturn());

        // A document's value follows its VAT lines. One left off the return
        // takes its value with it — per occurrence, so leaving off only a
        // void's reversal leaves the document counting in full — and one
        // outside the scheme leaves flat rate turnover whole.
        $excludedDocuments = VatDocumentValues::excludedOccurrences($returnLines->filter(fn (array $line) => $line['excluded']));
        $outsideDocuments = $this->documentKeys($returnLines->filter(
            fn (array $line) => ! $line['excluded']
                && (FlatRateTreatment::tryFrom((string) $line['scheme'])?->takesDocumentOutside() ?? false),
        ));

        $included = $returnLines
            ->reject(fn (array $line) => $line['excluded'])
            ->map(fn (array $line) => $line + ['day' => CarbonImmutable::parse($line['entry_date'])->toDateString()]);

        $segments = [];

        foreach ($scheme->segmentsFor($start, $end) as $segment) {
            $inSegment = $included->filter(fn (array $line) => $line['day'] >= $segment['from'] && $line['day'] <= $segment['to']);

            $sum = fn (SalesTaxBucket $bucket, bool $inScheme): int => (int) $inSegment
                ->filter(fn (array $line) => $line['bucket'] === $bucket->value
                    && ($line['scheme'] === FlatRateTreatment::InScheme->value) === $inScheme)
                ->sum('amount_cents');

            $row = [
                'from' => $segment['from'],
                'to' => $segment['to'],
                'basis_points' => $segment['basis_points'],
                'turnover_cents' => 0,
                'flat_rate_vat_cents' => 0,
                'vat_charged_cents' => 0,
                'input_vat_not_reclaimed_cents' => 0,
                'outside_vat_on_sales_cents' => $sum(SalesTaxBucket::Collected, false),
                'outside_input_vat_cents' => $sum(SalesTaxBucket::Paid, false),
            ];

            if ($segment['basis_points'] === null) {
                // Off the scheme: every document counts as it always has.
                $segments[] = $row + [
                    'outside_net_sales_cents' => $this->documents->netSalesCents($agency, $segment['from'], $segment['to'], $excludedDocuments),
                    'outside_net_purchases_cents' => $this->documents->netPurchasesCents($agency, $segment['from'], $segment['to'], $excludedDocuments),
                ];

                continue;
            }

            $vatCharged = $sum(SalesTaxBucket::Collected, true);
            // Outside wins the union: such a document is out of turnover
            // whichever of its lines is on the return.
            $turnover = $this->documents->netSalesCents($agency, $segment['from'], $segment['to'], $outsideDocuments + $excludedDocuments)
                + $vatCharged;

            $segments[] = [
                ...$row,
                'turnover_cents' => $turnover,
                'flat_rate_vat_cents' => self::flatRateVat($turnover, $segment['basis_points']),
                'vat_charged_cents' => $vatCharged,
                'input_vat_not_reclaimed_cents' => $sum(SalesTaxBucket::Paid, true),
                'outside_net_sales_cents' => $this->documents->netSalesCents($agency, $segment['from'], $segment['to'], $excludedDocuments, $outsideDocuments),
                'outside_net_purchases_cents' => $this->documents->netPurchasesCents($agency, $segment['from'], $segment['to'], $excludedDocuments, $outsideDocuments),
            ];
        }

        return new FlatRateFigures(
            $segments,
            $agency->flat_rate_income_account_id !== null ? (int) $agency->flat_rate_income_account_id : null,
            $agency->flat_rate_expense_account_id !== null ? (int) $agency->flat_rate_expense_account_id : null,
        );
    }

    /**
     * @param  Collection<int, covariant array<string, mixed>>  $lines
     * @return array<string, true>
     */
    protected function documentKeys(Collection $lines): array
    {
        $keys = [];

        foreach ($lines as $line) {
            $key = VatDocumentValues::documentKey($line['source_type'] ?? null, $line['source_id'] ?? null);

            if ($key !== null) {
                $keys[$key] = true;
            }
        }

        return $keys;
    }
}
