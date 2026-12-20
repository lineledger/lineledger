<?php

namespace App\Services\Reminders;

use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceReminderLog;
use App\Models\ReminderTier;
use App\Services\Sales\CustomerAmountDue;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Works out which invoices are due for a payment reminder today, and at which
 * tier. For each eligible invoice it picks the single highest tier that has
 * fired (so a backlogged invoice gets one current notice, not a stack), and
 * skips anything already logged for that tier — the scheduled run is therefore
 * idempotent and never double-sends.
 *
 * Eligibility: an open invoice with a balance that the customer's credit on
 * account doesn't cover, reminders not disabled on the invoice, the customer opted
 * in to reminder emails, and a customer email on file.
 *
 * The Reminders worklist passes $includeOptedOut to surface customers who have
 * reminder emails switched off, so a user can still chase one by hand; the
 * scheduled run always uses the default and never sees them.
 */
class DueReminderResolver
{
    public function __construct(private readonly CustomerAmountDue $amountDue) {}

    /**
     * Each row's amount_cents is what is left to pay on the invoice once the
     * customer's credit is taken off.
     *
     * @param  CarbonImmutable  $today  The organization's own calendar day.
     * @param  Collection<int, ReminderTier>|null  $tiers  Pre-loaded active tiers; resolved from the company when null.
     * @param  bool  $includeOptedOut  Include customers who have reminder emails turned off.
     * @return Collection<int, array{invoice: Invoice, tier: ReminderTier, amount_cents: int}>
     */
    public function due(Company $company, CarbonImmutable $today, ?Collection $tiers = null, bool $includeOptedOut = false): Collection
    {
        $tiers = ($tiers ?? ReminderTier::query()
            ->where('company_id', $company->id)
            ->where('is_active', true)
            ->orderBy('tier_order')
            ->get())
            ->sortByDesc('offset_days')   // most-overdue tier first
            ->values();

        if ($tiers->isEmpty()) {
            return collect();
        }

        $sent = InvoiceReminderLog::query()
            ->where('company_id', $company->id)
            ->get()
            ->groupBy('invoice_id');

        $candidates = Invoice::query()
            ->withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->openWithBalance()
            ->where('reminders_enabled', true)
            ->whereHas('contact', fn ($q) => $q
                ->when(! $includeOptedOut, fn ($q) => $q->where('reminder_emails_enabled', true))
                ->whereNotNull('email')
                ->where('email', '!=', ''))
            ->with('contact')
            ->get();

        $amountsDue = $candidates->isEmpty() ? [] : $this->amountDue->byInvoice(
            $company,
            $candidates->pluck('contact_id')->unique()->map(fn ($id): int => (int) $id)->values()->all(),
        );

        // The calendar day as a due date holds it, midnight UTC. $today is
        // midnight where the organization is, which is another instant.
        $today = CarbonImmutable::parse($today->toDateString());

        return $candidates
            ->map(function (Invoice $invoice) use ($tiers, $today, $sent, $amountsDue): ?array {
                $amountDue = $amountsDue[$invoice->id] ?? 0;

                if (! $invoice->due_date || $amountDue <= 0) {
                    return null;
                }

                $dueDate = CarbonImmutable::parse($invoice->due_date);

                // The current tier is the highest whose fire date has arrived.
                $current = $tiers->first(
                    fn (ReminderTier $tier): bool => ! $today->lessThan($dueDate->addDays($tier->offset_days)),
                );

                if ($current === null) {
                    return null;
                }

                $alreadySent = ($sent[$invoice->id] ?? collect())
                    ->contains('reminder_tier_id', $current->id);

                return $alreadySent ? null : ['invoice' => $invoice, 'tier' => $current, 'amount_cents' => $amountDue];
            })
            ->filter()
            ->values();
    }
}
