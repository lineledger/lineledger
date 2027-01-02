<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use App\Concerns\HasRowVersion;
use App\Concerns\RecordsApiTombstones;
use App\Enums\AccountRole;
use App\Enums\AccountSubtype;
use App\Enums\AccountType;
use App\Enums\CashFlowActivity;
use App\Enums\NormalBalance;
use App\Observers\AccountObserver;
use App\Support\Locales;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property NormalBalance $normal_balance
 */
#[Fillable([
    'company_id',
    'parent_id',
    'report_section_id',
    'cash_flow_activity',
    'code',
    'name',
    'type',
    'subtype',
    'gifi_code',
    'statutory_line',
    'statutory_label',
    'default_tax_code_id',
    'default_secondary_tax_code_id',
    'business_use_percent',
    'normal_balance',
    'currency_code',
    'is_system',
    'system_role',
    'is_active',
    'use_in_transfers',
    'use_for_expenses',
    'description',
    'balance_cents',
])]
#[ObservedBy(AccountObserver::class)]
class Account extends Model
{
    use BelongsToCompany, HasRowVersion, RecordsApiTombstones, SoftDeletes;

    /**
     * The Equity-subtype account that balances opening-balance entries. For-profit
     * charts name it "Opening Balance Equity"; non-profit charts use net-asset
     * terminology. The account is identified by name (no dedicated flag), so every
     * resolver must accept BOTH names — use {@see self::OPENING_BALANCE_NAMES}.
     */
    public const OPENING_BALANCE_EQUITY_NAME = 'Opening Balance Equity';

    public const OPENING_BALANCE_NET_ASSETS_NAME = 'Opening Balance Net Assets';

    /** @var list<string> Either name the opening-balance balancing account may carry. */
    public const OPENING_BALANCE_NAMES = [
        self::OPENING_BALANCE_EQUITY_NAME,
        self::OPENING_BALANCE_NET_ASSETS_NAME,
    ];

    /**
     * The opening-balance balancing account name for a company, by org type:
     * "Opening Balance Net Assets" for non-profits, otherwise the equity name.
     */
    public static function openingBalanceNameFor(Company $company): string
    {
        return $company->organization_type?->isNonProfit()
            ? self::OPENING_BALANCE_NET_ASSETS_NAME
            : self::OPENING_BALANCE_EQUITY_NAME;
    }

    /**
     * The stored name for display. Seeded names are stored in English so
     * lookups stay stable; the UI translates them (a renamed one passes through).
     */
    public function displayName(): string
    {
        return Locales::name($this->name);
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * @return HasMany<Account, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /**
     * @return HasMany<JournalLine, $this>
     */
    public function journalLines(): HasMany
    {
        return $this->hasMany(JournalLine::class);
    }

    /**
     * @return BelongsTo<ReportSection, $this>
     */
    public function reportSection(): BelongsTo
    {
        return $this->belongsTo(ReportSection::class);
    }

    /**
     * @return BelongsTo<TaxCode, $this>
     */
    public function defaultTaxCode(): BelongsTo
    {
        return $this->belongsTo(TaxCode::class, 'default_tax_code_id');
    }

    /**
     * The second default tax (e.g. QST alongside GST); never set without a first.
     *
     * @return BelongsTo<TaxCode, $this>
     */
    public function defaultSecondaryTaxCode(): BelongsTo
    {
        return $this->belongsTo(TaxCode::class, 'default_secondary_tax_code_id');
    }

    public function isLeaf(): bool
    {
        return ! $this->children()->exists();
    }

    /**
     * Restrict to accounts that can back an item's default account or a
     * sales line (invoice / credit memo). Any asset, liability, income, or
     * expense account qualifies, except the AR/AP control accounts and
     * Undeposited Funds — posting line items directly to those double-counts
     * and breaks the GL-driven AR reports.
     *
     * @param  Builder<Account>  $query
     * @return Builder<Account>
     */
    /**
     * The system control account employee reimbursements settle against. Seeded
     * with the employees feature, so it may be absent — callers must handle null.
     * Found by its role: people may rename and renumber a system account.
     *
     * @param  Builder<Account>  $query
     * @return Builder<Account>
     */
    public function scopeEmployeeReimbursementsPayable(Builder $query): Builder
    {
        return $query
            ->where('is_system', true)
            ->where('subtype', AccountRole::EmployeeReimbursements->subtype()->value)
            ->where('system_role', AccountRole::EmployeeReimbursements->value);
    }

    /**
     * Accounts a pay-now expense can be paid from: every bank and credit-card
     * account, plus any the user has switched on with "Use to pay expenses" (a
     * Shareholder Loan when an owner pays personally, or petty cash). The subtype
     * and is_system checks repeat what SaveAccount enforces, so a flag left on
     * an account later retyped or seeded as a system account is ignored.
     *
     * The Expense form, inbox review and the MCP expense tool all answer "what
     * can pay for this?" with this scope, so they cannot disagree.
     *
     * @param  Builder<Account>  $query
     * @return Builder<Account>
     */
    public function scopeExpensePaymentSources(Builder $query): Builder
    {
        $optInSubtypes = collect(AccountSubtype::cases())
            ->filter(fn (AccountSubtype $subtype) => $subtype->canOptIntoExpensePayments())
            ->map(fn (AccountSubtype $subtype) => $subtype->value)
            ->values()
            ->all();

        return $query->where(function (Builder $q) use ($optInSubtypes) {
            $q->whereIn('subtype', [AccountSubtype::Bank->value, AccountSubtype::CreditCard->value])
                ->orWhere(function (Builder $optedIn) use ($optInSubtypes) {
                    $optedIn
                        ->where('use_for_expenses', true)
                        ->whereIn('subtype', $optInSubtypes)
                        ->where('is_system', false);
                });
        });
    }

    /**
     * Accounts a transfer can move money between: every bank and credit-card
     * account, plus any the user has switched on with "Include in transfers" (a
     * line of credit, say). AR and AP stay out even when flagged: a transfer has no
     * contact, and a control-account line without one breaks the GL-driven reports.
     *
     * @param  Builder<Account>  $query
     * @return Builder<Account>
     */
    public function scopeTransferAccounts(Builder $query): Builder
    {
        return $query->where(function (Builder $q) {
            $q->whereIn('subtype', [AccountSubtype::Bank->value, AccountSubtype::CreditCard->value])
                ->orWhere(function (Builder $optedIn) {
                    $optedIn
                        ->where('use_in_transfers', true)
                        ->whereNotIn('subtype', [AccountSubtype::AccountsReceivable->value, AccountSubtype::AccountsPayable->value]);
                });
        });
    }

    /**
     * Accounts a bill can be paid from: the ones that can pay an expense. An owner who
     * pays a bill personally is owed for it just as for an expense. The bill payment
     * form, Pay bills and the API share this. Statement lines and QuickBooks imports
     * write through the Action and can use others.
     *
     * @param  Builder<Account>  $query
     * @return Builder<Account>
     */
    public function scopeBillPaymentSources(Builder $query): Builder
    {
        return $this->scopeExpensePaymentSources($query);
    }

    /**
     * Accounts a customer's money can land in: a bank or Undeposited Funds. The receipt
     * and sales receipt forms and the API share this. Stripe receipts and QuickBooks
     * imports write through the Action and can use others, such as a clearing account.
     *
     * @param  Builder<Account>  $query
     * @return Builder<Account>
     */
    public function scopePaymentDepositAccounts(Builder $query): Builder
    {
        return $query->whereIn('subtype', [AccountSubtype::Bank->value, AccountSubtype::UndepositedFunds->value]);
    }

    /**
     * Accounts a bank statement line can be recorded against: any but the control
     * accounts (AR, AP, Undeposited Funds), where an amount with no invoice, bill or
     * payment behind it would break the subledger. Equity is in, unlike for a document's
     * line: an owner's contribution, a draw or a share issue reaches the books through
     * the bank. The import, For Review and bank rule pickers share this, and
     * StatementLineCategoryGuard checks by it.
     *
     * @param  Builder<Account>  $query
     * @return Builder<Account>
     */
    public function scopeStatementLineCategories(Builder $query): Builder
    {
        return $query->whereNotIn('subtype', [
            AccountSubtype::AccountsReceivable->value,
            AccountSubtype::AccountsPayable->value,
            AccountSubtype::UndepositedFunds->value,
        ]);
    }

    public function scopeSelectableForItemAccount(Builder $query): Builder
    {
        return $query
            ->whereIn('type', [
                AccountType::Asset->value,
                AccountType::Liability->value,
                AccountType::Income->value,
                AccountType::Expense->value,
            ])
            ->whereNotIn('subtype', [
                AccountSubtype::AccountsReceivable->value,
                AccountSubtype::AccountsPayable->value,
                AccountSubtype::UndepositedFunds->value,
            ]);
    }

    /**
     * Whether this account is denominated in a foreign (non-home) currency.
     * A null currency_code means the account is in the company home currency.
     */
    public function isForeignCurrency(): bool
    {
        return $this->currency_code !== null;
    }

    /**
     * The account's balance in its OWN (foreign) currency minor units, derived
     * from the foreign memo columns. Only meaningful for foreign accounts; home
     * accounts return 0 here (their balance lives in {@see balance_cents}).
     * Signed following the account's normal balance, matching recomputeBalance().
     */
    public function foreignBalanceCents(): int
    {
        $totals = $this->journalLines()
            ->where('is_posted', true)
            ->selectRaw('COALESCE(SUM(foreign_debit_cents), 0) as debits, COALESCE(SUM(foreign_credit_cents), 0) as credits')
            ->first();

        $debits = (int) ($totals->debits ?? 0);
        $credits = (int) ($totals->credits ?? 0);

        return $this->normal_balance === NormalBalance::Debit
            ? $debits - $credits
            : $credits - $debits;
    }

    /**
     * Recompute this account's cached balance from its posted journal lines.
     * Stored as a signed cents value following the account's normal balance:
     * positive = balance is on the natural side; negative = contra balance.
     */
    public function recomputeBalance(): int
    {
        $totals = $this->journalLines()
            ->where('is_posted', true)
            ->selectRaw('COALESCE(SUM(debit_cents), 0) as debits, COALESCE(SUM(credit_cents), 0) as credits')
            ->first();

        $debits = (int) ($totals->debits ?? 0);
        $credits = (int) ($totals->credits ?? 0);

        $balance = $this->normal_balance === NormalBalance::Debit
            ? $debits - $credits
            : $credits - $debits;

        $this->forceFill(['balance_cents' => $balance])->saveQuietly();

        return $balance;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => AccountType::class,
            'subtype' => AccountSubtype::class,
            'cash_flow_activity' => CashFlowActivity::class,
            'normal_balance' => NormalBalance::class,
            'is_system' => 'boolean',
            'system_role' => AccountRole::class,
            'is_active' => 'boolean',
            'use_in_transfers' => 'boolean',
            'use_for_expenses' => 'boolean',
            'balance_cents' => 'integer',
            'business_use_percent' => 'decimal:2',
        ];
    }

    /**
     * Cached balances, recomputed from the ledger, don't move row_version.
     *
     * @return list<string>
     */
    public function rowVersionIgnores(): array
    {
        return ['balance_cents'];
    }
}
