<?php

use Illuminate\Support\Str;
use Symfony\Component\Finder\Finder;
use Tests\Support\Security\UnlimitedQueries;

/*
 * Every figure a page, an export, the API or a job works out covers one
 * organization. CompanyScope sees to that for the models it is on, but the journal
 * and document lines have no company_id, and DB::table() has no scope at all: there
 * the query has to say whose rows it reads. UnlimitedQueries finds the ones that
 * don't, and describes what counts.
 *
 * When this fails on a new query, limit it: by company_id, by the record it is
 * about (where('invoice_id', $invoice->id)), or through a parent CompanyScope
 * covers (whereHas('journalEntry')). When it really is meant to read across
 * organizations, or is limited where this can't see it, add it below and say why.
 */

/** Work across organizations on purpose: commands, and the site admin's pages. */
const UNLIMITED_QUERY_GUARD_SKIPS = ['app/Console/', 'resources/views/pages/admin/'];

/** Reviewed queries: file, what it reads => how many there are, and why that's right. */
const UNLIMITED_QUERY_GUARD_REVIEWED = [
    'app/Actions/Companies/Joining/RequestToJoin.php, CompanyJoinRequest' => [1, 'createOrFirst() names the organization and the person.'],
    'app/Actions/Companies/Joining/SaveJoinDomain.php, CompanyJoinDomain' => [1, 'createOrFirst() names the organization.'],
    'app/Actions/Connect/ExchangeConnectCode.php, ApiConnectCode without its scope' => [1, 'Looks up a one-time code by its hash, before there is an organization to bind.'],
    'app/Actions/Lists/DeleteListRecord.php, table $sourceTable' => [1, 'Limited inside when() for each table with a company_id; in the others it only looks for the id of the record being deleted.'],
    'app/Concerns/HasCompanies.php, CompanyInvitation' => [1, 'The signed-in person\'s own invitations, by their email address.'],
    'app/Http/Middleware/AuthenticateApiKey.php, CompanyApiKey without its scope' => [1, 'Looks up an API key by its hash, which says which organization to bind.'],
    'app/Models/CompanyInvitation.php, CompanyInvitation' => [1, 'Looks up an invitation by the code in its link, before the person is a member.'],
    'app/Services/Backup/BackupScopes.php, $modelClass without its scope' => [1, 'The start of a query that the same method limits to the organization being backed up.'],
    'app/Services/Backup/JsonlTableWriter.php, $modelClass without its scope' => [1, 'The start of a query that BackupScopes limits to the organization being backed up.'],
    'app/Services/Currency/ActiveForeignCurrencyPairs.php, CompanyCurrency without its scope' => [1, 'The currency pairs in use on the installation, for the daily rate download. Returns codes only.'],
    'app/Services/Currency/ExchangeRateHealth.php, ExchangeRate' => [1, 'The downloaded rates, which every organization shares (company_id is null).'],
    'app/Services/Currency/ExchangeRateService.php, ExchangeRate' => [1, 'One branch of when() takes the organization\'s rates, the other the shared ones.'],
    'app/Services/EditLocks/EditLockManager.php, table edit_locks' => [2, 'A lock by its random token, and the daily clean-up of expired locks.'],
    'app/Services/Fundraising/DeferredContributionBalance.php, JournalLine' => [3, 'netByDay() limits them to the organization\'s deferred contribution account.'],
    'app/Services/Inventory/StockValuation.php, StockMovement without its scope' => [1, 'The start of a query: each caller names the item or the organization.'],
    'app/Services/Posting/BillPaymentPoster.php, table bill_payment_applications' => [1, 'The start of a query: each caller names the bill, or joins it to one organization\'s bills.'],
    'app/Services/Posting/CurrencyRevaluationService.php, table bill_payment_applications' => [1, 'Limited to the account\'s organization where it is used, in the same method.'],
    'app/Services/Posting/CurrencyRevaluationService.php, table receipt_applications' => [1, 'Limited to the account\'s organization where it is used, in the same method.'],
    'app/Services/Posting/ReceiptPoster.php, table receipt_applications' => [2, 'Two starts of a query: each caller names the invoice, or joins it to one organization\'s invoices or payments.'],
    'app/Services/Reporting/PayStatementYtdCalculator.php, table $table' => [1, 'earlierInYear() limits it to the employee on the pay run line.'],
    'app/Services/Reporting/PayStatementYtdCalculator.php, table pay_run_line_accruals' => [1, 'earlierInYear() limits it to the employee on the pay run line.'],
    'app/Services/Reporting/PayStatementYtdCalculator.php, table pay_run_lines' => [1, 'earlierInYear() limits it to the employee on the pay run line.'],
    'app/Services/Security/AccessRevoker.php, CompanyInvitation' => [1, 'The invitations one person sent, in every organization when their account is disabled.'],
    'app/Services/Security/SecurityAnomalyScanner.php, SecurityLog' => [5, 'The operator\'s check of the installation\'s security log, for security:monitor.'],
    'app/Services/Webhooks/WebhookDeliveries.php, WebhookDelivery without its scope' => [3, 'The deliveries waiting for a worker, which sends each to its own endpoint, a count of them for the log, and those on the queue, counted for the limit every organization shares.'],
    'app/Services/Webhooks/WebhookDeliveries.php, WebhookEndpoint without its scope' => [1, 'The endpoints on hold, left out when choosing whose delivery is next on a shared queue.'],
    'app/Support/Accounting/ControlAccountBalances.php, table journal_entries' => [1, 'Follows the reversals of entries read from the organization\'s own control accounts.'],
    'app/Support/Desktop/DatabaseCopy.php, raw SQL' => [1, 'Copies the desktop app\'s whole database to a file before an update. Returns no rows.'],
    'app/Support/Sso/JoinableCompanies.php, CompanyJoinDomain' => [1, 'Which organizations accept the person\'s own email domain, before they belong to any.'],
    'resources/views/pages/report-groups/⚡index.blade.php, ReportGroup' => [1, 'The combined reports the signed-in person made, or may see as a member of every organization in them.'],
    'resources/views/pages/settings/⚡currencies.blade.php, ExchangeRate' => [1, 'The organization\'s rates and the shared ones, together in one group.'],
];

it('limits every query CompanyScope does not cover to one organization', function () {
    $found = [];
    $scanned = 0;

    $files = Finder::create()->files()->name('*.php')->sortByName()
        ->in([app_path(), base_path('routes'), resource_path('views')]);

    foreach ($files as $file) {
        $path = str_replace(base_path().'/', '', $file->getPathname());
        $scanned++;

        if (Str::startsWith($path, UNLIMITED_QUERY_GUARD_SKIPS)) {
            continue;
        }

        $self = str_starts_with($path, 'app/Models/') ? $file->getBasename('.php') : null;

        foreach (UnlimitedQueries::in($file->getContents(), $self) as $query) {
            $found["{$path}, {$query['on']}"][] = "{$path}:{$query['line']} reads {$query['on']}: {$query['query']}";
        }
    }

    // More than were reviewed: a new query. Fewer: the list has an entry to take out.
    $new = [];
    foreach ($found as $key => $queries) {
        if (count($queries) > (UNLIMITED_QUERY_GUARD_REVIEWED[$key][0] ?? 0)) {
            $new = [...$new, ...$queries];
        }
    }

    $gone = array_keys(array_filter(
        UNLIMITED_QUERY_GUARD_REVIEWED,
        fn (array $reviewed, string $key): bool => count($found[$key] ?? []) < $reviewed[0],
        ARRAY_FILTER_USE_BOTH,
    ));

    expect($scanned)->toBeGreaterThan(0)
        ->and($new)->toBe([])
        ->and($gone)->toBe([]);
});

it('tells a limited query from an unlimited one', function (string $code, array $expected) {
    expect(array_column(UnlimitedQueries::in("<?php\n{$code}"), 'on'))->toBe($expected);
})->with([
    'ledger totals that name no organization' => [
        'JournalLine::query()->where("is_posted", true)->whereBetween("entry_date", [$start, $end])->when($classId !== null, fn ($q) => $q->where("class_id", $classId))->selectRaw("SUM(debit_cents) as d")->first();',
        ['JournalLine'],
    ],
    'ledger totals on the organization\'s own entries' => [
        'JournalLine::query()->where("is_posted", true)->tap(fn (Builder $lines) => $this->onOwnEntries($lines))->selectRaw("SUM(debit_cents) as d")->first();',
        [],
    ],
    'through a parent the scope covers' => ['InvoiceLine::query()->whereHas("invoice", fn ($q) => $q->where("status", $status))->get();', []],
    'through a parent the scope does not cover' => ['InvoiceLine::query()->whereHas("taxCode")->get();', ['InvoiceLine']],
    'by the record it is about' => ['DB::table("receipt_applications as ra")->where("ra.invoice_id", $invoice->id)->sum("amount_cents");', []],
    'everything but one record' => ['DB::table("receipt_applications")->where("invoice_id", "!=", $invoice->id)->get();', ['table receipt_applications']],
    'a join to the organization\'s accounts' => ['JournalLine::query()->join("accounts", "accounts.id", "=", "journal_lines.account_id")->where("accounts.company_id", $company->id)->get();', []],
    'a join that names no organization' => ['DB::table("bill_lines")->join("bills", "bills.id", "=", "bill_lines.bill_id")->where("bills.status", "open")->get();', ['table bill_lines']],
    'an orWhere around the limit' => ['DB::table("invoices")->where("company_id", $company->id)->orWhere("status", "draft")->get();', ['table invoices']],
    'a limit on rows already read' => ['JournalLine::query()->where("is_posted", true)->get()->where("account_id", $account->id);', ['JournalLine']],
    'a model the scope covers' => ['Invoice::query()->where("status", "draft")->get();', []],
    'a model that drops its scope' => ['Invoice::query()->withoutGlobalScopes()->where("status", "draft")->get();', ['Invoice without its scope']],
    'a model that drops its scope for one organization' => ['Invoice::withoutGlobalScopes()->where("company_id", $company->id)->get();', []],
    'a model that only brings back deleted records' => ['Invoice::withoutGlobalScope(SoftDeletingScope::class)->get();', []],
    'an unlimited query inside a limited one' => ['Account::query()->whereIn("id", JournalLine::query()->where("is_posted", true)->select("account_id"))->get();', ['JournalLine']],
    'SQL written out' => ['DB::select("select sum(debit_cents) from journal_lines");', ['raw SQL']],
    'a new row' => ['ReceiptApplication::create(["invoice_id" => 1]); DB::table("roles")->insert($rows);', []],
    'the platform\'s own table' => ['DB::table("sessions")->where("last_activity", "<", $cutoff)->delete();', []],
]);
