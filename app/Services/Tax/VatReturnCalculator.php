<?php

namespace App\Services\Tax;

use App\Models\TaxAgency;
use App\Models\TaxReturn;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Works out the HMRC nine-box VAT return for a VAT agency and period.
 *
 * Boxes 1 and 4 are the same VAT the generic tax return counts (collected on
 * sales, reclaimed on purchases — {@see TaxReturnCalculator}), so a VAT return
 * and its tax return always agree, exclusions and adjustments included. An
 * "other" adjustment has no box of its own on the HMRC form, so it is folded in
 * the way HMRC asks for small error corrections: an increase in what is owed
 * goes in Box 1, a decrease in Box 4. Box 5 therefore always equals the tax
 * return's net owing.
 *
 * Boxes 6 and 7 are the ex-VAT values of the sales and purchases coded to one
 * of the agency's tax codes — standard, reduced, zero-rated or exempt — taken
 * from the posted source documents in the period, in the home currency. A line
 * with no tax code is outside the scope of VAT (wages, transfers, loan
 * repayments…), which is exactly what HMRC leaves out of those boxes. A void
 * lands where the ledger puts it: the document still counts in its own period,
 * and comes off again in the period of its reversing entry — the same split
 * Boxes 1 and 4 make, so a void in a later quarter corrects that quarter.
 *
 * Only the seven VAT documents feed Boxes 6 and 7. VAT keyed straight onto the
 * payable account (a journal entry, an imported transaction) still reaches
 * Boxes 1 and 4 through the ledger, but carries no net value to report.
 *
 * Boxes 2, 8 and 9 cover Northern Ireland's trade in goods with the EU, which
 * the ledger does not distinguish; they are reported as zero.
 *
 * Under HMRC's Flat Rate Scheme four boxes change (VAT Notice 700/12 §4.1:
 * https://www.gov.uk/guidance/how-to-fill-in-and-submit-your-vat-return-vat-notice-70012).
 * Box 1 is the flat rate VAT plus any VAT accounted for outside the scheme;
 * Box 4 is only the input VAT reclaimed outside it (capital goods of £2,000 or
 * more including VAT); Box 6 is the flat rate turnover including VAT, plus the
 * ex-VAT value of sales outside the scheme; Box 7 is the ex-VAT value of the
 * purchases claimed in Box 4. {@see FlatRateSchemeCalculator} works them out,
 * and Box 5 still equals the tax return's net owing.
 *
 * Pure read service: nothing here writes.
 */
class VatReturnCalculator
{
    public function __construct(
        protected TaxReturnCalculator $returns,
        protected VatDocumentValues $documents,
    ) {}

    /**
     * The boxes for a tax return: frozen at filing when the return carries a
     * snapshot, otherwise worked out live from its period, exclusions and
     * adjustments.
     */
    public function forReturn(TaxReturn $return): VatReturnBoxes
    {
        // Read through the cast as mixed: a return filed before this column
        // existed — or outside the UK — has no snapshot.
        $snapshot = $return->getAttribute('vat_boxes');

        if (is_array($snapshot) && $snapshot !== []) {
            return VatReturnBoxes::fromArray($snapshot);
        }

        return $this->fromFigures(
            $this->returns->forReturn($return),
            $return->taxAgency,
            CarbonImmutable::parse($return->period_start),
            CarbonImmutable::parse($return->period_end),
        );
    }

    /**
     * The boxes for an agency and period with nothing excluded or adjusted —
     * what a VAT return for that period would show before any review.
     */
    public function forPeriod(TaxAgency $agency, CarbonInterface $start, CarbonInterface $end): VatReturnBoxes
    {
        return $this->fromFigures($this->returns->calculate($agency, $start, $end), $agency, $start, $end);
    }

    public function fromFigures(TaxReturnFigures $figures, TaxAgency $agency, CarbonInterface $start, CarbonInterface $end): VatReturnBoxes
    {
        $other = $figures->otherAdjustmentsCents;
        $flatRate = $figures->flatRate;

        if ($flatRate !== null) {
            // The flat rate VAT replaces the VAT charged on sales in the
            // scheme, and input VAT in the scheme is not reclaimed.
            return VatReturnBoxes::make(
                vatOnSales: $figures->collectedCents + max($other, 0) + $flatRate->incomeEffectCents(),
                vatReclaimed: $figures->paidCents + max(-$other, 0) - $flatRate->expenseEffectCents(),
                netSales: $flatRate->salesValueCents(),
                netPurchases: $flatRate->purchasesValueCents(),
            );
        }

        $excluded = $this->excludedDocuments($figures);

        return VatReturnBoxes::make(
            vatOnSales: $figures->collectedCents + max($other, 0),
            vatReclaimed: $figures->paidCents + max(-$other, 0),
            netSales: $this->netSalesCents($agency, $start, $end, $excluded),
            netPurchases: $this->netPurchasesCents($agency, $start, $end, $excluded),
        );
    }

    /**
     * Ex-VAT value of the sales coded to the agency's tax codes
     * ({@see VatDocumentValues::netSalesCents()}).
     *
     * @param  array<string, true|array{original?: true, reversal?: true}>  $excluded  "Model\Class:id" keys left off the return
     */
    public function netSalesCents(TaxAgency $agency, CarbonInterface $start, CarbonInterface $end, array $excluded = []): int
    {
        return $this->documents->netSalesCents($agency, $start, $end, $excluded);
    }

    /**
     * Ex-VAT value of the purchases coded to the agency's tax codes
     * ({@see VatDocumentValues::netPurchasesCents()}).
     *
     * @param  array<string, true|array{original?: true, reversal?: true}>  $excluded  "Model\Class:id" keys left off the return
     */
    public function netPurchasesCents(TaxAgency $agency, CarbonInterface $start, CarbonInterface $end, array $excluded = []): int
    {
        return $this->documents->netPurchasesCents($agency, $start, $end, $excluded);
    }

    /**
     * The source documents whose VAT lines were left off the return: their
     * values come off Boxes 6 and 7 too, so a document moved to the next
     * period moves whole. A document voided in the period has two lines; each
     * takes its own half of the value with it.
     *
     * @return array<string, array{original?: true, reversal?: true}>
     */
    protected function excludedDocuments(TaxReturnFigures $figures): array
    {
        return VatDocumentValues::excludedOccurrences(
            $figures->returnLines()->filter(fn (array $line) => $line['excluded'] ?? false),
        );
    }
}
