<?php

namespace App\Services;

use App\Enums\Activity;
use App\Enums\BillType;
use App\Enums\Country;
use App\Enums\Section;
use App\Models\Account;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\Cheque;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\CustomerReceipt;
use App\Models\Deposit;
use App\Models\Estimate;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\JournalEntry;
use App\Models\PayrollCheque;
use App\Models\PayRun;
use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Models\SalesReceipt;
use App\Models\TaxReturn;
use App\Models\Transfer;
use App\Models\User;
use App\Models\VendorCredit;
use App\Support\Access\PayrollDetail;
use App\Support\Access\RouteGate;
use App\Support\Contacts\ContactLinkResolver;
use App\Support\GlobalSearchResult;
use App\Support\GlobalSearchResults;
use App\Support\Search\DocumentSearchFields;
use App\Support\Search\SearchFields;
use App\Support\Search\SearchTerms;
use App\Support\Search\StatusBadge;
use BackedEnum;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class GlobalSearch
{
    private const int LIMIT_PER_GROUP = 5;

    private const int BEST_MATCH_LIMIT = 3;

    /**
     * The searcher whose section access filters the results; null runs unfiltered
     * (a system context such as a test calling the service directly).
     */
    private ?User $viewer = null;

    /** @var array<string, bool> section value => reachable, for the current search */
    private array $reachable = [];

    /**
     * Run the search across every supported model and return results grouped by type.
     * Queries are auto-scoped to the current company by CompanyScope.
     *
     * Each group is returned only when the searcher can open the section its
     * results link into — the same sections EnsureSectionAccess checks for those
     * pages — so search never shows a record whose page would refuse them.
     *
     * @return array<string, Collection<int, GlobalSearchResult>>
     */
    public function search(string $term, ?User $viewer = null): array
    {
        return array_map(
            fn (Collection $rows): Collection => $rows->take(self::LIMIT_PER_GROUP)->values(),
            $this->run(SearchTerms::parse($term), $viewer),
        );
    }

    /**
     * The search as the search box shows it: up to three best matches first
     * (the one document whose number is the search, or the documents for the
     * exact amount searched), then each group without those rows, with a
     * "View all" link to its list page when it has more than it shows.
     */
    public function lookup(string $term, ?User $viewer = null): GlobalSearchResults
    {
        $terms = SearchTerms::parse($term);
        $raw = $this->run($terms, $viewer);

        if ($raw === []) {
            return GlobalSearchResults::empty();
        }

        $best = $this->bestMatches($terms, $raw);
        $bestUrls = $best->where('type', '!=', 'contact')->pluck('url')->flip();

        // A lifted row leaves its group. Documents go by URL, as they always
        // have; contacts by the row itself, because every contact a viewer
        // can't open the statement of links to the same list page.
        $lifted = fn (GlobalSearchResult $row): bool => $row->type === 'contact'
            ? $best->contains(fn (GlobalSearchResult $match): bool => $match === $row)
            : $bestUrls->has($row->url);

        $groups = [];
        $viewAll = [];

        foreach ($raw as $key => $rows) {
            $rest = $rows->reject($lifted)->values();
            $groups[$key] = $rest->take(self::LIMIT_PER_GROUP)->values();

            // The raw rows say whether there are more than a group shows (a
            // lifted best match can hide that from $rest).
            if ($rows->count() > self::LIMIT_PER_GROUP && ($route = $this->listRoute($key)) !== null) {
                // Every year, whichever one the list was last narrowed to.
                $viewAll[$key] = route($route, ['q' => $terms->raw, 'fy' => 'all']);
            }
        }

        return new GlobalSearchResults($best, $groups, $viewAll);
    }

    /**
     * Each open group's rows: one more than a group shows, so lookup() can
     * tell when a group has more.
     *
     * @return array<string, Collection<int, GlobalSearchResult>>
     */
    private function run(SearchTerms $terms, ?User $viewer): array
    {
        if (mb_strlen($terms->raw) < 2) {
            return [];
        }

        $user = Auth::user();
        $this->viewer = $viewer ?? ($user instanceof User ? $user : null);
        $this->reachable = [];

        $groups = $this->groups($terms);

        $open = array_filter($groups, fn (array $group): bool => $this->opens($group['gates']));

        $results = [];

        foreach ($open as $key => $group) {
            $results[$key] = $key === 'journal_entries'
                ? $this->journalEntries($terms, $this->coveredSources(array_keys($open)))
                : ($group['query'])();
        }

        return $results;
    }

    /**
     * Every group, in the order the search box lists them. A group shows only
     * when the searcher could open the page its results link to (RouteGate:
     * the same checks the request makes); `sources` are the journal-entry
     * source types its rows stand for.
     *
     * @return array<string, array{gates: list<string|Section>, query: Closure(): Collection<int, GlobalSearchResult>, sources?: list<class-string>}>
     */
    private function groups(SearchTerms $terms): array
    {
        return [
            'invoices' => ['gates' => ['invoices.show'], 'query' => fn () => $this->invoices($terms), 'sources' => [Invoice::class]],
            'sales_receipts' => ['gates' => ['sales-receipts.show'], 'query' => fn () => $this->salesReceipts($terms), 'sources' => [SalesReceipt::class]],
            'credit_memos' => ['gates' => ['credit-memos.show'], 'query' => fn () => $this->creditMemos($terms), 'sources' => [CreditMemo::class]],
            'receipts' => ['gates' => ['receipts.show'], 'query' => fn () => $this->receipts($terms), 'sources' => [CustomerReceipt::class]],
            'estimates' => ['gates' => ['estimates.show'], 'query' => fn () => $this->estimates($terms)],
            'sales_orders' => ['gates' => ['sales-orders.show'], 'query' => fn () => $this->salesOrders($terms)],
            'bills' => ['gates' => ['bills.show', 'reimbursements.show'], 'query' => fn () => $this->bills($terms), 'sources' => [Bill::class]],
            'bill_payments' => ['gates' => ['bill-payments.show'], 'query' => fn () => $this->billPayments($terms), 'sources' => [BillPayment::class]],
            'expenses' => ['gates' => ['expenses.show'], 'query' => fn () => $this->expenses($terms), 'sources' => [Expense::class]],
            'cheques' => ['gates' => ['cheques.show'], 'query' => fn () => $this->cheques($terms), 'sources' => [Cheque::class]],
            'payroll_cheques' => ['gates' => ['pay-runs.show'], 'query' => fn () => $this->payrollCheques($terms), 'sources' => [PayrollCheque::class]],
            'vendor_credits' => ['gates' => ['vendor-credits.show'], 'query' => fn () => $this->vendorCredits($terms), 'sources' => [VendorCredit::class]],
            'purchase_orders' => ['gates' => ['purchase-orders.show'], 'query' => fn () => $this->purchaseOrders($terms)],
            'deposits' => ['gates' => ['deposits.show'], 'query' => fn () => $this->deposits($terms), 'sources' => [Deposit::class]],
            'transfers' => ['gates' => ['transfers.show'], 'query' => fn () => $this->transfers($terms), 'sources' => [Transfer::class]],
            'journal_entries' => ['gates' => ['journal.show'], 'query' => fn () => collect()],
            'contacts' => ['gates' => [Section::Customers, Section::Vendors, Section::Employees, Section::Lists], 'query' => fn () => $this->contacts($terms)],
            'accounts' => ['gates' => ['accounts.index', 'reports.general-ledger'], 'query' => fn () => $this->accounts($terms)],
            'items' => ['gates' => ['lists.items'], 'query' => fn () => $this->items($terms)],
            'tax_returns' => ['gates' => ['tax-returns.show'], 'query' => fn () => $this->taxReturns($terms), 'sources' => [TaxReturn::class]],
        ];
    }

    /**
     * @param  list<string|Section>  $gates
     */
    private function opens(array $gates): bool
    {
        foreach ($gates as $gate) {
            if ($gate instanceof Section ? $this->reaches($gate) : $this->reachesRoute($gate)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The source types of journal entries that a document row in this search
     * already stands for: the groups the searcher can open.
     *
     * @param  list<string>  $openGroups
     * @return list<class-string>
     */
    private function coveredSources(array $openGroups): array
    {
        $groups = $this->groups(SearchTerms::parse(''));

        return array_merge(...array_map(
            fn (string $key): array => $groups[$key]['sources'] ?? [],
            $openGroups,
        ));
    }

    /**
     * The list page a group's "View all" opens, filtered by `?q=`, when the
     * searcher can open it and it searches the same way.
     */
    private function listRoute(string $group): ?string
    {
        $candidates = match ($group) {
            'invoices' => ['invoices.index'],
            'sales_receipts' => ['sales-receipts.index'],
            'credit_memos' => ['credit-memos.index'],
            'receipts' => ['receipts.index'],
            'estimates' => ['estimates.index'],
            'sales_orders' => ['sales-orders.index'],
            'bills' => ['bills.index', 'reimbursements.index'],
            'bill_payments' => ['bill-payments.index'],
            'expenses' => ['expenses.index'],
            'cheques', 'payroll_cheques' => ['cheques.index'],
            'vendor_credits' => ['vendor-credits.index'],
            'purchase_orders' => ['purchase-orders.index'],
            'deposits' => ['deposits.index'],
            'transfers' => ['transfers.index'],
            'journal_entries' => ['journal.index'],
            'tax_returns' => ['tax-returns.index'],
            default => [],
        };

        foreach ($candidates as $route) {
            if ($this->reachesRoute($route)) {
                return $route;
            }
        }

        return null;
    }

    /**
     * Rows to lift to the top: the one document whose number is exactly the
     * search (a number shared by several, like "DD", lifts none), or up to
     * three documents for an exact amount ("4405.44").
     *
     * Contacts whose account number is exactly the search join those rows
     * while the three places allow. They never compete with a document for
     * its place: customer 1042 does not stop cheque 1042 being the best match.
     *
     * @param  array<string, Collection<int, GlobalSearchResult>>  $groups
     * @return Collection<int, GlobalSearchResult>
     */
    private function bestMatches(SearchTerms $terms, array $groups): Collection
    {
        $all = collect($groups)->flatten(1);
        $needle = mb_strtolower($terms->raw);

        [$contacts, $numbered] = $all
            ->filter(fn (GlobalSearchResult $row): bool => $row->number !== null && mb_strtolower($row->number) === $needle)
            ->partition(fn (GlobalSearchResult $row): bool => $row->type === 'contact');

        $best = $numbered->count() === 1 ? $numbered->values() : $this->exactAmountMatches($terms, $all);

        if ($contacts->isNotEmpty() && $best->count() + $contacts->count() <= self::BEST_MATCH_LIMIT) {
            $best = $best->concat($contacts)->values();
        }

        return $best;
    }

    /**
     * Up to three documents for the exact amount searched; more than three
     * lifts none.
     *
     * @param  Collection<int, GlobalSearchResult>  $all
     * @return Collection<int, GlobalSearchResult>
     */
    private function exactAmountMatches(SearchTerms $terms, Collection $all): Collection
    {
        $cents = $terms->exactAmountCents();

        if ($cents === null) {
            return collect();
        }

        $byAmount = $all->filter(fn (GlobalSearchResult $row): bool => $row->type !== 'account'
            && $row->amountCents !== null && abs($row->amountCents) === $cents);

        return $byAmount->count() <= self::BEST_MATCH_LIMIT ? $byAmount->values() : collect();
    }

    /**
     * Whether the searcher can open any of the given sections here: the section
     * is enabled for the company (site-admin kill switch) and the searcher holds
     * it — the same pair EnsureSectionEnabled and EnsureSectionAccess check.
     */
    private function reaches(Section $section): bool
    {
        if ($this->viewer === null) {
            return true;
        }

        $company = $this->company();

        return $this->reachable[$section->value] ??= $company->sectionEnabled($section)
            && $this->viewer->canAccessSection($company, $section);
    }

    /**
     * Whether the searcher could open the route here ({@see RouteGate}).
     */
    private function reachesRoute(string $routeName): bool
    {
        if ($this->viewer === null) {
            return true;
        }

        return $this->reachable['route:'.$routeName] ??= RouteGate::reaches($routeName, $this->company(), $this->viewer);
    }

    private function seesPayrollDetail(): bool
    {
        return $this->viewer === null || $this->viewer->permissions($this->company())->seesPayrollDetail();
    }

    /**
     * Matching rows of one document type, newest first, one more than a group
     * shows.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Collection<int, TModel>
     */
    private function find(Builder $query, SearchTerms $terms, SearchFields $fields, string $dateColumn): Collection
    {
        return $terms->apply($query, $fields)
            ->orderByDesc($dateColumn)
            ->orderByDesc('id')
            ->limit(self::LIMIT_PER_GROUP + 1)
            ->get();
    }

    /**
     * A document row: number · date on the first line, who · context on the
     * second, status and amount at the right.
     */
    private function document(
        string $type,
        string $typeLabel,
        ?string $number,
        ?string $who,
        BackedEnum|string|null $status,
        ?int $amountCents,
        CarbonInterface|string|null $date,
        string $url,
        ?string ...$context,
    ): GlobalSearchResult {
        [$statusLabel, $statusColor] = $status === null ? [null, null] : StatusBadge::for($status);
        $number = $number === null || trim($number) === '' ? null : $number;

        return new GlobalSearchResult(
            type: $type,
            label: $number ?? $typeLabel,
            secondary: $who,
            meta: $statusLabel,
            amountCents: $amountCents,
            url: $url,
            date: $this->dateString($date),
            context: $this->context(...$context),
            metaColor: $statusColor,
            typeLabel: $typeLabel,
            number: $number,
        );
    }

    /**
     * A date column as Y-m-d: the casts give a Carbon date, a raw value a string.
     */
    private function dateString(CarbonInterface|string|null $date): ?string
    {
        if ($date === null || $date === '') {
            return null;
        }

        return $date instanceof CarbonInterface ? $date->toDateString() : substr($date, 0, 10);
    }

    private function context(?string ...$parts): ?string
    {
        $parts = array_values(array_filter(
            array_map(fn (?string $part): ?string => $part === null ? null : Str::limit(trim($part), 80), $parts),
            fn (?string $part): bool => $part !== null && $part !== '',
        ));

        return $parts === [] ? null : implode(' · ', $parts);
    }

    private function accountName(?Account $account): ?string
    {
        return $account?->displayName();
    }

    /** "Check" in a US organization, "Cheque" elsewhere. */
    private function chequeWord(): string
    {
        return self::usesChecks() ? __('Check') : __('Cheque');
    }

    private function payrollChequeWord(): string
    {
        return self::usesChecks() ? __('Payroll check') : __('Payroll cheque');
    }

    private static function usesChecks(): bool
    {
        return app()->bound('current_company')
            && app('current_company')->jurisdiction === Country::UnitedStates;
    }

    /**
     * @return Collection<int, GlobalSearchResult>
     */
    private function invoices(SearchTerms $terms): Collection
    {
        return $this->find(Invoice::query()->with('contact:id,display_name'), $terms, DocumentSearchFields::invoices(), 'invoice_date')
            ->map(fn (Invoice $i) => $this->document(
                'invoice', __('Invoice'), $i->invoice_no, $i->contact?->display_name, $i->status,
                (int) $i->total_cents, $i->invoice_date, route('invoices.show', ['invoice' => $i->id]),
                $i->due_date ? __('Due :date', ['date' => $i->due_date->toDateString()]) : null, $i->memo,
            ));
    }

    /**
     * @return Collection<int, GlobalSearchResult>
     */
    private function salesReceipts(SearchTerms $terms): Collection
    {
        return $this->find(SalesReceipt::query()->with('contact:id,display_name', 'depositToAccount:id,name'), $terms, DocumentSearchFields::salesReceipts(), 'receipt_date')
            ->map(fn (SalesReceipt $r) => $this->document(
                'sales_receipt', __('Sales receipt'), $r->sales_receipt_no, $r->contact?->display_name, $r->status,
                (int) $r->total_cents, $r->receipt_date, route('sales-receipts.show', ['receipt' => $r->id]),
                $this->accountName($r->depositToAccount), $r->memo,
            ));
    }

    /**
     * @return Collection<int, GlobalSearchResult>
     */
    private function creditMemos(SearchTerms $terms): Collection
    {
        return $this->find(CreditMemo::query()->with('contact:id,display_name'), $terms, DocumentSearchFields::creditMemos(), 'credit_memo_date')
            ->map(fn (CreditMemo $m) => $this->document(
                'credit_memo', __('Credit memo'), $m->credit_memo_no, $m->contact?->display_name, $m->status,
                (int) $m->total_cents, $m->credit_memo_date, route('credit-memos.show', ['credit_memo' => $m->id]),
                $m->memo,
            ));
    }

    /**
     * @return Collection<int, GlobalSearchResult>
     */
    private function receipts(SearchTerms $terms): Collection
    {
        return $this->find(CustomerReceipt::query()->with('contact:id,display_name', 'depositToAccount:id,name'), $terms, DocumentSearchFields::receipts(), 'receipt_date')
            ->map(fn (CustomerReceipt $r) => $this->document(
                'receipt', __('Receipt'), $r->receipt_no, $r->contact?->display_name, $r->status,
                (int) $r->amount_cents, $r->receipt_date, route('receipts.show', ['receipt' => $r->id]),
                $this->accountName($r->depositToAccount), $r->reference, $r->memo,
            ));
    }

    /**
     * @return Collection<int, GlobalSearchResult>
     */
    private function estimates(SearchTerms $terms): Collection
    {
        return $this->find(Estimate::query()->with('contact:id,display_name'), $terms, DocumentSearchFields::estimates(), 'estimate_date')
            ->map(fn (Estimate $e) => $this->document(
                'estimate', __('Estimate'), $e->estimate_no, $e->contact?->display_name, $e->status,
                (int) $e->total_cents, $e->estimate_date, route('estimates.show', ['estimate' => $e->id]),
                $e->memo,
            ));
    }

    /**
     * @return Collection<int, GlobalSearchResult>
     */
    private function salesOrders(SearchTerms $terms): Collection
    {
        return $this->find(SalesOrder::query()->with('contact:id,display_name'), $terms, DocumentSearchFields::salesOrders(), 'order_date')
            ->map(fn (SalesOrder $o) => $this->document(
                'sales_order', __('Sales order'), $o->order_no, $o->contact?->display_name, $o->status,
                (int) $o->total_cents, $o->order_date, route('sales-orders.show', ['salesOrder' => $o->id]),
                $o->memo,
            ));
    }

    /**
     * @return Collection<int, GlobalSearchResult>
     */
    private function bills(SearchTerms $terms): Collection
    {
        // Vendor bills open under Vendors, reimbursements under Employees: show
        // only the kinds whose page the searcher can open.
        $types = array_values(array_filter([
            $this->reachesRoute('bills.show') ? BillType::Vendor : null,
            $this->reachesRoute('reimbursements.show') ? BillType::Reimbursement : null,
        ]));

        return $this->find(Bill::query()->with('contact:id,display_name')->whereIn('bill_type', $types), $terms, DocumentSearchFields::bills(), 'bill_date')
            ->map(function (Bill $b) {
                // The cast enum (bill_type is a BillType at runtime).
                $reimbursement = $b->getAttribute('bill_type') === BillType::Reimbursement;

                return $this->document(
                    'bill', $reimbursement ? __('Reimbursement') : __('Bill'), $b->bill_no, $b->contact?->display_name, $b->status,
                    (int) $b->total_cents, $b->bill_date,
                    $reimbursement
                        ? route('reimbursements.show', ['bill' => $b->id])
                        : route('bills.show', ['bill' => $b->id]),
                    $b->vendor_reference ? __('Ref :reference', ['reference' => $b->vendor_reference]) : null, $b->memo,
                );
            });
    }

    /**
     * @return Collection<int, GlobalSearchResult>
     */
    private function billPayments(SearchTerms $terms): Collection
    {
        return $this->find(BillPayment::query()->with('contact:id,display_name', 'paidFromAccount:id,name'), $terms, DocumentSearchFields::billPayments(), 'payment_date')
            ->map(fn (BillPayment $p) => $this->document(
                'bill_payment', __('Bill payment'), $p->payment_no, $p->contact?->display_name, $p->status,
                (int) $p->amount_cents, $p->payment_date, route('bill-payments.show', ['payment' => $p->id]),
                $this->accountName($p->paidFromAccount), $p->reference, $p->memo,
            ));
    }

    /**
     * @return Collection<int, GlobalSearchResult>
     */
    private function expenses(SearchTerms $terms): Collection
    {
        return $this->find(Expense::query()->with('paymentAccount:id,name'), $terms, DocumentSearchFields::expenses(), 'expense_date')
            ->map(fn (Expense $e) => $this->document(
                'expense', __('Expense'), $e->reference, $e->payee_name, $e->status,
                (int) $e->amount_cents, $e->expense_date, route('expenses.show', ['expense' => $e->id]),
                $this->accountName($e->paymentAccount), $e->memo,
            ));
    }

    /**
     * @return Collection<int, GlobalSearchResult>
     */
    private function cheques(SearchTerms $terms): Collection
    {
        return $this->find(Cheque::query()->with('bankAccount:id,name'), $terms, DocumentSearchFields::cheques(), 'cheque_date')
            ->map(fn (Cheque $c) => $this->document(
                'cheque', $this->chequeWord(), $c->cheque_no, $c->payee_name, $c->status,
                (int) $c->amount_cents, $c->cheque_date, route('cheques.show', ['cheque' => $c->id]),
                $this->accountName($c->bankAccount), $c->memo,
            ));
    }

    /**
     * Payroll cheques name the employee and their net pay: they show only to
     * a searcher who can open pay runs and see payroll detail (PayrollDetail),
     * and open their pay run, as on the cheque list.
     *
     * @return Collection<int, GlobalSearchResult>
     */
    private function payrollCheques(SearchTerms $terms): Collection
    {
        if (! $this->seesPayrollDetail()) {
            return collect();
        }

        return $this->find(PayrollCheque::query()->with('bankAccount:id,name', 'payRun:id,run_no'), $terms, DocumentSearchFields::payrollCheques(), 'cheque_date')
            ->map(fn (PayrollCheque $c) => $this->document(
                'payroll_cheque', $this->payrollChequeWord(), $c->cheque_no, $c->payee_name, $c->status,
                (int) $c->amount_cents, $c->cheque_date, route('pay-runs.show', ['payRun' => $c->pay_run_id]),
                $c->payRun ? __('Pay run :number', ['number' => $c->payRun->run_no]) : null, $this->accountName($c->bankAccount),
            ));
    }

    /**
     * @return Collection<int, GlobalSearchResult>
     */
    private function vendorCredits(SearchTerms $terms): Collection
    {
        return $this->find(VendorCredit::query()->with('contact:id,display_name'), $terms, DocumentSearchFields::vendorCredits(), 'vendor_credit_date')
            ->map(fn (VendorCredit $v) => $this->document(
                'vendor_credit', __('Vendor credit'), $v->vendor_credit_no, $v->contact?->display_name, $v->status,
                (int) $v->total_cents, $v->vendor_credit_date, route('vendor-credits.show', ['vendor_credit' => $v->id]),
                $v->memo,
            ));
    }

    /**
     * @return Collection<int, GlobalSearchResult>
     */
    private function purchaseOrders(SearchTerms $terms): Collection
    {
        return $this->find(PurchaseOrder::query()->with('contact:id,display_name'), $terms, DocumentSearchFields::purchaseOrders(), 'po_date')
            ->map(fn (PurchaseOrder $p) => $this->document(
                'purchase_order', __('Purchase order'), $p->po_no, $p->contact?->display_name, $p->status,
                (int) $p->total_cents, $p->po_date, route('purchase-orders.show', ['purchaseOrder' => $p->id]),
                $p->memo,
            ));
    }

    /**
     * @return Collection<int, GlobalSearchResult>
     */
    private function deposits(SearchTerms $terms): Collection
    {
        return $this->find(Deposit::query()->with('bankAccount:id,name'), $terms, DocumentSearchFields::deposits(), 'deposit_date')
            ->map(fn (Deposit $d) => $this->document(
                'deposit', __('Deposit'), $d->deposit_no, $this->accountName($d->bankAccount), $d->status,
                (int) $d->amount_cents, $d->deposit_date, route('deposits.show', ['deposit' => $d->id]),
                $d->memo,
            ));
    }

    /**
     * @return Collection<int, GlobalSearchResult>
     */
    private function transfers(SearchTerms $terms): Collection
    {
        return $this->find(Transfer::query()->with('fromAccount:id,name', 'toAccount:id,name'), $terms, DocumentSearchFields::transfers(), 'transfer_date')
            ->map(fn (Transfer $t) => $this->document(
                'transfer', __('Transfer'), $t->transfer_no,
                $this->context($this->accountName($t->fromAccount).' → '.$this->accountName($t->toAccount)),
                $t->status, (int) $t->from_amount_cents, $t->transfer_date, route('transfers.show', ['transfer' => $t->id]),
                $t->memo,
            ));
    }

    /**
     * Journal entries. An entry a document posted (a cheque's, an invoice's,
     * or the reversal of one) matches only on its entry number: for any other
     * word the document's own row stands for it. Manual entries match on
     * everything. Payroll entries (and their voids) carry employee names in
     * their memos: they show only to a searcher who can open pay runs
     * (PayrollDetail).
     *
     * @param  list<class-string>  $coveredSources
     * @return Collection<int, GlobalSearchResult>
     */
    private function journalEntries(SearchTerms $terms, array $coveredSources): Collection
    {
        $fields = DocumentSearchFields::journalEntries();

        if ($coveredSources !== []) {
            $fields = $fields->withDetailScope(fn (Builder $q) => $q
                ->where(fn (Builder $w) => $w
                    ->whereNull('journal_entries.source_type')
                    ->orWhereNotIn('journal_entries.source_type', $coveredSources))
                ->where(fn (Builder $w) => $w
                    ->whereNull('journal_entries.reverses_entry_id')
                    ->orWhereNotIn('journal_entries.reverses_entry_id', JournalEntry::query()->select('id')->whereIn('source_type', $coveredSources))));
        }

        $query = JournalEntry::query()
            ->with('source')
            ->withSum('lines as search_total_cents', 'debit_cents')
            ->when(! $this->seesPayrollDetail(), fn (Builder $q) => PayrollDetail::withoutPayroll($q));

        return $this->find($query, $terms, $fields, 'entry_date')
            ->map(fn (JournalEntry $e) => new GlobalSearchResult(
                type: 'journal_entry',
                label: $e->entry_no,
                secondary: $e->memo,
                meta: $e->isPosted() ? __('Posted') : __('Draft'),
                amountCents: (int) $e->getAttribute('search_total_cents'),
                url: route('journal.show', ['entry' => $e->id]),
                date: $this->dateString($e->entry_date),
                context: $this->entrySource($e),
                metaColor: $e->isPosted() ? 'green' : 'amber',
                typeLabel: __('Journal entry'),
                number: $e->entry_no,
            ));
    }

    /**
     * "from Cheque 1042" for an entry a document posted.
     */
    private function entrySource(JournalEntry $entry): ?string
    {
        $source = $entry->source;

        if ($source === null) {
            return null;
        }

        [$label, $numberColumn] = match ($source::class) {
            Invoice::class => [__('Invoice'), 'invoice_no'],
            SalesReceipt::class => [__('Sales receipt'), 'sales_receipt_no'],
            CreditMemo::class => [__('Credit memo'), 'credit_memo_no'],
            CustomerReceipt::class => [__('Receipt'), 'receipt_no'],
            Bill::class => [__('Bill'), 'bill_no'],
            BillPayment::class => [__('Bill payment'), 'payment_no'],
            Expense::class => [__('Expense'), 'reference'],
            Cheque::class => [$this->chequeWord(), 'cheque_no'],
            PayrollCheque::class => [$this->payrollChequeWord(), 'cheque_no'],
            PayRun::class => [__('Pay run'), 'run_no'],
            VendorCredit::class => [__('Vendor credit'), 'vendor_credit_no'],
            Deposit::class => [__('Deposit'), 'deposit_no'],
            Transfer::class => [__('Transfer'), 'transfer_no'],
            TaxReturn::class => [__('Tax return'), 'tax_return_no'],
            default => [null, null],
        };

        if ($label === null) {
            return null;
        }

        $document = trim($label.' '.(string) $source->getAttribute($numberColumn));

        return __('from :document', ['document' => $document]);
    }

    /**
     * @return Collection<int, GlobalSearchResult>
     */
    private function taxReturns(SearchTerms $terms): Collection
    {
        return $this->find(TaxReturn::query()->with('taxAgency:id,name'), $terms, DocumentSearchFields::taxReturns(), 'period_end')
            ->map(fn (TaxReturn $r) => $this->document(
                'tax_return', __('Tax return'), $r->tax_return_no, $r->taxAgency?->name, $r->status,
                (int) $r->net_cents, $r->period_end, route('tax-returns.show', ['tax_return' => $r->id]),
                $r->period_start && $r->period_end
                    ? $this->dateString($r->period_start).' – '.$this->dateString($r->period_end)
                    : null,
                $r->filing_reference,
            ));
    }

    /**
     * @return Collection<int, GlobalSearchResult>
     */
    private function contacts(SearchTerms $terms): Collection
    {
        // Role label and destination come from the one resolver every contact
        // link shares (statement for customers/vendors, employee editor, or
        // the all-time Transactions report for other names). A contact is
        // listed when the searcher can open a section that owns one of its
        // roles; its link falls back to that section's list when the viewer
        // can't reach the contact's usual page.
        $links = app(ContactLinkResolver::class);
        $company = $this->company();

        $roles = array_filter([
            'is_customer' => $this->reaches(Section::Customers) ? 'customers.index' : null,
            'is_vendor' => $this->reaches(Section::Vendors) ? 'vendors.index' : null,
            'is_employee' => $this->reaches(Section::Employees) ? 'employees.index' : null,
            'is_other_name' => $this->reaches(Section::Lists) ? 'lists.other-names' : null,
        ]);

        $listed = fn (): Builder => Contact::query()
            ->when(count($roles) < 4, fn (Builder $query) => $query->where(function (Builder $q) use ($roles): void {
                foreach (array_keys($roles) as $flag) {
                    $q->orWhere($flag, true);
                }
            }));

        // account_no is the contact's number: the organization's own reference
        // for a customer (its ID in an online store), or its account number
        // with a vendor. It is a field of the Customers and Vendors lists, so
        // it is matched, and shown, only on a contact the searcher could open
        // one of those lists for. Name, email and phone go by section, as before.
        $numberRoles = array_keys(array_filter([
            'is_customer' => $this->reachesRoute('customers.index'),
            'is_vendor' => $this->reachesRoute('vendors.index'),
        ]));

        $holdsNumberRole = function (Builder $query) use ($numberRoles): void {
            $query->where(function (Builder $any) use ($numberRoles): void {
                foreach ($numberRoles as $flag) {
                    $any->orWhere($flag, true);
                }
            });
        };

        $seesNumber = fn (Contact $contact): bool => $contact->account_no !== null
            && array_filter($numberRoles, fn (string $flag): bool => (bool) $contact->{$flag}) !== [];

        // The contact whose number is exactly the search comes first, whatever
        // its name: ten customers numbered 120 to 129 must not crowd customer
        // 12 out of the six rows read, or out of Best match.
        $exact = $numberRoles === [] ? new EloquentCollection : $listed()
            ->tap($holdsNumberRole)
            ->whereRaw('LOWER(account_no) = ?', [strtolower($terms->raw)])
            ->orderBy('display_name')
            ->limit(self::LIMIT_PER_GROUP + 1)
            ->get();

        $fields = new SearchFields(
            numbers: $numberRoles === [] ? [] : ['account_no'],
            text: ['display_name', 'company_name', 'email', 'phone'],
            numberScope: $holdsNumberRole,
        );

        $matching = $terms->apply($listed(), $fields)
            ->when($exact->isNotEmpty(), fn (Builder $query) => $query->whereKeyNot($exact->modelKeys()))
            ->orderBy('display_name')
            ->limit(self::LIMIT_PER_GROUP + 1)
            ->get();

        return $exact->concat($matching)
            ->take(self::LIMIT_PER_GROUP + 1)
            ->values()
            ->toBase()
            ->map(function (Contact $c) use ($links, $company, $roles, $seesNumber): GlobalSearchResult {
                $number = $seesNumber($c) ? (string) $c->account_no : null;

                return new GlobalSearchResult(
                    type: 'contact',
                    label: $c->display_name,
                    secondary: $c->company_name ?: $c->email,
                    meta: $links->roleLabel($c),
                    amountCents: null,
                    url: $this->contactUrl($c, $company, $links, $roles),
                    context: $this->context(
                        $number !== null ? __('Account no. :number', ['number' => $number]) : null,
                        $c->company_name ? $c->email : null,
                        $c->phone,
                    ),
                    typeLabel: __('Contact'),
                    number: $number,
                );
            });
    }

    /**
     * The contact's usual page when the searcher can open it (or when running
     * unfiltered), else the list page of the first role they can reach.
     *
     * @param  array<string, string>  $roles  role flag => list route the searcher can reach
     */
    private function contactUrl(Contact $contact, Company $company, ContactLinkResolver $links, array $roles): string
    {
        if ($this->viewer === null) {
            return $links->urlFor($contact, $company);
        }

        $url = $links->urlForViewer($contact, $company, $this->viewer);

        if ($url !== null) {
            return $url;
        }

        foreach ($roles as $flag => $route) {
            if ($contact->{$flag}) {
                return route($route);
            }
        }

        return $links->urlFor($contact, $company);
    }

    /**
     * The tenant every query above is scoped to — the same binding CompanyScope
     * reads, made explicit here because contact URLs name the company slug.
     */
    private function company(): Company
    {
        return app('current_company');
    }

    /**
     * @return Collection<int, GlobalSearchResult>
     */
    private function accounts(SearchTerms $terms): Collection
    {
        $toLedger = $this->reachesRoute('reports.general-ledger');
        $withBalance = $this->viewer === null || $this->viewer->permissions($this->company())->canViewBalances(Activity::Accounts);

        return $terms->apply(Account::query(), new SearchFields(numbers: ['code'], text: ['name']))
            ->orderBy('code')
            ->limit(self::LIMIT_PER_GROUP + 1)
            ->get()
            ->map(fn (Account $a) => new GlobalSearchResult(
                type: 'account',
                label: $a->code.' — '.$a->name,
                secondary: $a->type->value,
                meta: null,
                amountCents: $withBalance ? (int) $a->balance_cents : null,
                url: $toLedger
                    ? route('reports.general-ledger', ['account' => $a->id])
                    : route('accounts.index'),
                typeLabel: __('Account'),
                number: $a->code,
            ));
    }

    /**
     * @return Collection<int, GlobalSearchResult>
     */
    private function items(SearchTerms $terms): Collection
    {
        return $terms->apply(Item::query(), new SearchFields(numbers: ['sku'], text: ['name'], amounts: ['default_price_cents']))
            ->orderBy('name')
            ->limit(self::LIMIT_PER_GROUP + 1)
            ->get()
            ->map(fn (Item $i) => new GlobalSearchResult(
                type: 'item',
                label: $i->name,
                secondary: $i->sku,
                meta: null,
                amountCents: (int) $i->default_price_cents,
                url: route('lists.items'),
                typeLabel: __('Item'),
                number: $i->sku,
            ));
    }

    /**
     * Heading for a results group (the keys returned by search()).
     */
    public static function groupLabel(string $group): string
    {
        return match ($group) {
            'best_match' => __('Best match'),
            'invoices' => __('Invoices'),
            'sales_receipts' => __('Sales Receipts'),
            'credit_memos' => __('Credit Memos'),
            'receipts' => __('Receipts'),
            'estimates' => __('Estimates'),
            'sales_orders' => __('Sales Orders'),
            'bills' => __('Bills'),
            'bill_payments' => __('Bill Payments'),
            'expenses' => __('Expenses'),
            'cheques' => self::usesChecks() ? __('Checks') : __('Cheques'),
            'payroll_cheques' => self::usesChecks() ? __('Payroll Checks') : __('Payroll Cheques'),
            'vendor_credits' => __('Vendor Credits'),
            'purchase_orders' => __('Purchase Orders'),
            'deposits' => __('Deposits'),
            'transfers' => __('Transfers'),
            'journal_entries' => __('Journal Entries'),
            'contacts' => __('Contacts'),
            'accounts' => __('Accounts'),
            'items' => __('Items'),
            'tax_returns' => __('Tax Returns'),
            default => ucwords(str_replace('_', ' ', $group)),
        };
    }
}
