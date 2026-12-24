<?php

namespace App\Services\Posting;

use App\Models\JournalEntry;
use App\Models\TaxReturn;
use App\Services\Tax\FlatRateFigures;
use App\Services\Tax\TaxReturnFigures;
use App\Services\Tax\TaxReturnFiler;
use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * Posts the adjustments a tax return carries against an account other than the
 * agency's payable account — one journal entry, dated the last day of the
 * return's period, so the payable account's balance at period end ties to the
 * filed net owing.
 *
 * Per adjustment, by its effect on the net owing:
 *   raises it (e.g. a correction):   DR  account        CR  Tax Payable
 *   lowers it (e.g. a commission):   DR  Tax Payable    CR  account
 *
 * Adjustments coded to the payable account itself post nothing — the amount is
 * already in the ledger. Called from inside {@see TaxReturnFiler},
 * whose transaction and audit record cover the entry.
 *
 * A UK return under HMRC's Flat Rate Scheme adds up to two more pairs to the
 * same entry, by the same rule ({@see FlatRateFigures::postings()}):
 *   flat rate VAT less the VAT charged on sales, against the scheme's income
 *     account — usually lowering what is owed:  DR  VAT Payable  CR  income
 *   input VAT not reclaimed, against the Irrecoverable VAT expense account:
 *                                               DR  expense      CR  VAT Payable
 * So turnover in the accounts is gross less flat rate VAT and irrecoverable
 * input VAT is an expense (VAT Notice 733 §7.8:
 * https://www.gov.uk/guidance/flat-rate-scheme-for-small-businesses-vat-notice-733--2;
 * BIM31585: https://www.gov.uk/hmrc-internal-manuals/business-income-manual/bim31585).
 */
class TaxReturnAdjustmentPoster
{
    public function __construct(
        protected JournalPoster $journalPoster,
        protected EntryNumberGenerator $entryNumbers,
    ) {}

    /**
     * Post the return's ledger adjustments and, under the Flat Rate Scheme,
     * the scheme's two legs. Returns null when nothing posts.
     */
    public function post(TaxReturn $return, TaxReturnFigures $figures): ?JournalEntry
    {
        $postings = [];

        foreach ($figures->postingAdjustments() as $adjustment) {
            $postings[] = [
                'account_id' => $adjustment['account_id'],
                'effect_cents' => $adjustment['effect_cents'],
                'memo' => $adjustment['memo'] ?: "Tax return {$return->tax_return_no} — {$adjustment['kind']->label()} adjustment",
            ];
        }

        foreach ($figures->flatRatePostings() as $posting) {
            if (! $posting['account_id']) {
                throw new RuntimeException(__('Tax agency has no Flat Rate Scheme account configured.'));
            }

            $postings[] = [
                'account_id' => $posting['account_id'],
                'effect_cents' => $posting['effect_cents'],
                'memo' => "Tax return {$return->tax_return_no} — {$posting['memo']}",
            ];
        }

        $postings = array_values(array_filter($postings, fn (array $posting) => $posting['effect_cents'] !== 0));

        if ($postings === []) {
            return null;
        }

        $return->loadMissing('company', 'taxAgency');
        $payableAccountId = (int) $return->taxAgency->payable_account_id;

        if (! $payableAccountId) {
            throw new RuntimeException(__('Tax agency has no payable account configured.'));
        }

        $entry = JournalEntry::create([
            'entry_no' => $this->entryNumbers->next($return->company),
            'entry_date' => CarbonImmutable::parse($return->period_end)->toDateString(),
            'memo' => "Tax return {$return->tax_return_no} adjustments — {$return->taxAgency->name}",
            'source_type' => TaxReturn::class,
            'source_id' => $return->id,
        ]);

        $order = 0;

        foreach ($postings as $posting) {
            $effect = $posting['effect_cents'];
            $cents = abs($effect);
            $memo = $posting['memo'];

            // Raising the net owing credits the payable account; lowering it
            // (a commission the agency lets you keep) debits it.
            $entry->lines()->create([
                'account_id' => $effect > 0 ? $posting['account_id'] : $payableAccountId,
                'debit_cents' => $cents,
                'credit_cents' => 0,
                'memo' => $memo,
                'line_order' => $order++,
            ]);

            $entry->lines()->create([
                'account_id' => $effect > 0 ? $payableAccountId : $posting['account_id'],
                'debit_cents' => 0,
                'credit_cents' => $cents,
                'memo' => $memo,
                'line_order' => $order++,
            ]);
        }

        $entry->refresh();

        return $this->journalPoster->post($entry);
    }

    /**
     * Reverse the return's adjustment entry on its own date, so the reversal
     * lands in the same period and re-filing that period starts clean — and is
     * refused, like any posting, when that date is locked. An entry already
     * voided elsewhere is left as it is.
     */
    public function void(TaxReturn $return): void
    {
        $entry = $return->adjustmentJournalEntry;

        if (! $entry || $entry->isVoided()) {
            return;
        }

        $this->journalPoster->void(
            $entry,
            CarbonImmutable::parse($entry->entry_date),
            "Void of tax return {$return->tax_return_no} adjustments",
        );
    }
}
