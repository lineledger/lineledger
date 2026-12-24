<?php

namespace App\Services\Recurring;

use App\Actions\Purchasing\SaveBill;
use App\Actions\Sales\SaveInvoice;
use App\Actions\Sales\SendInvoiceToCustomer;
use App\Enums\RecurrenceEndType;
use App\Enums\RecurringAutomationMode;
use App\Enums\ScheduledWork;
use App\Enums\SensitiveFeature;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\RecurringDocument;
use App\Scopes\CompanyScope;
use App\Services\Posting\InvoicePoster;
use App\Support\Locales;
use App\Support\Mail\Recipients;
use App\Support\Security\SensitiveFeatureGate;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Turns recurring schedules into invoices/bills by feeding the existing
 * SaveInvoice / SaveBill actions. By default each occurrence is a Draft a human
 * reviews and posts. An invoice schedule may instead opt to post automatically,
 * or post and email the customer — see {@see RecurringAutomationMode}. Posting
 * the books refuse (a closed or filed period, no stock, no tax agency, …) leaves
 * the invoice as a draft with the reason on it, which its schedule shows until the
 * draft is dealt with, and on a multi-occurrence catch-up only the most recent
 * invoice that posted is emailed. Bill schedules always draft.
 *
 * A draft that can't even be built pauses the schedule with the reason. The
 * owners are told once, when the first refused draft starts waiting, whether the
 * nightly run or "Generate now" left it. An unexpected error is thrown, undoing this
 * schedule's work; the caller goes on to the next schedule.
 *
 * Runs safely outside an HTTP request: the SaveX actions read app('current_company'),
 * which is not bound in a job/command, so generation binds it for the duration of
 * each action call. A row lock plus a re-read of next_run_date inside the transaction
 * make generation idempotent and safe against concurrent workers.
 */
class RecurringDocumentGenerator
{
    /**
     * Hard cap on catch-up occurrences generated in a single run, guarding
     * against a pathological backdated start_date flooding the queue.
     */
    protected const MAX_CATCHUP = 60;

    public function __construct(
        protected NextRunDateCalculator $calculator,
        protected ScheduleProblemAlert $alert,
    ) {}

    /**
     * Generate every occurrence due on or before $today (catching up if the
     * scheduler missed days), advancing the schedule and applying its end rule.
     * Nothing in a restored copy that has them paused ({@see ScheduledWork}).
     *
     * @return Collection<int, Invoice|Bill>
     */
    public function generateDue(RecurringDocument $document, CarbonImmutable $today): Collection
    {
        $created = collect();

        // The calendar day as a date column holds it, midnight UTC. $today is
        // midnight where the organization is, which is another instant.
        $today = CarbonImmutable::parse($today->toDateString());
        $organization = Company::query()->findOrFail($document->company_id);

        if ($organization->pausesScheduledWork(ScheduledWork::RecurringDocuments)) {
            return $created;
        }

        // Bound as the transaction begins, not only while a draft is built: that
        // is when it takes its turn with the saves people make (OrganizationTurn).
        $this->withCompany($organization, fn () => DB::transaction(function () use ($document, $today, $created): void {
            $doc = $this->lockFresh($document);

            if ($doc === null) {
                return;
            }

            $company = Company::query()->findOrFail($doc->company_id);

            $reason = $this->withCompany($company, fn (): ?string => Locales::using('en', fn (): ?string => $this->blockingReason($doc)));
            if ($reason !== null) {
                $this->pause($company, $doc, $reason);

                return;
            }

            // The books' refusals are kept, so they are raised in the language
            // the organization shares, not the worker's.
            $language = Locales::forDocument(null, $company);
            $iterations = 0;
            $ownersKnow = $doc->refusedDrafts()->exists();

            while ($doc->is_active
                && $doc->next_run_date !== null
                && $doc->next_run_date->lessThanOrEqualTo($today)) {
                if (++$iterations > self::MAX_CATCHUP) {
                    Log::warning('Recurring schedule hit catch-up cap.', [
                        'recurring_document_id' => $doc->id,
                        'company_id' => $doc->company_id,
                    ]);
                    break;
                }

                $date = CarbonImmutable::parse($doc->next_run_date->toDateString());

                try {
                    $created->push(Locales::using($language, fn (): Invoice|Bill => DB::transaction(fn (): Invoice|Bill => $this->generateStep($doc, $company, $date))));
                } catch (Throwable $e) {
                    // The draft could not be built. The date stays due, so it is
                    // generated once the schedule is fixed and resumed.
                    $reason = ScheduleRefusal::storedReasonOrThrow($e, $language);
                    $doc->refresh();
                    $this->pause($company, $doc, $reason);

                    break;
                }

                if (! $doc->is_active) {
                    break;
                }
            }

            $refused = $created->whereNotNull('auto_post_problem');

            if ($refused->isNotEmpty() && ! $ownersKnow) {
                $this->alert->send($company, $doc, $refused->last()->auto_post_problem, $refused->count());
            }

            // Post all caught-up occurrences but email only the most recent that
            // posted, so a backdated schedule doesn't blast the customer with a
            // stack of invoices. The others reach them with a payment reminder.
            $this->queueAutoEmail($doc, $company, $created->whereNotNull('journal_entry_id')->last());
        }));

        return $created;
    }

    /**
     * Generate a single occurrence immediately (manual "Generate now"), using the
     * scheduled next_run_date, or the company's today when none is set. Throws if
     * the schedule is inactive or references something that no longer exists.
     */
    public function generateOne(RecurringDocument $document): Invoice|Bill
    {
        return DB::transaction(function () use ($document): Invoice|Bill {
            $doc = $this->lockFresh($document);

            if ($doc === null || ! $doc->is_active) {
                throw new RuntimeException(__('This recurring schedule is paused or ended.'));
            }

            $company = Company::query()->findOrFail($doc->company_id);

            $reason = $this->withCompany($company, fn (): ?string => $this->blockingReason($doc));
            if ($reason !== null) {
                throw new RuntimeException($reason);
            }

            $date = $doc->next_run_date !== null
                ? CarbonImmutable::parse($doc->next_run_date->toDateString())
                : $company->currentDateTime()->startOfDay();

            $ownersKnow = $doc->refusedDrafts()->exists();
            $created = $this->generateStep($doc, $company, $date);

            // Whoever pressed the button reads the reason on screen.
            if ($created instanceof Invoice && $created->auto_post_problem !== null && ! $ownersKnow) {
                $this->alert->send($company, $doc, $created->auto_post_problem, except: Auth::user());
            }

            $this->queueAutoEmail($doc, $company, $created);

            return $created;
        });
    }

    /**
     * Create one draft for $date and advance the schedule one hop.
     */
    protected function generateStep(RecurringDocument $doc, Company $company, CarbonImmutable $date): Invoice|Bill
    {
        $created = $this->withCompany($company, fn (): Invoice|Bill => $this->createDraftFor($doc, $date));

        if ($created instanceof Invoice && $this->automationMode($doc)->postsAutomatically()) {
            $this->autoPost($company, $created);
        }

        $doc->occurrences_generated = (int) $doc->occurrences_generated + 1;
        $doc->last_generated_at = now();
        $doc->next_run_date = $this->calculator->next($doc, $date)->toDateString();

        $this->applyEndRule($doc);
        $doc->save();

        return $created;
    }

    protected function createDraftFor(RecurringDocument $doc, CarbonImmutable $date): Invoice|Bill
    {
        $lines = $doc->lines->map(fn ($line): array => [
            'item_id' => $line->item_id,
            'account_id' => $line->account_id,
            'description' => $line->description,
            'service_date' => $line->service_date?->toDateString(),
            'quantity' => $line->quantity,
            'unit_price_cents' => (int) $line->unit_price_cents,
            // A Discount line's percentage (null for a fixed amount); SaveInvoice
            // takes the line's type from its item.
            'rate_pct' => $line->rate_pct,
            'line_discount_cents' => (int) $line->line_discount_cents,
            'line_discount_pct' => $line->line_discount_pct,
            'tax_code_id' => $line->tax_code_id,
            'secondary_tax_code_id' => $line->secondary_tax_code_id,
            'class_id' => $line->class_id,
            'location_id' => $line->location_id,
        ])->all();

        if ($doc->isInvoice()) {
            $invoice = app(SaveInvoice::class)->handle([
                'contact_id' => $doc->contact_id,
                'invoice_no' => null,
                'invoice_date' => $date->toDateString(),
                'due_date' => null,
                'terms_id' => $doc->terms_id,
                'memo' => $doc->memo,
                'lines' => $lines,
            ]);

            // Link the draft to the member when this schedule is a membership
            // auto-renewal, so it surfaces in the member's dues history and reports.
            $stamp = ['recurring_document_id' => $doc->id];
            $memberId = Member::query()->where('recurring_document_id', $doc->id)->value('id');
            if ($memberId !== null) {
                $stamp['member_id'] = $memberId;
            }

            $invoice->forceFill($stamp)->save();

            return $invoice;
        }

        $bill = app(SaveBill::class)->handle([
            'contact_id' => $doc->contact_id,
            'bill_type' => $doc->bill_type?->value,
            'bill_no' => null,
            'vendor_reference' => $doc->vendor_reference,
            'bill_date' => $date->toDateString(),
            'due_date' => null,
            'terms_id' => $doc->terms_id,
            'memo' => $doc->memo,
            'lines' => $lines,
        ]);

        $bill->forceFill(['recurring_document_id' => $doc->id])->save();

        return $bill;
    }

    protected function automationMode(RecurringDocument $doc): RecurringAutomationMode
    {
        return $doc->automation_mode ?? RecurringAutomationMode::Draft;
    }

    /**
     * Post a freshly generated invoice to the books. When they refuse it, it stays
     * a draft that says why, with nothing else left of the attempt.
     */
    protected function autoPost(Company $company, Invoice $invoice): void
    {
        $language = Locales::forDocument(null, $company);

        try {
            $this->withCompany($company, fn () => Locales::using($language, fn () => app(InvoicePoster::class)->post($invoice)));
        } catch (Throwable $e) {
            $reason = ScheduleRefusal::storedReasonOrThrow($e, $language);
            // The poster's transaction was rolled back; so is what it left on the model.
            $invoice->refresh();
            $invoice->forceFill(['auto_post_problem' => $reason])->save();

            Log::warning('Recurring auto-post refused; left as a draft.', [
                'invoice_id' => $invoice->id,
                'company_id' => $company->id,
                'reason' => $reason,
            ]);
        }
    }

    /**
     * After the transaction commits, email a posted invoice to its customer when
     * the schedule is set to post-and-email. Skips drafts (auto-post refused) and
     * contacts with no email — the invoice stays posted, unsent.
     */
    protected function queueAutoEmail(RecurringDocument $doc, Company $company, Invoice|Bill|null $created): void
    {
        if (! $created instanceof Invoice || ! $this->automationMode($doc)->emailsAutomatically()) {
            return;
        }

        // A posted invoice has a journal entry; a draft (auto-post refused) does
        // not — and we never email a draft.
        if ($created->journal_entry_id === null) {
            return;
        }

        $email = $created->contact?->email;
        if ($email === null || $email === '') {
            return;
        }

        // Customer email kept behind two-factor authentication that isn't on:
        // the invoice stays posted, unsent, as for a customer with no email.
        if (! app(SensitiveFeatureGate::class)->allows(SensitiveFeature::CustomerEmail, $company, Auth::user())) {
            Log::info('Recurring auto-email skipped: customer email needs two-factor authentication.', [
                'invoice_id' => $created->id,
                'company_id' => $company->id,
            ]);

            return;
        }

        $message = $company->invoiceEmailMessageFor($created->contact, nothingToPay: (int) $created->total_cents === 0);

        // No sender to fall back on: nobody is behind a scheduled send.
        $cc = $company->invoiceSettingsOrNew()->email_cc_self
            ? Recipients::withCopiesTo($company->businessEmailsFor(null), [], [$email])
            : [];

        DB::afterCommit(function () use ($company, $created, $email, $message, $cc): void {
            $this->withCompany($company, fn () => app(SendInvoiceToCustomer::class)->handle($company, $created, [$email], $message, $cc));
        });
    }

    protected function applyEndRule(RecurringDocument $doc): void
    {
        switch ($doc->end_type) {
            case RecurrenceEndType::OnDate:
                if ($doc->end_date !== null
                    && $doc->next_run_date !== null
                    && $doc->next_run_date->greaterThan($doc->end_date)) {
                    $doc->is_active = false;
                    $doc->next_run_date = null;
                }
                break;

            case RecurrenceEndType::AfterOccurrences:
                if ($doc->max_occurrences !== null
                    && (int) $doc->occurrences_generated >= (int) $doc->max_occurrences) {
                    $doc->is_active = false;
                    $doc->next_run_date = null;
                }
                break;

            case RecurrenceEndType::Never:
            default:
                break;
        }
    }

    /**
     * Re-read the schedule under a row lock so concurrent workers cannot both
     * generate the same occurrence, with its line template eager-loaded. Null
     * once the schedule was deleted: it generates nothing more.
     */
    protected function lockFresh(RecurringDocument $document): ?RecurringDocument
    {
        return RecurringDocument::query()
            ->withoutGlobalScope(CompanyScope::class)
            ->whereKey($document->getKey())
            ->lockForUpdate()
            ->with('lines')
            ->first();
    }

    /**
     * Returns a human reason the schedule cannot generate (dead contact/account),
     * or null when generation is safe.
     */
    protected function blockingReason(RecurringDocument $doc): ?string
    {
        // Use default scopes so a soft-deleted (trashed) contact/account reads as
        // gone. The company scope is inert in console context and otherwise only
        // matches the schedule's own tenant, so it never hides a live reference.
        $contact = Contact::query()->find($doc->contact_id);
        if ($contact === null) {
            return __('The linked contact no longer exists.');
        }

        $accountIds = $doc->lines->pluck('account_id')->filter()->unique();
        $foundIds = Account::query()->whereIn('id', $accountIds)->pluck('id');

        if ($foundIds->count() !== $accountIds->count()) {
            return __('A line account no longer exists.');
        }

        return null;
    }

    protected function pause(Company $company, RecurringDocument $doc, string $reason): void
    {
        $doc->is_active = false;
        $doc->paused_reason = $reason;
        $doc->save();

        $this->alert->send($company, $doc, $reason);
    }

    /**
     * Bind $company as the current tenant for the closure, then restore whatever
     * (if anything) was bound before — so the reused SaveX actions and the global
     * company scope behave correctly inside a job.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    protected function withCompany(Company $company, Closure $callback): mixed
    {
        $previous = app()->bound('current_company') ? app('current_company') : null;
        app()->instance('current_company', $company);

        try {
            return $callback();
        } finally {
            if ($previous !== null) {
                app()->instance('current_company', $previous);
            } else {
                app()->forgetInstance('current_company');
            }
        }
    }
}
