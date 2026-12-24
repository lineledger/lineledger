<?php

namespace App\Services\Tax;

use App\Enums\AccountSubtype;
use App\Enums\TaxReturnAdjustmentKind;
use App\Enums\TaxReturnStatus;
use App\Models\Account;
use App\Models\Company;
use App\Models\JournalLine;
use App\Models\OpeningBalanceState;
use App\Models\TaxAgency;
use App\Models\TaxCode;
use App\Models\TaxReturn;
use App\Scopes\CompanyScope;
use App\Support\Reporting\DateBounds;
use App\Support\Tax\ProvincialSalesTax;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Works out Revenu Québec's GST/HST and QST return (FPZ-500) for a period,
 * from the books. The lines are those of guide FPZ-2034.G-V, Part 1
 * (https://www.revenuquebec.ca/en/online-services/forms-and-publications/fpz-2034-g-v/guide-to-detailed-gst/hst-and-qst-calculations-and-the-return-respecting-taxable-real-property-immovables-taxable-carbon-emission-allowances-and-imported-taxable-supplies/);
 * {@see GstQstReturn} holds the arithmetic.
 *
 *  - Line 101, the total value of supplies, is "generally the sales figure
 *    entered in your books of account": what the income accounts (subtype
 *    Income, so not Other Income) took in over the period, credits less debits
 *    on posted entries. Tax never reaches those accounts, so it is left out as
 *    the guide asks. The opening-balance entry is not a sale and is left out.
 *  - Lines 103 and 106 are the GST/HST collected on sales and paid on
 *    purchases, as the generic tax return counts them
 *    ({@see TaxReturnCalculator}), for every GST/HST agency chosen — GST and
 *    HST alike go on these lines. Lines 203 and 206 are the same for the QST
 *    agency.
 *  - When a tax return is saved for an agency with exactly this period (filed,
 *    or else the latest draft; never a void one), that agency's figures are
 *    the return's: what it leaves off stays off, and its adjustments go on
 *    lines 104 and 107 (204 and 207) by their effect — one that raises the tax
 *    owed on 104, one that lowers it on 107. So line 109 always equals the
 *    return's net owing. A filed return gives its figures as filed.
 *
 * Instalments and rebates are not recorded anywhere in the books, so lines
 * 110, 111, 210 and 211 are left to the page.
 *
 * Pure read service: nothing here writes.
 */
class GstQstReturnCalculator
{
    public function __construct(protected TaxReturnCalculator $returns) {}

    /**
     * @param  Collection<int, TaxAgency>  $gstAgencies  every agency whose tax goes on lines 103 to 107
     */
    public function calculate(Company $company, Collection $gstAgencies, TaxAgency $qstAgency, CarbonInterface $start, CarbonInterface $end): GstQstReturn
    {
        // Lines come from an agency's payable account: two agencies on one
        // account would count it twice.
        $gst = $gstAgencies
            ->unique(fn (TaxAgency $agency) => (int) $agency->payable_account_id)
            ->map(fn (TaxAgency $agency) => $this->side($agency, $start, $end));

        return new GstQstReturn(
            suppliesCents: $this->suppliesCents($company, $start, $end),
            gst: GstQstReturnSide::sum($gst),
            qst: $this->side($qstAgency, $start, $end),
        );
    }

    /**
     * The agency that collects the QST: the one the seeded QST code belongs
     * to, or else the organization's provincial agency unless that is a
     * GST/HST one (a Canada Revenue Agency renamed "Revenu Québec").
     */
    public function defaultQstAgency(Company $company): ?TaxAgency
    {
        $agencies = $this->agencies($company);

        $byCode = TaxCode::query()
            ->withoutGlobalScope(CompanyScope::class)
            ->where('company_id', $company->id)
            ->where('code', ProvincialSalesTax::Quebec->taxCode())
            ->value('agency_id');

        if ($byCode !== null && ($agency = $agencies->firstWhere('id', (int) $byCode))) {
            return $agency;
        }

        $provincial = $company->provincialTaxAgency();
        $agency = $provincial ? $agencies->firstWhere('id', $provincial->id) : null;

        return $agency && ! $this->isFederal($company, $agency) ? $agency : null;
    }

    /**
     * The agencies that collect the GST/HST: the Canada Revenue Agency, by its
     * name or by the system GST/HST payable account a new organization gives
     * it.
     *
     * @return Collection<int, TaxAgency>
     */
    public function defaultGstAgencies(Company $company, ?TaxAgency $qstAgency = null): Collection
    {
        return $this->agencies($company)
            ->filter(fn (TaxAgency $agency) => $agency->id !== $qstAgency?->id && $this->isFederal($company, $agency))
            ->values();
    }

    /**
     * Line 101: credits less debits on the income accounts (not Other Income)
     * over the period, on posted entries other than the opening balance.
     */
    public function suppliesCents(Company $company, CarbonInterface $start, CarbonInterface $end): int
    {
        $row = JournalLine::query()
            ->whereIn('account_id', Account::query()
                ->withoutGlobalScope(CompanyScope::class)
                ->withTrashed()
                ->where('company_id', $company->id)
                ->where('subtype', AccountSubtype::Income->value)
                ->select('id'))
            ->where('is_posted', true)
            ->whereBetween('entry_date', DateBounds::between($start, $end))
            ->whereDoesntHave('journalEntry', fn ($entry) => $entry->where('source_type', OpeningBalanceState::class))
            ->selectRaw('COALESCE(SUM(credit_cents), 0) AS credits, COALESCE(SUM(debit_cents), 0) AS debits')
            ->first();

        return (int) ($row->credits ?? 0) - (int) ($row->debits ?? 0);
    }

    /**
     * One agency's lines 103 to 107 (or 203 to 207).
     */
    public function side(TaxAgency $agency, CarbonInterface $start, CarbonInterface $end): GstQstReturnSide
    {
        $return = $this->savedReturn($agency, $start, $end);

        if ($return === null) {
            $figures = $this->returns->calculate($agency, $start, $end);

            return new GstQstReturnSide($figures->collectedCents, 0, $figures->paidCents, 0);
        }

        // Read through the cast: the status is an enum, not the column's string.
        if ($return->getAttribute('status') === TaxReturnStatus::Filed) {
            $collected = (int) $return->collected_cents;
            $paid = (int) $return->paid_cents;
            $adjustments = $return->adjustments
                ->map(fn ($adjustment) => ['kind' => $adjustment->kind, 'amount_cents' => (int) $adjustment->amount_cents])
                ->all();
        } else {
            $figures = $this->returns->forReturn($return);
            $collected = $figures->collectedCents;
            $paid = $figures->paidCents;
            $adjustments = $figures->adjustments;
        }

        // The return's collected and ITC totals already hold its Collected and
        // ITC adjustments; take those back out so they show on 104 and 107.
        $addedToTax = $addedToCredits = 0;

        foreach ($adjustments as $adjustment) {
            $kind = $adjustment['kind'];
            $amount = (int) $adjustment['amount_cents'];
            $effect = $kind->effectOnNet($amount);

            $collected -= $kind === TaxReturnAdjustmentKind::Collected ? $amount : 0;
            $paid -= $kind === TaxReturnAdjustmentKind::Paid ? $amount : 0;
            $addedToTax += max($effect, 0);
            $addedToCredits += max(-$effect, 0);
        }

        return new GstQstReturnSide($collected, $addedToTax, $paid, $addedToCredits, [$return]);
    }

    /**
     * The tax return saved for the agency with exactly this period: a filed
     * one first, then the latest draft. A void return is not a filing.
     */
    public function savedReturn(TaxAgency $agency, CarbonInterface $start, CarbonInterface $end): ?TaxReturn
    {
        return TaxReturn::query()
            ->withoutGlobalScope(CompanyScope::class)
            ->where('company_id', $agency->company_id)
            ->where('tax_agency_id', $agency->id)
            ->whereDate('period_start', CarbonImmutable::parse($start)->toDateString())
            ->whereDate('period_end', CarbonImmutable::parse($end)->toDateString())
            ->where('status', '!=', TaxReturnStatus::Void->value)
            ->with('adjustments', 'taxAgency')
            ->get()
            ->sortBy(fn (TaxReturn $return) => [$return->getAttribute('status') === TaxReturnStatus::Filed ? 0 : 1, -$return->id])
            ->first();
    }

    /**
     * Whether an agency collects the federal GST/HST.
     */
    public function isFederal(Company $company, TaxAgency $agency): bool
    {
        $federalAccountId = $this->federalPayableAccountId($company);

        return $agency->name === 'Canada Revenue Agency'
            || ($federalAccountId !== null && (int) $agency->payable_account_id === $federalAccountId);
    }

    /**
     * @return Collection<int, TaxAgency>
     */
    protected function agencies(Company $company): Collection
    {
        return TaxAgency::query()
            ->withoutGlobalScope(CompanyScope::class)
            ->where('company_id', $company->id)
            ->orderBy('name')
            ->get();
    }

    /**
     * The GST/HST payable account a new Canadian organization is given: its
     * system tax payable account (code 2200), which can't be renumbered.
     */
    protected function federalPayableAccountId(Company $company): ?int
    {
        $id = Account::query()
            ->withoutGlobalScope(CompanyScope::class)
            ->where('company_id', $company->id)
            ->where('subtype', AccountSubtype::TaxPayable->value)
            ->where('is_system', true)
            ->orderBy('code')
            ->value('id');

        return $id !== null ? (int) $id : null;
    }
}
