<?php

namespace App\Services\Posting;

use App\Enums\AccountSubtype;
use App\Enums\AuditAction;
use App\Enums\BillPaymentStatus;
use App\Enums\BillStatus;
use App\Enums\InvoiceStatus;
use App\Enums\ReceiptStatus;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CurrencyRevaluation;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Scopes\CompanyScope;
use App\Services\Audit\AuditMute;
use App\Services\Currency\ExchangeRateService;
use App\Support\Currency;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Period-end Home Currency Adjustment.
 *
 * Two things can be wrong with a foreign account's home value at period end.
 *
 * Open foreign monetary balances (foreign AR/AP control, foreign bank/credit) are
 * carried in home cents at the rates in force when each transaction posted. At
 * period end their home value no longer matches the foreign balance at the
 * current rate; the difference is an UNREALIZED gain/loss. This posts one balanced
 * entry that revalues each account to the closing rate against the Unrealized
 * Gain/Loss account, plus an auto-reversing entry dated the next day (the estimate
 * is backed out so it never compounds with the next period's revaluation or with
 * the realized gain/loss booked on eventual settlement).
 *
 * A balance that is already settled, zero in its own currency, can still hold
 * home cents: rounding from payments in parts, a credit memo booked at another
 * rate than the invoice it closed, or money that left a bank account at another
 * rate than it came in at. No later transaction will clear those, so the same
 * entry clears them to Exchange Gain/Loss, and they aren't reversed.
 */
class CurrencyRevaluationService
{
    public function __construct(
        protected JournalPoster $journalPoster,
        protected EntryNumberGenerator $entryNumbers,
        protected ExchangeRateService $exchangeRates,
    ) {}

    /**
     * Revalue open foreign balances as of $asOf. Returns the revaluation record,
     * or null when nothing needed adjusting. $rateOverrides maps currency code to
     * a closing rate; any currency not present is resolved from the rate service.
     *
     * @param  array<string, string>  $rateOverrides
     */
    public function revalue(Company $company, CarbonImmutable $asOf, array $rateOverrides = []): ?CurrencyRevaluation
    {
        if (! $company->isMulticurrencyEnabled()) {
            return null;
        }

        $unrealizedId = $company->unrealized_gain_loss_account_id;

        if ($unrealizedId === null) {
            throw new DomainException(__('Organization has no Unrealized Gain/Loss account; enable a foreign currency first.'));
        }

        return DB::transaction(fn () => AuditMute::silence(function () use ($company, $asOf, $rateOverrides, $unrealizedId): ?CurrencyRevaluation {
            $existing = CurrencyRevaluation::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->whereDate('as_of_date', $asOf->toDateString())
                ->exists();

            if ($existing) {
                throw new DomainException(__('A currency revaluation already exists for :date.', ['date' => $asOf->toDateString()]));
            }

            $accounts = Account::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->whereNotNull('currency_code')
                ->whereIn('subtype', [
                    AccountSubtype::Bank->value,
                    AccountSubtype::CreditCard->value,
                    AccountSubtype::AccountsReceivable->value,
                    AccountSubtype::AccountsPayable->value,
                ])
                ->get()
                ->reject(fn (Account $account): bool => $company->isHomeCurrency($account->currency_code));

            /** @var array<int, int> $adjustments  account_id => signed home-cents adjustment */
            $adjustments = [];
            /** @var list<array{account: Account, contact_id: ?int, home: int}> $settled */
            $settled = [];
            $snapshot = [];

            // A later run has already cleared what is settled by this date, so
            // here it is an estimate like the rest: reversed the next day, and
            // gone for good on the later date.
            $clearsSettled = ! CurrencyRevaluation::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('as_of_date', '>', $asOf->toDateString())
                ->exists();

            foreach ($accounts as $account) {
                $balance = $this->balanceAsOf($account, $asOf, $clearsSettled);

                foreach ($balance['settled'] as $left) {
                    $settled[] = ['account' => $account, ...$left];
                }

                // Open items that cancel out are worth nothing at any rate.
                $adjustment = -$balance['home'];

                if ($balance['foreign'] !== 0) {
                    $currency = mb_strtoupper((string) $account->currency_code);
                    $rate = $rateOverrides[$currency]
                        ?? $this->exchangeRates->rateFor($company, (string) $account->currency_code, $asOf);
                    $adjustment += Currency::toHomeCents($balance['foreign'], $rate);

                    if ($adjustment !== 0) {
                        $snapshot[$currency] = $rate;
                    }
                }

                if ($adjustment !== 0) {
                    $adjustments[$account->id] = $adjustment;
                }
            }

            if ($adjustments === [] && $settled === []) {
                return null;
            }

            $revaluation = CurrencyRevaluation::withoutGlobalScopes()->create([
                'company_id' => $company->id,
                'as_of_date' => $asOf->toDateString(),
                'rate_snapshot' => $snapshot,
            ]);

            $entry = $this->postAdjustmentEntry($company, $revaluation, $asOf, $adjustments, (int) $unrealizedId, reverse: false, settled: $settled);
            $reversal = $adjustments === []
                ? null
                : $this->postAdjustmentEntry($company, $revaluation, $asOf->addDay(), $adjustments, (int) $unrealizedId, reverse: true);

            $revaluation->forceFill([
                'journal_entry_id' => $entry->id,
                'reversal_entry_id' => $reversal?->id,
            ])->save();

            $this->recomputeContacts($settled);

            return $revaluation;
        }));
    }

    /**
     * Build and post one balanced revaluation entry. Each account line nudges the
     * account's raw (debit − credit) balance by its adjustment; the net offsets to
     * Unrealized Gain/Loss. When $reverse is true every side is flipped (the next-
     * day backout). No foreign units move, so the foreign memo columns stay zero.
     *
     * The home cents left on $settled balances are cleared to Exchange Gain/Loss
     * on the same entry, each on its customer or vendor, and never on the backout.
     *
     * @param  array<int, int>  $adjustments
     * @param  list<array{account: Account, contact_id: ?int, home: int}>  $settled
     */
    private function postAdjustmentEntry(Company $company, CurrencyRevaluation $revaluation, CarbonImmutable $date, array $adjustments, int $unrealizedId, bool $reverse, array $settled = []): JournalEntry
    {
        $sign = $reverse ? -1 : 1;
        $memo = ($reverse ? 'Reversal — ' : '').'Home currency adjustment '.$revaluation->as_of_date->toDateString();

        $entry = JournalEntry::create([
            'entry_no' => $this->entryNumbers->next($company),
            'entry_date' => $date->toDateString(),
            'memo' => $memo,
            'source_type' => CurrencyRevaluation::class,
            'source_id' => $revaluation->id,
        ]);

        $order = 0;
        $total = 0;

        foreach ($adjustments as $accountId => $adjustment) {
            $value = $sign * $adjustment;
            $total += $value;

            $entry->lines()->create([
                'account_id' => $accountId,
                'debit_cents' => max($value, 0),
                'credit_cents' => max(-$value, 0),
                'memo' => 'Unrealized FX revaluation',
                'line_order' => $order++,
            ]);
        }

        if ($total !== 0) {
            $entry->lines()->create([
                'account_id' => $unrealizedId,
                'debit_cents' => max(-$total, 0),
                'credit_cents' => max($total, 0),
                'memo' => 'Unrealized exchange gain/loss',
                'line_order' => $order++,
            ]);
        }

        $cleared = 0;

        foreach ($settled as $left) {
            $cleared += $left['home'];

            $entry->lines()->create([
                'account_id' => $left['account']->id,
                'contact_id' => $left['contact_id'],
                'debit_cents' => max(-$left['home'], 0),
                'credit_cents' => max($left['home'], 0),
                'memo' => 'Exchange difference on a settled balance',
                'line_order' => $order++,
            ]);
        }

        if ($cleared !== 0) {
            $entry->lines()->create([
                'account_id' => $company->exchange_gain_loss_account_id
                    ?? throw new DomainException(__('Organization :company has no Exchange Gain/Loss account; enable a foreign currency first.', ['company' => $company->id])),
                'debit_cents' => max($cleared, 0),
                'credit_cents' => max(-$cleared, 0),
                'memo' => 'Realized exchange '.($cleared < 0 ? 'gain' : 'loss'),
                'line_order' => $order++,
            ]);
        }

        $entry->refresh();
        $this->journalPoster->post($entry);

        return $entry;
    }

    /**
     * A foreign account's balance as of the date, in its own currency and at
     * the home value it is carried at, with what is already settled taken out
     * of it, unless $clearsSettled is false. A receivable or payable is settled
     * customer by customer or vendor by vendor, a bank or card account as a whole.
     *
     * @return array{foreign: int, home: int, settled: list<array{contact_id: ?int, home: int}>}
     */
    private function balanceAsOf(Account $account, CarbonImmutable $asOf, bool $clearsSettled): array
    {
        $parts = $this->partsAsOf($account, $asOf);
        $foreign = (int) $parts->sum('foreign_cents');

        // Zero in the account's currency, but not in home currency.
        $zero = $parts->filter(fn (stdClass $part): bool => (int) $part->foreign_cents === 0 && (int) $part->home_cents !== 0);
        $unknown = $zero->reject(fn (stdClass $part): bool => $this->foreignAmountsKnown($account, $part));
        $settled = $clearsSettled ? $zero->diffKeys($unknown) : $zero->take(0);

        // Nor is a customer or vendor settled who only came to be later.
        if ($settled->isNotEmpty() && $this->isControlAccount($account)) {
            $open = [...$this->contactsOwingAsOf($account, $settled->pluck('contact_id')->filter()->all(), $asOf), ...$this->contactsWithLaterReversals($account, $asOf)];
            $settled = $settled->reject(fn (stdClass $part): bool => in_array((int) $part->contact_id, $open, true));
        }

        $home = (int) $parts->sum('home_cents') - (int) $settled->sum('home_cents');

        // With no foreign balance to restate, a home amount that never had a
        // foreign one is left as it is rather than written off.
        if ($foreign === 0) {
            $home -= (int) $unknown->sum('home_cents');
        }

        return [
            'foreign' => $foreign,
            'home' => $home,
            'settled' => array_values($settled->map(fn (stdClass $part): array => [
                'contact_id' => $part->contact_id === null ? null : (int) $part->contact_id,
                'home' => (int) $part->home_cents,
            ])->all()),
        ];
    }

    /**
     * The account's posted lines up to the date, summed per customer or vendor
     * on a receivable or payable and in one row on a bank or card account:
     * foreign cents, home cents, and how much of the home cents sits on lines
     * with no foreign amount (a revaluation's own lines have none by design, so
     * they don't count), in all and on documents and imported entries alone. A
     * void's reversal counts as what it reverses.
     *
     * @return Collection<int, stdClass>
     */
    private function partsAsOf(Account $account, CarbonImmutable $asOf): Collection
    {
        $source = "COALESCE(je.source_type, reversed.source_type, '')";
        $homeOnly = "jl.foreign_debit_cents = 0 AND jl.foreign_credit_cents = 0 AND {$source} <> ?";

        $query = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->leftJoin('journal_entries as reversed', 'reversed.id', '=', 'je.reverses_entry_id')
            ->where('jl.account_id', $account->id)
            ->where('jl.is_posted', true)
            ->where('jl.entry_date', '<=', $asOf->toDateString())
            ->selectRaw('COALESCE(SUM(jl.foreign_debit_cents - jl.foreign_credit_cents), 0) as foreign_cents')
            ->selectRaw('COALESCE(SUM(jl.debit_cents - jl.credit_cents), 0) as home_cents')
            ->selectRaw("COALESCE(SUM(CASE WHEN {$homeOnly} THEN jl.debit_cents - jl.credit_cents ELSE 0 END), 0) as home_only_cents", [CurrencyRevaluation::class])
            ->selectRaw("COALESCE(SUM(CASE WHEN {$homeOnly} AND {$source} <> '' THEN jl.debit_cents - jl.credit_cents ELSE 0 END), 0) as documents_home_only_cents", [CurrencyRevaluation::class]);

        return $this->isControlAccount($account)
            ? $query->addSelect('jl.contact_id')->groupBy('jl.contact_id')->orderBy('jl.contact_id')->get()
            : $query->selectRaw('NULL as contact_id')->get();
    }

    /**
     * Whether a balance at zero in its currency really is zero, rather than
     * missing a foreign amount. A line with a home amount only, such as a
     * home-currency cheque coded to the payable or an entry made before foreign
     * amounts were kept, could be a real balance in the foreign currency that
     * nobody recorded. A manual entry on a receivable or payable may also have
     * been a correction, the old way to clear what settled lines left: one that
     * took away part of it, and no more, doesn't stand in the way.
     */
    private function foreignAmountsKnown(Account $account, stdClass $part): bool
    {
        $homeOnly = (int) $part->home_only_cents;
        $settled = (int) $part->home_cents - $homeOnly;

        return $homeOnly === 0 || ($this->isControlAccount($account)
            && (int) $part->documents_home_only_cents === 0
            && ($homeOnly < 0) !== ($settled < 0)
            && abs($homeOnly) < abs($settled));
    }

    /**
     * Which of these customers or vendors had an invoice or bill still to settle
     * at the end of the day, though their balance was zero: they had credit
     * waiting to be applied to it, and applying one to the other, or to
     * something else, books the exchange difference. Until then it is an
     * estimate.
     *
     * A document's status is today's, so one that is settled now counts too if
     * that came later: a payment dated after the day, or a balance closed
     * against the ledger after it ("Close settled balance"), which has no date
     * of its own but the audit trail's. One voided later is found in the ledger
     * ({@see contactsWithLaterReversals()}).
     *
     * @param  array<int, int|string>  $contactIds
     * @return list<int>
     */
    private function contactsOwingAsOf(Account $account, array $contactIds, CarbonImmutable $asOf): array
    {
        $through = $asOf->toDateString();
        $receivable = $this->subtype($account) === AccountSubtype::AccountsReceivable;

        [$documents, $date, $open, $paid] = $receivable
            ? [Invoice::query(), 'invoice_date', [InvoiceStatus::Posted->value, InvoiceStatus::Partial->value], InvoiceStatus::Paid->value]
            : [Bill::query(), 'bill_date', [BillStatus::Posted->value, BillStatus::Partial->value], BillStatus::Paid->value];

        $paidLater = $receivable
            ? DB::table('receipt_applications as a')
                ->join('customer_receipts as p', 'p.id', '=', 'a.customer_receipt_id')
                ->where('p.status', ReceiptStatus::Posted->value)
                ->where('p.receipt_date', '>', $through)
                ->select('a.invoice_id')
            : DB::table('bill_payment_applications as a')
                ->join('bill_payments as p', 'p.id', '=', 'a.bill_payment_id')
                ->where('p.status', BillPaymentStatus::Posted->value)
                ->where('p.payment_date', '>', $through)
                ->select('a.bill_id');

        // Recorded in UTC; the day ends at midnight where the organization is.
        $dayAfter = CarbonImmutable::parse($through, $account->company->timezone ?: 'UTC')->addDay()->utc();
        $closedLater = DB::table('accounting_audit_logs')
            ->where('company_id', $account->company_id)
            ->where('recorded_at', '>=', $dayAfter->toDateTimeString())
            ->where('action', $receivable ? AuditAction::InvoiceReconciled->value : AuditAction::BillReconciled->value)
            ->where('auditable_type', $documents->getModel()->getMorphClass())
            ->select('auditable_id');

        return $documents->withoutGlobalScope(CompanyScope::class)
            ->where('company_id', $account->company_id)
            ->whereIntegerInRaw('contact_id', $contactIds)
            ->where($date, '<=', $through)
            ->where(fn (Builder $query) => $query
                ->whereIn('status', $open)
                ->orWhere(fn (Builder $query) => $query->where('status', $paid)->where(fn (Builder $query) => $query
                    ->whereIn('id', $paidLater->where('p.company_id', $account->company_id)->whereNull('p.deleted_at'))
                    ->orWhereIn('id', $closedLater))))
            ->distinct()
            ->pluck('contact_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * Which customers or vendors had an entry on the account by the day that was
     * voided or reversed after it, whatever posted it. The reversal brings the
     * entry back at its own rate, so a zero balance was not the end of it. Lines
     * with no contact count as contact 0.
     *
     * @return list<int>
     */
    private function contactsWithLaterReversals(Account $account, CarbonImmutable $asOf): array
    {
        return array_values(DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->join('journal_entries as reversal', 'reversal.id', '=', 'je.reversed_by_entry_id')
            ->where('jl.account_id', $account->id)
            ->where('jl.is_posted', true)
            ->where('jl.entry_date', '<=', $asOf->toDateString())
            ->where('reversal.is_posted', true)
            ->where('reversal.entry_date', '>', $asOf->toDateString())
            ->distinct()
            ->pluck('jl.contact_id')
            ->map(fn ($id): int => (int) $id)
            ->all());
    }

    private function isControlAccount(Account $account): bool
    {
        return in_array($this->subtype($account), [AccountSubtype::AccountsReceivable, AccountSubtype::AccountsPayable], true);
    }

    private function subtype(Account $account): AccountSubtype
    {
        return $account->getAttribute('subtype');
    }

    /**
     * Bring the cached balance of each customer and vendor just cleared up to date.
     *
     * @param  list<array{account: Account, contact_id: ?int, home: int}>  $settled
     */
    private function recomputeContacts(array $settled): void
    {
        foreach ($settled as $left) {
            $contact = $left['contact_id'] === null ? null : Contact::withoutGlobalScopes()->find($left['contact_id']);

            $this->subtype($left['account']) === AccountSubtype::AccountsReceivable
                ? $contact?->recomputeArBalance()
                : $contact?->recomputeApBalance();
        }
    }
}
